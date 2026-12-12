<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Branch field, lookup/list picker, and branch-switch confirmation controls.
 *
 * Inherited from the including package template.
 *
 * @package RAN\Booster
 * @var string $branch_value
 * @var array<string, string>|null $package_field_errors
 * @var bool|null $package_field_errors_taken
 * @var bool|null $package_field_autofocus_enabled
 * @var string|null $package_first_error_field
 */

defined( 'WPINC' ) || die;

$package_field_grid         = isset( $package_field_layout ) && 'grid' === $package_field_layout;
$branch_read_only           = isset( $branch_read_only ) && true === $branch_read_only;
$package_field_form         = isset( $package_field_form ) && is_string( $package_field_form )
	? $package_field_form
	: '';
$branch_form_attr           = '' !== $package_field_form ? ' form="' . esc_attr( $package_field_form ) . '"' : '';
$show_branch_change_preview = isset( $show_branch_operations )
	&& true === $show_branch_operations
	&& ! $branch_read_only
	&& isset( $saved_branch_value )
	&& is_string( $saved_branch_value )
	&& '' !== $saved_branch_value;
$branch_context             = isset( $package_source_mode ) && 'create' === $package_source_mode
	? 'create'
	: ( $show_branch_change_preview ? 'edit' : 'create' );
$branch_package_type        = isset( $package_view ) && is_object( $package_view ) && is_callable( array( $package_view, 'get_type' ) ) && 'theme' === $package_view->get_type()
	? 'theme'
	: 'plugin';
$branch_provider_code       = isset( $provider_code ) && is_string( $provider_code ) ? $provider_code : '';
$branch_list_supported      = false;
$any_provider_lists_branch  = false;
if ( isset( $selected_provider_option ) && is_array( $selected_provider_option ) && isset( $selected_provider_option['list_branches'] ) ) {
	$branch_list_supported = true === $selected_provider_option['list_branches'];
}
if ( isset( $provider_options ) && is_array( $provider_options ) ) {
	foreach ( $provider_options as $branch_provider_option ) {
		if ( ! is_array( $branch_provider_option ) ) {
			continue;
		}
		$option_lists_branches = true === ( $branch_provider_option['list_branches'] ?? false );
		if ( $option_lists_branches ) {
			$any_provider_lists_branch = true;
		}
		if ( '' !== $branch_provider_code && ( $branch_provider_option['code'] ?? '' ) === $branch_provider_code ) {
			$branch_list_supported = $option_lists_branches;
		}
	}
}
$branch_list_render_controls = ! $branch_read_only && ( $branch_list_supported || ( 'create' === $branch_context && $any_provider_lists_branch ) );
$branch_field_result         = ! $branch_read_only
	? \RAN\Admin\PackageAdminController::take_branch_field_result( $branch_context . ':' . $branch_package_type )
	: null;
$branch_field_mode           = is_array( $branch_field_result ) && is_string( $branch_field_result['mode'] ?? null )
	? $branch_field_result['mode']
	: '';
$branch_field_ok             = is_array( $branch_field_result ) && true === ( $branch_field_result['success'] ?? false );
$branch_field_data           = is_array( $branch_field_result ) && is_array( $branch_field_result['data'] ?? null )
	? $branch_field_result['data']
	: array();
if ( 'selected' === $branch_field_mode && is_string( $branch_field_result['selected_branch'] ?? null ) ) {
	$branch_value = $branch_field_result['selected_branch'];
}
$branch_deployed_commit  = $show_branch_change_preview && isset( $package_deployed_commit ) && is_string( $package_deployed_commit ) && '' !== $package_deployed_commit
	? $package_deployed_commit
	: null;
