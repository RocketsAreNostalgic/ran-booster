<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var array<string, mixed> $model */
/** @var string $form_attributes */
$disabled           = true === ( $model['disabled'] ?? false );
$file_mods_disabled = true === ( $model['file_mods_disabled'] ?? false );
$profile_disabled   = $disabled || true === ( $model['webhook_profile_disabled'] ?? false );
$result_notices     = is_array( $model['result'] ?? null ) ? array( $model['result'] ) : array();
$webhooks_url       = is_string( $model['webhooks_url'] ?? null ) && '' !== $model['webhooks_url'] ? $model['webhooks_url'] : null;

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
				?>
				<div class="notice <?php echo esc_attr( $notice['class'] ); ?> inline ran-booster-repository-webhook-management__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $intent ); ?>" role="<?php echo esc_attr( $role ); ?>" aria-live="off" tabindex="-1" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $intent ); ?>"<?php echo null === $feedback_key ? '' : ' data-feedback-key="' . esc_attr( $feedback_key ) . '"'; ?><?php echo null === $summary ? '' : ' data-feedback-summary="' . esc_attr( $summary ) . '"'; ?><?php echo null === $listen ? ' data-ran-booster-webhook-result="' . esc_attr( $operation ) . '"' : ' data-ran-booster-webhook-listen="' . esc_url( $listen['status'] ) . '" data-ran-booster-webhook-settle="' . esc_url( $listen['settle'] ) . '" data-ran-booster-webhook-listen-label="' . esc_attr( $listen['label'] ) . '" data-ran-booster-webhook-operation="' . esc_attr( $operation ) . '"'; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<?php if ( isset( $notice['heading'] ) ) : ?>
						<p><strong><?php echo esc_html( $notice['heading'] ); ?></strong></p>
					<?php endif; ?>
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

$panel_part = isset( $panel_part ) && 'actions' === $panel_part ? 'actions' : 'form';
$form_id    = 'repository-webhook-management-form';

$render_operation_buttons = static function () use ( $model, $disabled, $form_id ): void {
	foreach ( $model['operations'] as $operation ) {
		$operation_disabled = $disabled || true === ( $operation['disabled'] ?? false );
		$description_id     = 'repository-webhook-management-description-' . $operation['key'];
		$reason             = $operation_disabled && is_string( $operation['disabled_reason'] ?? null ) ? $operation['disabled_reason'] : '';
		$reason_id          = 'repository-webhook-management-disabled-reason-' . $operation['key'];
		$describedby        = $description_id . ( '' !== $reason ? ' ' . $reason_id : '' );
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

if ( 'actions' === $panel_part ) {
	?>
<div class="ran-booster-card-footer ran-booster-repository-webhook-management__actions" role="group" aria-label="<?php echo esc_attr( __( 'Webhook', 'ran-booster' ) ); ?>">
	<?php $render_operation_buttons(); ?>
</div>
	<?php
	return;
}

$selected_profile = is_string( $model['webhook_profile_id'] ?? null ) ? $model['webhook_profile_id'] : '';
?>
<div class="ran-booster-repository-webhook-management">
	<div class="ran-booster-repository-webhook-management__panel">
		<div class="ran-booster-public-lookup-profile__layout ran-booster-repository-webhook-management__layout">
			<form id="<?php echo esc_attr( $form_id ); ?>" method="post" action="<?php echo esc_url( $model['form_action'] ); ?>" class="ran-booster-public-lookup-profile__form ran-booster-repository-webhook-management__form" data-ran-booster-submit-busy<?php echo $form_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact Core Admin Interaction facade owns these form attributes. ?>>
				<input type="hidden" name="action" value="<?php echo esc_attr( $model['admin_action'] ); ?>">
				<input type="hidden" name="provider_code" value="<?php echo esc_attr( $model['provider_code'] ); ?>">
				<input type="hidden" name="repository_id" value="<?php echo esc_attr( $model['repository_id'] ); ?>">
				<input type="hidden" name="return_url" value="<?php echo esc_url( $model['return_url'] ); ?>">
				<input type="hidden" name="ran_booster_confirmed" value="0" data-ran-booster-confirm-input>
				<div id="repository-webhook-management-error"></div>
					<div class="ran-booster-repository-webhook-management__field ran-booster-repository-webhook-management__field--wide">
						<label class="ran-booster-public-lookup-profile__label" for="repository-webhook-management-saved-credential"><?php esc_html_e( 'Management credential', 'ran-booster' ); ?></label>
						<div class="ran-booster-repository-webhook-management__select-action">
							<select id="repository-webhook-management-saved-credential" name="booster_credential_id" aria-describedby="repository-webhook-management-saved-credential-hint"<?php disabled( $disabled ); ?><?php echo $disabled ? '' : ' required'; ?>>
								<option value=""><?php esc_html_e( 'Choose a saved credential', 'ran-booster' ); ?></option>
								<?php foreach ( $model['credential_choices'] as $choice ) : ?>
									<option value="<?php echo esc_attr( $choice['id'] ); ?>"<?php selected( $model['management_credential_id'] ?? null, $choice['id'] ); ?>><?php echo esc_html( $choice['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $model['credentials_url'] ); ?>"><?php esc_html_e( 'Manage credentials', 'ran-booster' ); ?></a>
						</div>
						<span class="description" id="repository-webhook-management-saved-credential-hint"><?php esc_html_e( 'Choose the saved credential used to manage this repository webhook. A current selection does not prove Git provider authority until the operation checks it.', 'ran-booster' ); ?></span>
					</div>

					<div class="ran-booster-repository-webhook-management__field ran-booster-repository-webhook-management__field--wide">
						<label class="ran-booster-public-lookup-profile__label" for="repository-webhook-management-webhook-profile"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></label>
						<div class="ran-booster-repository-webhook-management__select-action">
							<select id="repository-webhook-management-webhook-profile" name="webhook_profile_id" aria-describedby="repository-webhook-management-webhook-profile-hint"<?php disabled( $profile_disabled ); ?>>
								<option value=""<?php selected( $selected_profile, '' ); ?>><?php echo esc_html( $model['webhook_profile_placeholder'] ); ?></option>
								<option value="create_repository_secret"<?php disabled( $file_mods_disabled ); ?>><?php esc_html_e( 'Create a repository webhook secret', 'ran-booster' ); ?></option>
								<?php foreach ( $model['webhook_profile_choices'] as $choice ) : ?>
									<option value="<?php echo esc_attr( $choice['id'] ); ?>"<?php selected( $selected_profile, $choice['id'] ); ?>><?php echo esc_html( $choice['label'] . ' (' . $choice['scope'] . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $model['secrets_url'] ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
						</div>
						<span class="description" id="repository-webhook-management-webhook-profile-hint"><?php esc_html_e( 'Choose an applicable saved webhook secret, or create one only for this repository.', 'ran-booster' ); ?></span>
					</div>

				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				<?php $render_result_notices(); ?>
				<?php if ( is_string( $model['action_help'] ) ) : ?>
					<p class="description ran-booster-repository-webhook-management__action-help"><?php echo esc_html( $model['action_help'] ); ?></p>
				<?php endif; ?>
				<?php if ( is_string( $model['webhooks_url'] ?? null ) && '' !== $model['webhooks_url'] ) : ?>
					<?php /* translators: %s: repository provider name. */ ?>
					<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $model['webhooks_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Manage repo webhooks on %s', 'ran-booster' ), $model['provider_label'] ) ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
				<?php endif; ?>
			</form>

		</div>
	</div>
</div>
