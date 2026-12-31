<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * PackagePagePresenter projection passed through Dashboard::render().
 *
 * @var \RAN\Plugin|\RAN\Theme $package
 * @var array{
 *   default_provider: string,
 *   providers: list<array{
 *     code: string, label: string, owner_label: string, repository_url_base: string,
 *     unavailable_message?: string,
 *     credentials_url: string, available: bool, browse: bool, credentialed_public_browse: bool,
 *     provider_default_public_lookup_profile: bool, deploy: bool, webhooks: bool,
 *     default_credential_id: string, credential_kind_labels?: array<string, string>, trust_notice?: ?string,
 *     public_lookup: array{supports_default: bool, configured_id: string, configured_label: string, stale: bool}|null,
 *     credential_profiles: list<array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool}>
 *   }>
 * } $package_provider_settings
 * @var array<string, mixed> $package_source
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var bool $package_working_copy
 * @var array{
 *   kind: string,
 *   heading: string,
 *   descriptions: list<string>,
 *   confirm_label: string,
 *   cancel_url: string,
 *   form_action: string,
 *   hidden_fields: array<string, string>
 * }|null $package_confirm_action
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// The controller passes any submitted form repopulation through $package_edit_projection or $submitted_package.
$package_extension_panels = isset( $package_extension_panels ) && is_array( $package_extension_panels )
	? $package_extension_panels
	: array();
$package_branch_readiness = isset( $package_branch_readiness ) && is_array( $package_branch_readiness )
	? $package_branch_readiness
	: null;
$edit_projection          = isset( $package_edit_projection ) && is_array( $package_edit_projection )
	? $package_edit_projection
	: \RAN\Admin\PackageStatusProjection::edit(
		$package,
		$package_view,
		$package_provider_settings,
		$package_branch_readiness,
		is_array( $package_source ?? null ) ? $package_source : array(),
		true === ( $package_paused ?? false ),
		isset( $package_return_args ) && is_array( $package_return_args ) ? $package_return_args : array(),
		isset( $submitted_package ) && is_array( $submitted_package ) ? $submitted_package : null,
		isset( $repository_branch_check_outcome ) && is_string( $repository_branch_check_outcome ) ? $repository_branch_check_outcome : null,
		true === ( $package_repository_identity_conflict ?? false ),
		null,
		true === ( $package_working_copy ?? false )
	);

$provider_options                    = $edit_projection['provider_options'];
$submitted_action                    = $edit_projection['submitted_action'];
$selected_credential_id              = $edit_projection['selected_credential_id'];
$repository_value                    = $edit_projection['repository_value'];
$branch_value                        = $edit_projection['branch_value'];
$subdirectory_value                  = $edit_projection['subdirectory_value'];
$saved_subdirectory_value            = $edit_projection['saved_subdirectory_value'];
$saved_branch_value                  = $edit_projection['saved_branch_value'];
$package_deployed_commit             = $edit_projection['package_deployed_commit'];
$update_source_summary_detail        = $edit_projection['update_source_summary_detail'];
$update_source_track_label           = $edit_projection['update_source_track_label'];
$update_source_update_available      = $edit_projection['update_source_update_available'];
$direct_filesystem_warning           = is_array( $edit_projection['direct_filesystem_warning'] ?? null )
	? $edit_projection['direct_filesystem_warning']
	: null;
$deployment_policy                   = $edit_projection['deployment_policy'];
$stored_deployment_policy            = $edit_projection['stored_deployment_policy'];
$identifier_value                    = $edit_projection['identifier_value'];
$stored_provider_code                = $edit_projection['stored_provider_code'];
$provider_code                       = $edit_projection['provider_code'];
$provider_repository_id              = is_string( $edit_projection['provider_repository_id'] ?? null ) ? $edit_projection['provider_repository_id'] : '';
$provider_repository_identity_source = $edit_projection['provider_repository_identity_source'];
$selected_provider_option            = $edit_projection['selected_provider_option'];
$provider_unavailable                = $edit_projection['provider_unavailable'];
$package_provider_label              = is_string( $edit_projection['provider_label'] ?? null ) ? $edit_projection['provider_label'] : '';
$release_managed                     = $edit_projection['release_managed'];
$package_mutation_available          = $edit_projection['package_mutation_available'];
$reinstall_eligibility               = is_array( $edit_projection['reinstall_eligibility'] ?? null )
	? $edit_projection['reinstall_eligibility']
	: null;