$branch_policy_disabled  = isset( $deployment_policy ) && \RAN\Deployment\DeploymentPolicy::DISABLED->value === $deployment_policy;
$branch_policy_automatic = isset( $deployment_policy ) && \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value === $deployment_policy;
$branch_paused           = isset( $package_paused ) && true === $package_paused;
$branch_working_copy     = isset( $package_working_copy ) && true === $package_working_copy;
$branch_blocked_reason   = match ( true ) {
	$branch_policy_disabled => 'disabled',
	$branch_paused          => 'paused',
	$branch_working_copy    => 'working_copy',
	default                 => null,
};
$saved_subdirectory_normalized  = isset( $saved_subdirectory_value ) && is_string( $saved_subdirectory_value )
	? \RAN\Admin\PackagePagePresenter::normalize_preview_subdirectory( $saved_subdirectory_value )
	: '';
$target_subdirectory_normalized = isset( $subdirectory_value ) && is_string( $subdirectory_value )
	? \RAN\Admin\PackagePagePresenter::normalize_preview_subdirectory( $subdirectory_value )
	: $saved_subdirectory_normalized;
$branch_changed                 = $show_branch_change_preview && trim( $branch_value ) !== $saved_branch_value;
$subdirectory_changed           = $show_branch_change_preview && $target_subdirectory_normalized !== $saved_subdirectory_normalized;
$branch_preview_visible         = $branch_changed || $subdirectory_changed;
$branch_preview_summary         = match ( true ) {
	$branch_changed       => \RAN\Admin\PackagePagePresenter::branch_change_preview_summary( $branch_value, $saved_branch_value, $branch_deployed_commit, $branch_blocked_reason ),
	$subdirectory_changed => \RAN\Admin\PackagePagePresenter::subdirectory_change_preview_summary( $target_subdirectory_normalized ),
	default               => '',
};
$branch_warnings_hidden       = ! $branch_changed || null !== $branch_blocked_reason;
$subdirectory_warning_hidden  = $branch_changed || ! $subdirectory_changed;
$branch_lookup_status_message = in_array( $branch_field_mode, array( 'lookup', 'selected' ), true ) && is_string( $branch_field_data['message'] ?? null )
	? trim( $branch_field_data['message'] )
	: '';
$branch_lookup_status_error   = 'lookup' === $branch_field_mode && ! $branch_field_ok;
$branch_lookup_status_html    = \RAN\Admin\ProviderTabLinks::message_with_credential_link_html(
	$branch_lookup_status_message,
	$branch_lookup_status_error ? ( $branch_field_data['credential_link'] ?? null ) : null
);
$branch_list_open             = 'list' === $branch_field_mode;
$branch_list_filter           = $branch_list_open && is_string( $branch_field_result['filter'] ?? null )
	? trim( $branch_field_result['filter'] )
	: '';
$branch_list_default          = $branch_list_open && is_string( $branch_field_data['default_branch'] ?? null )
	? trim( $branch_field_data['default_branch'] )
	: '';
$branch_list_message          = $branch_list_open && is_string( $branch_field_data['message'] ?? null )
	? trim( $branch_field_data['message'] )
	: '';
$raw_branch_list_items        = $branch_list_open && is_array( $branch_field_data['branches'] ?? null )
	? $branch_field_data['branches']
	: array();
$branch_list_items            = array();
foreach ( $raw_branch_list_items as $branch_list_item ) {
	if ( ! is_string( $branch_list_item ) || '' === $branch_list_item ) {
		continue;
	}
	if ( '' !== $branch_list_filter && false === stripos( $branch_list_item, $branch_list_filter ) ) {
		continue;
	}
	$branch_list_items[] = $branch_list_item;
}
if ( $branch_list_open && $branch_field_ok && '' === $branch_list_message ) {
	if ( array() === $raw_branch_list_items ) {
		$branch_list_message = __( 'No branches were returned for this repository. Type a branch name directly if needed.', 'ran-booster' );
	} elseif ( array() === $branch_list_items && '' !== $branch_list_filter ) {
		$branch_list_message = __( 'No listed branches match your filter. Type a branch name directly if needed.', 'ran-booster' );
	}
}
$branch_list_status_html     = \RAN\Admin\ProviderTabLinks::message_with_credential_link_html(
	$branch_list_message,
	$branch_list_open && ! $branch_field_ok ? ( $branch_field_data['credential_link'] ?? null ) : null
);
$branch_switch_error_message = 'switch_error' === $branch_field_mode && is_string( $branch_field_data['message'] ?? null )
	? trim( $branch_field_data['message'] )
	: '';