$repository_branch_check_outcome     = $edit_projection['repository_branch_check_outcome'];
$saved_update_credential_label       = $edit_projection['saved_update_credential_label'];
$saved_branch_check_credential_label = $edit_projection['saved_branch_check_credential_label'];
$saved_update_uses_credential        = $edit_projection['saved_update_uses_credential'];
$saved_branch_check_uses_credential  = $edit_projection['saved_branch_check_uses_credential'];
$package_source_choices              = $edit_projection['package_source_choices'];
$package_advanced_sections           = $edit_projection['package_advanced_sections'];
$package_advanced_summary            = $edit_projection['package_advanced_summary'];
$package_source_view                 = $edit_projection['package_source_view'];
$package_current_source              = $edit_projection['package_current_source'];
$package_source_unavailable          = $edit_projection['package_source_unavailable'];
$package_source_mode                 = $edit_projection['package_source_mode'];
$package_repository_ready            = $edit_projection['package_repository_ready'];
$package_advanced_open               = $edit_projection['package_advanced_open'];
$package_danger_open                 = $edit_projection['package_danger_open'];
$provider_webhook_available          = $edit_projection['provider_webhook_available'];
$stored_repository_url_base          = $edit_projection['stored_repository_url_base'];
$repository_url                      = $edit_projection['repository_url'];
$admin_url                           = $edit_projection['admin_url'];
$install_another_url                 = $edit_projection['install_another_url'];
$settings_url                        = $edit_projection['settings_url'];
$settings_save_url                   = $edit_projection['settings_save_url'];
$show_branch_settings                = $edit_projection['show_branch_settings'];
$show_branch_operations              = $edit_projection['show_branch_operations'];
$repository_read_only                = $edit_projection['repository_read_only'];
$branch_read_only                    = $edit_projection['branch_read_only'];
$can_disable_updates_only            = $edit_projection['can_disable_updates_only'];
$can_save_package_settings           = $edit_projection['can_save_package_settings'];
$word_press_state                    = $edit_projection['word_press_state'];
$word_press_action_url               = $edit_projection['word_press_action_url'];
$word_press_action_label             = $edit_projection['word_press_action_label'];
$word_press_screen_url               = $edit_projection['word_press_screen_url'];
$package_settings_save_label         = $edit_projection['package_settings_save_label'];
$source_summary                      = $edit_projection['source_summary'];
$package_paused                      = $edit_projection['package_paused'];
$package_paused_text                 = $edit_projection['package_paused_text'];
$automation_summary                  = $edit_projection['automation_summary'];
$package_awaiting_first_push         = $edit_projection['package_awaiting_first_push'];
$package_push_setup_url              = $edit_projection['package_push_setup_url'];
$package_repository_detail_url       = is_string( $edit_projection['package_repository_detail_url'] ?? null ) && '' !== $edit_projection['package_repository_detail_url']
	? $edit_projection['package_repository_detail_url']
	: null;
$package_provider_settings_url       = is_string( $edit_projection['package_provider_settings_url'] ?? null ) && '' !== $edit_projection['package_provider_settings_url']
	? $edit_projection['package_provider_settings_url']
	: null;
$aside_release_version               = $release_managed
	&& isset( $package_source )
	&& is_array( $package_source['release_summary'] ?? null )
	&& is_string( $package_source['release_summary']['installed_version'] ?? null )
	? trim( $package_source['release_summary']['installed_version'] )
	: '';
$aside_installed_version             = ltrim(
	'' !== $aside_release_version ? $aside_release_version : trim( $package->get_version() ),
	'vV'
);
$package_field_errors                = \RAN\Admin\PackageAdminController::take_form_field_errors( 'edit:' . $package_view->get_type() );
$package_field_errors_taken          = true;
$package_field_autofocus_enabled     = ! \RAN\Admin\Interaction\AdminHttpTransport::is_htmx_request();
$package_first_error_field           = match ( true ) {
	isset( $package_field_errors['branch'] ) && '' !== $package_field_errors['branch'] => 'branch',
	isset( $package_field_errors['subdirectory'] ) && '' !== $package_field_errors['subdirectory'] => 'subdirectory',
	default => '',
};
$package_summary_errors = array();
if ( count( $package_field_errors ) > 1 ) {
	foreach ( array(
		'branch'       => 'ran-booster-repository-branch',
		'subdirectory' => 'ran-booster-repository-subdirectory',
	) as $error_field => $error_target_id ) {
		if ( isset( $package_field_errors[ $error_field ] ) ) {
			$package_summary_errors[ $error_target_id ] = $package_field_errors[ $error_field ];
		}
	}
}

$package_type_icon           = 'theme' === $package_view->get_type() ? 'site-frame' : 'blocks';
$package_provider_lookup_key = '' !== $provider_code ? $provider_code : $stored_provider_code;
$package_provider_extension  = ! $provider_unavailable
	&& isset( $provider_extensions )
	&& is_array( $provider_extensions )
	&& '' !== $package_provider_lookup_key
	&& ( $provider_extensions[ $package_provider_lookup_key ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
	? $provider_extensions[ $package_provider_lookup_key ]
	: null;
$package_release_channel     = is_array( $package_source['release_summary'] ?? null ) && is_string( $package_source['release_summary']['channel'] ?? null )
	? $package_source['release_summary']['channel']
	: ( is_string( $package_source['release_channel'] ?? null )
		? $package_source['release_channel']
		: ( is_string( $package_source['channel'] ?? null ) ? $package_source['channel'] : '' ) );
$package_is_preview_track    = $release_managed && 'prerelease' === $package_release_channel;
$package_source_icon         = $release_managed
	? ( $package_is_preview_track ? 'beaker' : 'tag' )
	: 'git-branch';
$package_updates_icon        = ! $release_managed && 'automatic' === $stored_deployment_policy
	? 'broadcast'
	: 'sync';

$edit_header_badges_html = ( $provider_unavailable && '' !== $package_provider_label ? \RAN\Admin\Component\StatusBadge::markup( $package_provider_label, 'warning' ) : '' )
	. ( true === ( $package_working_copy ?? false ) ? \RAN\Admin\Component\StatusBadge::markup( __( 'Working copy', 'ran-booster' ), 'warning' ) : '' );
$edit_header_meta_items  = array();
if ( '' !== $aside_installed_version ) {
	/* translators: %s: installed package version without leading v. */
	$edit_header_meta_items[] = '<span>' . esc_html( sprintf( __( 'v%s installed', 'ran-booster' ), $aside_installed_version ) ) . '</span>';
}
$edit_header_meta_items[] = '<span class="ran-booster-inline-label ran-booster-inline-label--tight">'
	. \RAN\Admin\Component\AdminIcon::provider_markup( $package_provider_extension, '', 16, ! $provider_unavailable )
	. ( '' !== $package_provider_label ? '<span class="screen-reader-text">' . esc_html( $package_provider_label ) . '</span>' : '' )
	. '<code>' . esc_html( (string) $package->get_repository() ) . '</code></span>';
if ( '' !== $source_summary ) {
	$edit_header_meta_items[] = '<span class="ran-booster-inline-label ran-booster-inline-label--tight">'
		. \RAN\Admin\Component\AdminIcon::markup( $package_source_icon, 'ran-booster-icon--muted', 16 )
		. '<span>' . esc_html( $source_summary ) . '</span></span>';
}

?>
<section class="ran-booster-page-shell ran-booster-package-edit" aria-labelledby="ran-booster-package-edit-heading">
	<?php \RAN\Admin\Component\PageHeader::print( $package_type_icon, sprintf( /* translators: %s is the item being edited. */ __( 'Edit %s', 'ran-booster' ), $package->get_display_name() ), 'ran-booster-package-edit-heading', meta_items: $edit_header_meta_items, badges_html: $edit_header_badges_html ); ?>

<?php if ( isset( $package_confirm_action ) && is_array( $package_confirm_action ) ) { ?>
	<?php require __DIR__ . '/confirm-action.php'; ?>
</section>
	<?php return; ?>
<?php } ?>

<?php if ( $provider_unavailable ) { ?>
	<?php
	$provider_unavailable_lead = is_string( $edit_projection['provider_unavailable_lead_html'] ?? null )
		? wp_kses_post( $edit_projection['provider_unavailable_lead_html'] )
		: '';
	$provider_unavailable_body = '<p>' . $provider_unavailable_lead . '</p>'
		. '<p>' . esc_html__( 'Git provider:', 'ran-booster' ) . ' <code>' . esc_html( $stored_provider_code ) . '</code><br>'
		. esc_html__( 'Repository:', 'ran-booster' ) . ' <code>' . esc_html( (string) $package->get_repository() ) . '</code><br>'
		. esc_html__( 'Git provider repository ID:', 'ran-booster' ) . ' <code>' . esc_html( (string) ( $package->get_provider_repository_id() ?? '' ) ) . '</code></p>';
	\RAN\Admin\Component\AdminNotice::print( 'error', $provider_unavailable_body, array( 'title' => __( 'Git provider unavailable.', 'ran-booster' ) ) );
	?>
<?php } ?>

<div class="ran-booster-package-settings">
	<div class="ran-booster-package-settings__main">
		<?php if ( $package_source_unavailable ) { ?>
			<section class="ran-booster-settings-section" aria-labelledby="ran-booster-package-source-unavailable-heading">
				<header class="ran-booster-settings-section__header">
					<h3 id="ran-booster-package-source-unavailable-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'git-branch', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Update source unavailable', 'ran-booster' ); ?></span></span></h3>
					<p class="ran-booster-section__description"><?php esc_html_e( 'The package remains linked, but its update source controls require an add-on that is not currently available.', 'ran-booster' ); ?></p>
				</header>
				<div class="ran-booster-settings-section__body">
					<?php
					\RAN\Admin\Component\AdminNotice::print(
						'warning',
						'<p>' . wp_kses_post(
							sprintf(
								/* translators: 1: opening link tag to Extensions, or nothing; 2: closing link tag, or nothing. */
								esc_html__( 'Booster will not reinterpret this package as a branch deployment. Restore the update source %1$sadd-on%2$s to manage updates or stop managing the package.', 'ran-booster' ),
								current_user_can( 'manage_options' ) ? '<a href="' . esc_url( add_query_arg( 'page', 'ran-booster-extensions', $admin_url ) ) . '">' : '',
								current_user_can( 'manage_options' ) ? '</a>' : ''
							)
						) . '</p>'
					);
					?>
					<div class="ran-booster-settings-actions" role="group" aria-label="<?php esc_attr_e( 'Package settings actions', 'ran-booster' ); ?>">
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
					</div>
				</div>
			</section>
		<?php } else { ?>
			<form id="ran-booster-package-edit-form" action="<?php echo esc_url( $settings_save_url ); ?>" method="POST" data-ran-booster-package-mutation <?php echo $submitted_action === $package_view->get_action( 'edit' ) ? 'data-ran-booster-attempted' : ''; ?><?php echo array() !== $package_summary_errors ? ' aria-describedby="ran-booster-package-error-summary"' : ''; ?><?php echo array() !== $package_field_errors ? ' data-ran-booster-package-form-validation-failed="1"' : ''; ?>>
						<?php if ( array() !== $package_summary_errors ) { ?>
							<?php
							$package_error_items = '';
							foreach ( $package_summary_errors as $error_target_id => $summary_message ) {
								$package_error_items .= '<li><a href="#' . esc_attr( $error_target_id ) . '">' . esc_html( $summary_message ) . '</a></li>';
							}
							\RAN\Admin\Component\AdminNotice::print(
								'error',
								'<p data-ran-booster-ui-notice-primary>' . esc_html__( 'Review the highlighted fields before saving.', 'ran-booster' ) . '</p><ul data-ran-booster-field-error-summary>' . $package_error_items . '</ul>',
								array(
									'id'         => 'ran-booster-package-error-summary',
									'attributes' => array(
										'role'     => 'alert',
										'tabindex' => '-1',
										'data-ran-booster-package-error-summary' => true,
									),
								)
							);
							?>
						<?php } ?>
						<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'edit' ), $identifier_value ) ); ?>
						<?php if ( $show_branch_operations ) { ?>
							<input type="hidden" name="_ran_booster_reinstall_nonce" value="<?php echo esc_attr( wp_create_nonce( \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'update' ), $identifier_value ) ) ); ?>">
						<?php } ?>
						<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'edit' ) ); ?>">
						<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo htmlspecialchars( $identifier_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
						<?php require __DIR__ . '/expected-package.php'; ?>
						<?php $escaped_provider_repository_id = htmlspecialchars( $provider_repository_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
						<input type="hidden" name="ran_booster[provider_repository_id]" class="ran-booster-provider-repository-id-input" value="<?php echo $escaped_provider_repository_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like opaque repository IDs such as repo&amp;id or repo&#65;id survive browser attribute round-trip. ?>">
						<input type="hidden" name="ran_booster[provider_repository_identity_source]" class="ran-booster-provider-repository-identity-source-input" value="<?php echo esc_attr( $provider_repository_identity_source ); ?>">
						<input type="hidden" name="ran_booster[provider]" class="ran-booster-provider-input" value="<?php echo esc_attr( $provider_code ); ?>">
						<input type="hidden" name="ran_booster[repository]" value="<?php echo esc_attr( $repository_value ); ?>">
						<?php if ( $provider_unavailable ) { ?>
							<input type="hidden" name="ran_booster[credential_id]" value="<?php echo esc_attr( $selected_credential_id ); ?>">
						<?php } ?>
						<?php if ( $release_managed || $provider_unavailable || ! $show_branch_settings ) { ?>
							<input type="hidden" name="ran_booster[branch]" value="<?php echo esc_attr( $branch_value ); ?>">
							<input type="hidden" name="ran_booster[subdirectory]" value="<?php echo esc_attr( $subdirectory_value ); ?>">
						<?php } ?>
						<?php $package_field_layout = 'grid'; ?>
						<?php require __DIR__ . '/repository-configuration.php'; ?>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			</form>

			<?php require __DIR__ . '/source-settings.php'; ?>

			<section class="ran-booster-settings-section ran-booster-package-operation-settings ran-booster-card" data-ran-booster-card="package-edit" aria-labelledby="ran-booster-package-operation-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<header class="ran-booster-settings-section__header">
					<h3 id="ran-booster-package-operation-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'sync', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Updates', 'ran-booster' ); ?></span></span></h3>
				</header>
				<div class="ran-booster-settings-section__body">
					<?php
					$package_field_form            = 'ran-booster-package-edit-form';
					$package_automation_source     = $package_current_source;
					$package_operation_layout      = true;
					$package_policy_labelled_by    = 'ran-booster-package-operation-heading';
					$package_operation_notice_html = '';
					if ( $package_paused ) {
						$package_operation_notice_html = \RAN\Admin\Component\AdminNotice::markup(
							'warning',
							'<p>' . wp_kses_post( $package_paused_text ) . ' ' . esc_html__( 'Changes here are saved and apply only when re-enabled.', 'ran-booster' ) . '</p>'
						);
					}
					require __DIR__ . '/fields/deployment-policy.php';
					unset( $package_field_form, $package_operation_layout, $package_policy_labelled_by, $package_operation_notice_html );
					?>
				</div>
			</div></div></section>

			<div class="ran-booster-card ran-booster-package-settings__save-card" data-ran-booster-card="package-edit"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<div class="ran-booster-package-settings__save-actions" role="group" aria-label="<?php esc_attr_e( 'Package settings actions', 'ran-booster' ); ?>">
					<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" form="ran-booster-package-edit-form" id="ran-booster-package-settings-save" data-ran-booster-package-settings-save data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-package-mutation-error" data-ran-booster-package-mutation hx-post="<?php echo esc_url( wp_make_link_relative( $settings_save_url ) ); ?>" hx-target="#ran-booster-package-edit-region" hx-select="#ran-booster-package-edit-region" hx-swap="outerHTML show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-include="#ran-booster-package-edit-form, [form=&quot;ran-booster-package-edit-form&quot;]" <?php disabled( ! $can_save_package_settings ); ?><?php echo $can_disable_updates_only ? ' data-ran-booster-disable-updates-only="1"' : ''; ?> data-ran-booster-busy-label="<?php echo esc_attr( __( 'Saving…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Saving package settings. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php echo esc_html( $package_settings_save_label ); ?></button>
					<?php if ( is_string( $word_press_action_url ) && is_string( $word_press_action_label ) ) { ?>
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $word_press_action_url ); ?>"><?php echo esc_html( $word_press_action_label ); ?></a>
					<?php } ?>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
				</div>
			</div></div></div>
		<?php } ?>

		<?php foreach ( $package_extension_panels as $package_extension_panel ) { ?>
			<?php if ( is_string( $package_extension_panel ) && '' !== $package_extension_panel ) { ?>
				<?php echo $package_extension_panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted registered add-on renderer; Core owns the containing page. ?>
			<?php } ?>
		<?php } ?>

		<?php require __DIR__ . '/danger-zone.php'; ?>
	</div>

	<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone" aria-label="<?php esc_attr_e( 'Package summary', 'ran-booster' ); ?>">
			<div>
				<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Current source', 'ran-booster' ); ?></p>
				<p class="ran-booster-package-summary__value"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $package_source_icon, 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $source_summary ); ?></span></span></p>
				<?php if ( '' !== $aside_installed_version ) { ?>
					<p class="ran-booster-package-summary__meta" data-ran-booster-package-summary-version><?php echo esc_html( sprintf( /* translators: %s: installed package version without leading v. */ __( 'v%s installed', 'ran-booster' ), $aside_installed_version ) ); ?></p>
				<?php } ?>
				<div class="ran-booster-package-summary__links">
					<p class="ran-booster-package-summary__meta">
						<?php if ( $provider_unavailable || '' === trim( $repository_url ) ) { ?>
							<span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php \RAN\Admin\Component\AdminIcon::print_provider( $package_provider_extension, 'ran-booster-icon--muted', 16, ! $provider_unavailable ); ?><code><?php echo esc_html( (string) $package->get_repository() ); ?></code></span>
						<?php } else { ?>
							<a href="<?php echo esc_url( $repository_url ); ?>" class="ran-booster-repository-link" data-repository-base="<?php echo esc_attr( $stored_repository_url_base ); ?>" target="_blank" rel="noopener noreferrer"><?php \RAN\Admin\Component\AdminIcon::print_provider( $package_provider_extension, 'ran-booster-icon--muted', 16, true ); ?><span><?php esc_html_e( 'Open repository', 'ran-booster' ); ?><span class="screen-reader-text"> <?php echo esc_html( (string) $package->get_repository() ); ?></span> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></span></a>
						<?php } ?>
					</p>
					<?php if ( null !== $package_repository_detail_url ) { ?>
						<div class="ran-booster-package-summary__meta ran-booster-standalone-link-row"><a href="<?php echo esc_url( $package_repository_detail_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'repo', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Manage repository', 'ran-booster' ); ?></span></a></div>
					<?php } ?>
					<?php if ( null !== $package_provider_settings_url && '' !== $package_provider_label ) { ?>
						<div class="ran-booster-package-summary__meta ran-booster-standalone-link-row"><a href="<?php echo esc_url( $package_provider_settings_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'sliders', 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( sprintf( /* translators: %s: Repository provider name. */ _x( 'Open %s settings', 'Repository provider settings link', 'ran-booster' ), $package_provider_label ) ); ?></span></a></div>
					<?php } ?>
				</div>
		</div>
		<div>
			<p class="ran-booster-summary-grid__label">
				<?php esc_html_e( 'Updates', 'ran-booster' ); ?>
				<?php
				if ( $package_paused ) {
					\RAN\Admin\Component\StatusBadge::print_tone( __( 'Paused', 'ran-booster' ), 'warning' );
				}
				?>
			</p>
			<p class="ran-booster-package-summary__value"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $package_updates_icon, 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $automation_summary ); ?></span></span></p>
			<?php if ( $package_awaiting_first_push ) { ?>
				<p class="ran-booster-package-summary__meta ran-booster-package-summary__push-state">
					<span class="ran-booster-inline-label ran-booster-inline-label--tight">
						<?php \RAN\Admin\Component\AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?>
						<?php if ( null !== $package_push_setup_url ) { ?>
							<a href="<?php echo esc_url( $package_push_setup_url ); ?>"><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></a>
						<?php } else { ?>
							<span><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></span>
						<?php } ?>
					</span>
				</p>
			<?php } ?>
			<p class="ran-booster-package-summary__meta"><?php esc_html_e( 'Source changes reset Automatic to Manual', 'ran-booster' ); ?></p>
		</div>
		<div>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'WordPress state', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value"><?php echo esc_html( $word_press_state ); ?></p>
			<p class="ran-booster-package-summary__meta"><?php esc_html_e( 'Independent of package source', 'ran-booster' ); ?></p>
			<?php if ( '' !== $word_press_screen_url ) { ?>
				<p class="ran-booster-package-summary__meta"><a class="ran-booster-inline-label ran-booster-inline-label--tight" href="<?php echo esc_url( $word_press_screen_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( $package_type_icon, 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( 'plugin' === $package_view->get_type() ? __( 'Open WordPress Plugins', 'ran-booster' ) : __( 'Open WordPress Themes', 'ran-booster' ) ); ?></span></a></p>
			<?php } ?>
		</div>
	</aside>
</div>
</section>
<?php // End of package template. ?>