$branch_switch_error_html    = \RAN\Admin\ProviderTabLinks::message_with_credential_link_html(
	$branch_switch_error_message,
	'switch_error' === $branch_field_mode && ! $branch_field_ok ? ( $branch_field_data['credential_link'] ?? null ) : null
);
$branch_switch_confirm_open  = $show_branch_change_preview && 'switch_confirm' === $branch_field_mode && $branch_field_ok;
$branch_error_context        = isset( $package_source_mode ) && 'edit' === $package_source_mode ? 'edit' : 'create';
$branch_error                = ! $branch_read_only
	? ( ! empty( $package_field_errors_taken )
		? ( isset( $package_field_errors ) && is_array( $package_field_errors ) && is_string( $package_field_errors['branch'] ?? null ) ? $package_field_errors['branch'] : '' )
		: ( \RAN\Admin\PackageAdminController::take_form_field_error( $branch_error_context . ':' . $branch_package_type, 'branch' ) ?? '' ) )
	: '';
$has_branch_error            = '' !== $branch_error;
$branch_described_by         = $has_branch_error
	? 'ran-booster-repository-branch-error ran-booster-repository-branch-help'
	: 'ran-booster-repository-branch-help';
$branch_autofocus            = $has_branch_error
	&& ( ! isset( $package_field_autofocus_enabled ) || true === $package_field_autofocus_enabled )
	&& ( ! isset( $package_first_error_field ) || '' === $package_first_error_field || 'branch' === $package_first_error_field );

?>
<?php if ( $package_field_grid ) { ?>
	<div class="ran-booster-settings-field ran-booster-settings-field--wide" data-ran-booster-branch-field data-ran-booster-branch-context="<?php echo esc_attr( $branch_context ); ?>" data-ran-booster-branch-package-type="<?php echo esc_attr( $branch_package_type ); ?>">
		<label for="ran-booster-repository-branch"><?php esc_html_e( 'Repository branch', 'ran-booster' ); ?></label>
<?php } else { ?>
	<tr data-ran-booster-branch-field data-ran-booster-branch-context="<?php echo esc_attr( $branch_context ); ?>" data-ran-booster-branch-package-type="<?php echo esc_attr( $branch_package_type ); ?>">
		<th scope="row"><label for="ran-booster-repository-branch"><?php esc_html_e( 'Repository branch', 'ran-booster' ); ?></label></th>
		<td>
<?php } ?>
		<div class="ran-booster-branch-field__row">
			<input id="ran-booster-repository-branch" name="ran_booster[branch]" type="text" class="regular-text ran-booster-branch-input" placeholder="<?php esc_attr_e( 'main, development etc.', 'ran-booster' ); ?>" value="<?php echo esc_attr( $branch_value ); ?>" aria-describedby="<?php echo esc_attr( $branch_described_by ); ?>"<?php echo $has_branch_error ? ' aria-invalid="true"' : ''; ?><?php echo $branch_autofocus ? ' autofocus' : ''; ?><?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?> <?php disabled( $branch_read_only ); ?>>
			<?php if ( ! $branch_read_only ) { ?>
				<button type="submit" name="ran_booster[branch_lookup]" value="1" formnovalidate class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-branch-lookup data-ran-booster-busy-label="<?php esc_attr_e( 'Looking up…', 'ran-booster' ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>><?php esc_html_e( 'Look up', 'ran-booster' ); ?></button>
				<?php if ( $branch_list_render_controls ) { ?>
					<button type="submit" name="ran_booster[branch_list]" value="1" formnovalidate class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-branch-list data-ran-booster-busy-label="<?php esc_attr_e( 'Listing…', 'ran-booster' ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?><?php echo $branch_list_supported ? '' : ' hidden'; ?>><?php esc_html_e( 'List branches', 'ran-booster' ); ?></button>
				<?php } ?>
			<?php } ?>
		</div>
		<?php if ( $has_branch_error ) { ?>
			<p id="ran-booster-repository-branch-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="branch"><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $branch_error ); ?></span></p>
		<?php } ?>
		<p id="ran-booster-repository-branch-help" class="description"><?php esc_html_e( 'Leave empty to use the repository\'s default branch.', 'ran-booster' ); ?></p>
		<?php if ( ! $branch_read_only ) { ?>
			<p class="ran-booster-branch-lookup__status<?php echo '' !== $branch_lookup_status_message ? ( $branch_lookup_status_error ? ' is-error' : ' is-ok' ) : ''; ?>" role="status" aria-live="polite" data-ran-booster-branch-lookup-status<?php echo '' === $branch_lookup_status_message ? ' hidden' : ''; ?>><?php echo $branch_lookup_status_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ProviderTabLinks::message_with_credential_link_html() escapes text and closed http(s) URL. ?></p>
			<?php if ( $branch_list_render_controls ) { ?>
				<div class="ran-booster-repository-picker ran-booster-branch-picker" data-ran-booster-branch-picker-panel<?php echo $branch_list_open ? '' : ' hidden'; ?>>
					<div class="ran-booster-repository-picker__toolbar ran-booster-branch-picker__toolbar">
						<label class="screen-reader-text" for="ran-booster-branch-filter"><?php esc_html_e( 'Filter branches', 'ran-booster' ); ?></label>
						<input id="ran-booster-branch-filter" type="search" name="ran_booster[branch_filter]" value="<?php echo esc_attr( $branch_list_filter ); ?>" class="ran-booster-branch-picker__filter" placeholder="<?php esc_attr_e( 'Filter branches…', 'ran-booster' ); ?>" autocomplete="off" data-ran-booster-branch-picker-filter<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
						<button type="submit" name="ran_booster[branch_list]" value="1" formnovalidate class="hide-if-js <?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>><?php esc_html_e( 'Filter', 'ran-booster' ); ?></button>
						<button type="button" class="hide-if-no-js <?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'minimal', false, false ) ); ?> ran-booster-branch-picker__close" data-ran-booster-branch-picker-close><?php esc_html_e( 'Close', 'ran-booster' ); ?></button>
					</div>
					<div class="ran-booster-repository-picker__status ran-booster-branch-picker__status<?php echo $branch_list_open && ! $branch_field_ok ? ' is-error' : ''; ?>" role="status" aria-live="polite" data-ran-booster-branch-picker-status<?php echo '' === $branch_list_message ? ' hidden' : ''; ?>><?php echo $branch_list_status_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ProviderTabLinks::message_with_credential_link_html() escapes text and closed http(s) URL. ?></div>
					<ul class="ran-booster-repository-picker__list ran-booster-branch-picker__list" data-ran-booster-branch-picker-list<?php echo array() === $branch_list_items ? ' hidden' : ''; ?>>
						<?php foreach ( $branch_list_items as $branch_list_item ) { ?>
							<?php $is_default_branch = '' !== $branch_list_default && hash_equals( $branch_list_default, $branch_list_item ); ?>
							<li class="ran-booster-repository-picker__item-row ran-booster-branch-picker__row">
								<button type="submit" name="ran_booster[select_branch]" value="<?php echo esc_attr( $branch_list_item ); ?>" formnovalidate class="ran-booster-repository-picker__item ran-booster-branch-picker__item" data-ran-booster-branch-option="<?php echo esc_attr( $branch_list_item ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
									<span class="ran-booster-repository-picker__repo ran-booster-branch-picker__name">
										<code class="ran-booster-branch-picker__branch"><?php echo esc_html( $branch_list_item ); ?></code>
										<?php if ( $is_default_branch ) { ?>
											<?php echo \RAN\Admin\Component\StatusBadge::for_intent( __( 'Default', 'ran-booster' ), 'none', array( 'class' => 'ran-booster-branch-picker__default' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
										<?php } ?>
									</span>
								</button>
							</li>
						<?php } ?>
					</ul>
				</div>
			<?php } ?>
		<?php } ?>
		<?php if ( $show_branch_change_preview ) { ?>
			<div id="ran-booster-branch-change-preview" class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info ran-booster-branch-change-preview" role="status" aria-live="polite" data-ran-booster-branch-change-preview data-ran-booster-saved-branch="<?php echo esc_attr( $saved_branch_value ); ?>" data-ran-booster-saved-subdirectory="<?php echo esc_attr( $saved_subdirectory_normalized ); ?>" data-ran-booster-deployed-commit="<?php echo esc_attr( $branch_deployed_commit ?? '' ); ?>" data-ran-booster-branch-paused="<?php echo $branch_paused ? '1' : '0'; ?>" data-ran-booster-branch-working-copy="<?php echo $branch_working_copy ? '1' : '0'; ?>" data-ran-booster-branch-policy-disabled="<?php echo $branch_policy_disabled ? '1' : '0'; ?>" data-ran-booster-branch-policy-automatic="<?php echo $branch_policy_automatic ? '1' : '0'; ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"<?php echo $branch_preview_visible ? '' : ' hidden'; ?>>
				<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<p data-ran-booster-branch-change-summary><?php echo esc_html( $branch_preview_summary ); ?></p>
					<p data-ran-booster-branch-change-warning<?php echo $branch_warnings_hidden ? ' hidden' : ''; ?>><?php esc_html_e( "Booster can't tell whether this is newer than what's installed until it downloads the branch.", 'ran-booster' ); ?></p>
					<p data-ran-booster-branch-change-warning<?php echo $branch_warnings_hidden ? ' hidden' : ''; ?>><?php esc_html_e( 'Installs immediately. Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', 'ran-booster' ); ?></p>
					<p data-ran-booster-subdirectory-change-warning<?php echo $subdirectory_warning_hidden ? ' hidden' : ''; ?>><?php esc_html_e( 'Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', 'ran-booster' ); ?></p>
				</div>
				<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
			</div>
			<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" role="alert" data-ran-booster-branch-switch-error data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"<?php echo '' === $branch_switch_error_message ? ' hidden' : ''; ?>>
				<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<p data-ran-booster-branch-switch-error-message><?php echo $branch_switch_error_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ProviderTabLinks::message_with_credential_link_html() escapes text and closed http(s) URL. ?></p>
				</div>
				<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?>
			</div>
			<?php if ( $branch_switch_confirm_open ) { ?>
				<?php
				$confirm_current_branch = is_string( $branch_field_data['current_branch'] ?? null ) ? $branch_field_data['current_branch'] : $saved_branch_value;
				$confirm_target_branch  = is_string( $branch_field_data['target_branch'] ?? null ) ? $branch_field_data['target_branch'] : trim( $branch_value );
				$confirm_commit         = is_string( $branch_field_data['commit'] ?? null ) ? $branch_field_data['commit'] : '';
				$confirm_short_commit   = is_string( $branch_field_data['short_commit'] ?? null ) ? $branch_field_data['short_commit'] : '';
				$confirm_subdirectory   = is_string( $branch_field_data['subdirectory'] ?? null ) ? $branch_field_data['subdirectory'] : $target_subdirectory_normalized;
				$confirm_nonce          = is_string( $branch_field_data['confirm_nonce'] ?? null ) ? $branch_field_data['confirm_nonce'] : '';
				$confirm_resets_manual  = true === ( $branch_field_data['resets_to_manual'] ?? false );
				$confirm_subdir_unver   = true === ( $branch_field_data['subdirectory_unverified'] ?? false );
				$confirm_checkbox_err   = is_string( $branch_field_data['confirmation_error'] ?? null ) ? trim( $branch_field_data['confirmation_error'] ) : '';
				?>
				<div class="ran-booster-switch-confirmation ran-booster-branch-switch-confirmation" role="region" aria-labelledby="ran-booster-branch-switch-confirm-heading" data-ran-booster-branch-switch-confirm>
					<input type="hidden" name="ran_booster[confirmed_branch]" value="<?php echo esc_attr( $confirm_target_branch ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
					<input type="hidden" name="ran_booster[confirmed_commit]" value="<?php echo esc_attr( $confirm_commit ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
					<input type="hidden" name="ran_booster[confirmed_subdirectory]" value="<?php echo esc_attr( $confirm_subdirectory ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
					<input type="hidden" name="ran_booster[confirmed_branch_switch_nonce]" value="<?php echo esc_attr( $confirm_nonce ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
					<div class="ran-booster-switch-confirmation__summary">
						<div class="ran-booster-switch-confirmation__overview">
							<h4 id="ran-booster-branch-switch-confirm-heading" class="ran-booster-switch-confirmation__title"><?php esc_html_e( 'Switch branch', 'ran-booster' ); ?></h4>
							<p class="ran-booster-switch-confirmation__versions">
								<?php
								echo esc_html(
									'' !== $confirm_short_commit
										? sprintf(
											/* translators: 1: current branch, 2: target branch, 3: 7-character commit SHA. */
											__( 'Current branch %1$s → Branch %2$s @ %3$s.', 'ran-booster' ),
											$confirm_current_branch,
											$confirm_target_branch,
											$confirm_short_commit
										)
										: sprintf(
											/* translators: 1: current branch, 2: target branch. */
											__( 'Current branch %1$s → Branch %2$s.', 'ran-booster' ),
											$confirm_current_branch,
											$confirm_target_branch
										)
								);
								?>
							</p>
						</div>
						<div class="ran-booster-switch-confirmation__changes">
							<h5><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h5>
							<ul>
								<li><?php esc_html_e( 'Installs the selected branch immediately, replacing the current package files.', 'ran-booster' ); ?></li>
								<li>
									<?php
									echo esc_html(
										$confirm_resets_manual
											? __( 'Updates will be reset from Automatic to Manual so you can opt back in intentionally.', 'ran-booster' )
											: __( 'Updates remain set to Manual.', 'ran-booster' )
									);
									?>
								</li>
								<?php if ( $confirm_subdir_unver ) { ?>
									<li><?php esc_html_e( 'Booster could not verify the configured subdirectory ahead of time; it will be checked during deployment.', 'ran-booster' ); ?></li>
								<?php } ?>
							</ul>
						</div>
					</div>
					<?php if ( '' !== $confirm_checkbox_err ) { ?>
						<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" role="alert" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $confirm_checkbox_err ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
					<?php } ?>
					<label class="ran-booster-switch-confirmation__consent">
						<input type="checkbox" name="ran_booster[confirm_branch_switch]" value="1" required data-ran-booster-switch-consent<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>>
						<span><?php esc_html_e( 'I understand this will immediately replace the installed files with incoming branch code. Updates will be set to Manual.', 'ran-booster' ); ?></span>
					</label>
					<div class="ran-booster-switch-panel__footer">
						<button type="submit" name="ran_booster[confirm_branch_switch_submit]" value="1" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Switching…', 'ran-booster' ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>><?php esc_html_e( 'Switch branch', 'ran-booster' ); ?></button>
						<button type="submit" name="ran_booster[cancel_branch_switch]" value="1" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, false ) ); ?>" formnovalidate<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?>><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
					</div>
				</div>
			<?php } ?>
			<div class="ran-booster-switch-panel__footer ran-booster-branch-switch-actions" data-ran-booster-branch-switch-actions<?php echo ( ! $branch_changed || $branch_switch_confirm_open ) ? ' hidden' : ''; ?>>
				<button type="submit" name="ran_booster[switch_branch]" value="1" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-branch-switch-trigger data-ran-booster-busy-label="<?php esc_attr_e( 'Checking branch…', 'ran-booster' ); ?>"<?php echo $branch_form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string built above. ?> <?php disabled( null !== $branch_blocked_reason ); ?>><?php esc_html_e( 'Switch branch', 'ran-booster' ); ?></button>
				<button type="button" class="hide-if-no-js <?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, false ) ); ?>" data-ran-booster-branch-switch-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
			</div>
		<?php } ?>
<?php if ( $package_field_grid ) { ?>
	</div>
<?php } else { ?>
		</td>
	</tr>
<?php } ?>
