<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * PackagePagePresenter projection passed through Dashboard::render().
 *
 * @var bool $explicit_provider
 * @var bool $open_repository_picker
 * @var array{
 *   default_provider: string,
 *   providers: list<array{
 *     code: string, label: string, owner_label: string, repository_url_base: string,
 *     credentials_url: string, available: bool, browse: bool, credentialed_public_browse: bool,
 *     provider_default_public_lookup_profile: bool, deploy: bool, webhooks: bool,
 *     default_credential_id: string, credential_kind_labels?: array<string, string>,
 *     credential_example?: string, credential_permission_hint?: string, trust_notice?: ?string,
 *     public_lookup: array{supports_default: bool, configured_id: string, configured_label: string, stale: bool}|null,
 *     credential_profiles: list<array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool}>
 *   }>
 * } $package_provider_settings
 * @var \RAN\Admin\PackagePagePresenter $package_view
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// The dispatcher verifies the action nonce before this template repopulates submitted values.

$recovery_identifier   = isset( $recovery_identifier ) && is_string( $recovery_identifier ) && 1 === preg_match( '//u', $recovery_identifier ) ? $recovery_identifier : '';
$connect_identifier    = isset( $connect_identifier ) && is_string( $connect_identifier ) && 1 === preg_match( '//u', $connect_identifier ) ? $connect_identifier : '';
$link_identifier       = '' !== $recovery_identifier ? $recovery_identifier : $connect_identifier;
$provider_options      = $package_provider_settings['providers'];
$default_provider_code = $package_provider_settings['default_provider'];
if ( array() === $provider_options ) {
	// Nothing can be installed without a Git provider; the link goes to where one is restored.
	$extensions_link = current_user_can( 'manage_options' ) ? '<a href="' . esc_url( add_query_arg( $package_provider_settings['restore_args'] ?? array( 'page' => 'ran-booster-extensions' ), $package_view->get_admin_url() ) ) . '">' : '';
	?>
<h2 id="ran-booster-package-create-heading" class="ran-booster-package-settings__heading ran-booster-page-heading__title"><?php echo esc_html( sprintf( /* translators: %s is Plugin or Theme. */ __( 'Install New %s', 'ran-booster' ), $package_view->get_singular_label() ) ); ?></h2>
<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
	<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
		<p>
		<?php
		echo wp_kses_post(
			sprintf(
				/* translators: 1: opening link tag to Extensions, or nothing; 2: closing link tag, or nothing. */
				esc_html__( 'No Git provider is available. %1$sRestore one%2$s before installing a package.', 'ran-booster' ),
				$extensions_link,
				'' === $extensions_link ? '' : '</a>'
			)
		);
		?>
		</p>
	</div>
	<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
</div>
	<?php
	return;
}
// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
$submitted_package = isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] )
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
	? $_POST['ran_booster']
	: array();
$submitted_action                    = isset( $submitted_package['action'] ) && is_scalar( $submitted_package['action'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['action'] ) )
	: '';
$install_lookup_result               = $package_view->take_install_lookup_result();
$install_subdirectory_error          = $package_view->take_install_subdirectory_error();
$install_subdirectory_error_taken    = true;
$has_subdirectory_error              = is_string( $install_subdirectory_error ) && '' !== $install_subdirectory_error;
$selected_credential_id              = isset( $submitted_package['credential_id'] ) && is_scalar( $submitted_package['credential_id'] )
	? sanitize_text_field( wp_unslash( (string) $submitted_package['credential_id'] ) )
	: ( isset( $return_credential_id ) && is_string( $return_credential_id ) ? $return_credential_id : '' );
$repository_value                    = isset( $submitted_package['repository'] ) && is_scalar( $submitted_package['repository'] )
	? wp_unslash( (string) $submitted_package['repository'] )
	: ( '' === $recovery_identifier && isset( $connect_repository ) && is_string( $connect_repository )
		? $connect_repository
		: ( isset( $return_repository ) && is_string( $return_repository ) ? $return_repository : '' ) );
$branch_value                        = isset( $submitted_package['branch'] ) && is_scalar( $submitted_package['branch'] )
	? wp_unslash( (string) $submitted_package['branch'] )
	: '';
$branch_auto_filled_value            = isset( $submitted_package['branch_auto_filled_value'] ) && is_scalar( $submitted_package['branch_auto_filled_value'] )
	? trim( wp_unslash( (string) $submitted_package['branch_auto_filled_value'] ) )
	: '';
$branch_was_auto_filled              = '' !== $branch_auto_filled_value && trim( $branch_value ) === $branch_auto_filled_value;
$subdirectory_value                  = isset( $submitted_package['subdirectory'] ) && is_scalar( $submitted_package['subdirectory'] )
	? wp_unslash( (string) $submitted_package['subdirectory'] )
	: ( '' === $recovery_identifier && isset( $connect_subdirectory ) && is_string( $connect_subdirectory ) ? $connect_subdirectory : '' );
$deployment_policy                   = isset( $submitted_package['deployment_policy'] ) && is_scalar( $submitted_package['deployment_policy'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['deployment_policy'] ) )
	: \RAN\Deployment\DeploymentPolicy::MANUAL->value;
$provider_code                       = isset( $submitted_package['provider'] ) && is_scalar( $submitted_package['provider'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['provider'] ) )
	: ( '' === $recovery_identifier && isset( $connect_provider ) && is_string( $connect_provider ) ? $connect_provider : $default_provider_code );
$provider_repository_id              = isset( $submitted_package['provider_repository_id'] ) && is_scalar( $submitted_package['provider_repository_id'] )
	? wp_strip_all_tags( wp_unslash( (string) $submitted_package['provider_repository_id'] ), true )
	: '';
$provider_repository_identity_source = isset( $submitted_package['provider_repository_identity_source'] ) && is_scalar( $submitted_package['provider_repository_identity_source'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['provider_repository_identity_source'] ) )
	: 'manual';

$lookup_found = is_array( $install_lookup_result )
	&& true === ( $install_lookup_result['success'] ?? false )
	&& 'lookup' === ( $install_lookup_result['mode'] ?? '' )
	&& is_array( $install_lookup_result['data']['repository'] ?? null );

if ( $lookup_found ) {
	$looked_up_repository = $install_lookup_result['data']['repository'];
	if ( is_string( $looked_up_repository['locator'] ?? null ) && '' !== $looked_up_repository['locator'] ) {
		$repository_value = $looked_up_repository['locator'];
	}
	if ( is_string( $looked_up_repository['provider_repository_id'] ?? null ) ) {
		$provider_repository_id = $looked_up_repository['provider_repository_id'];
	}
	$provider_repository_identity_source = 'picker';
	if ( '' === trim( $branch_value ) || $branch_was_auto_filled ) {
		$looked_up_branch         = is_string( $looked_up_repository['default_branch'] ?? null )
			? trim( $looked_up_repository['default_branch'] )
			: '';
		$branch_value             = $looked_up_branch;
		$branch_auto_filled_value = $looked_up_branch;
	} else {
		$branch_auto_filled_value = '';
	}
} elseif ( is_array( $install_lookup_result ) ) {
	if ( $branch_was_auto_filled ) {
		$branch_value = '';
	}
	$branch_auto_filled_value = '';
}

$repository_update_uri_locked = '' === $recovery_identifier
	&& '' !== $connect_identifier
	&& isset( $connect_repository )
	&& is_string( $connect_repository )
	&& '' !== $connect_repository;

if ( ! in_array( $provider_repository_identity_source, array( 'picker', 'manual' ), true ) ) {
	$provider_repository_identity_source = 'manual';
}

$selected_provider_option = null;
foreach ( $provider_options as $provider_option ) {
	if ( $provider_option['code'] === $provider_code ) {
		$selected_provider_option = $provider_option;
		break;
	}
}
if ( null === $selected_provider_option ) {
	$selected_provider_option = $provider_options[0];
	$provider_code            = $selected_provider_option['code'];
}
$provider_browse_available  = $selected_provider_option['browse'];
$provider_webhook_available = $selected_provider_option['webhooks'];
$package_mutation_available = isset( $package_mutation_available ) ? true === $package_mutation_available : true;
$release_managed            = false;
$repository_read_only       = false;
$branch_read_only           = false;
$package_source_choices     = isset( $package_source ) && is_array( $package_source['choices'] ?? null ) ? $package_source['choices'] : array();
$package_advanced_sections  = isset( $package_source ) && is_array( $package_source['advanced_sections'] ?? null ) ? $package_source['advanced_sections'] : array();
$package_advanced_summary   = '' !== trim( $branch_value )
	? sprintf(
		/* translators: %s is the repository branch name. */
		__( 'Branch · %s', 'ran-booster' ),
		trim( $branch_value )
	)
	: ( isset( $package_source ) && is_string( $package_source['advanced_summary'] ?? null )
		? $package_source['advanced_summary']
		: __( 'Branch · repository default', 'ran-booster' ) );
$package_source_view = 'branch';
$package_source_mode = 'create';
// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
$package_advanced_open         = ( isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] ) )
	|| '' !== trim( $subdirectory_value );
$has_blocking_repository_error = is_array( $install_lookup_result )
	&& false === ( $install_lookup_result['success'] ?? null )
	&& 'repository' === ( $install_lookup_result['data']['field'] ?? '' );
$has_blocking_lookup_error     = is_array( $install_lookup_result )
	&& false === ( $install_lookup_result['success'] ?? null )
	&& in_array( $install_lookup_result['data']['field'] ?? '', array( 'repository', 'credential' ), true );
$repository_found              = $lookup_found
	|| $has_subdirectory_error
	|| ( $submitted_action === $package_view->get_action( 'install' )
		&& ! $has_blocking_lookup_error
		&& '' !== trim( $repository_value ) );
$package_repository_ready      = ! $has_blocking_repository_error
	&& '' !== trim( $repository_value )
	&& strlen( $repository_value ) <= 512
	&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $repository_value );
// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
$is_linking             = '' !== $link_identifier || isset( $_POST['ran_booster']['dry-run'] );
$summary_provider_label = $selected_provider_option['label'];
$summary_access_label   = __( 'Public', 'ran-booster' );
if ( '' !== $selected_credential_id ) {
	foreach ( $selected_provider_option['credential_profiles'] as $summary_profile ) {
		if ( $summary_profile['id'] === $selected_credential_id ) {
			$summary_access_label = $summary_profile['label'];
			break;
		}
	}
}
$summary_repository_meta = sprintf(
	/* translators: 1: Git provider label, 2: Public or selected credential label. */
	_x( '%1$s · %2$s', 'provider and repository access summary', 'ran-booster' ),
	$summary_provider_label,
	$summary_access_label
);
$summary_updates_label = match ( $deployment_policy ) {
	\RAN\Deployment\DeploymentPolicy::AUTOMATIC->value => __( 'Automatic', 'ran-booster' ),
	\RAN\Deployment\DeploymentPolicy::DISABLED->value  => __( 'Disabled', 'ran-booster' ),
	default                                            => __( 'Manual', 'ran-booster' ),
};
$trimmed_branch      = trim( $branch_value );
$summary_branch_meta = $is_linking
	? ( '' !== $trimmed_branch
		? sprintf(
			/* translators: %s: repository branch name. */
			__( 'Updates from the latest commit on %s', 'ran-booster' ),
			$trimmed_branch
		)
		: __( 'Updates from the latest commit on the default branch', 'ran-booster' ) )
	: ( '' !== $trimmed_branch
		? sprintf(
			/* translators: %s: repository branch name. */
			__( 'Installs the latest commit on %s', 'ran-booster' ),
			$trimmed_branch
		)
		: __( 'Installs the latest commit on the default branch', 'ran-booster' ) );
$admin_url                  = $package_view->get_admin_url();
$managed_package_identifier = isset( $managed_package_identifier ) && is_string( $managed_package_identifier )
	? trim( $managed_package_identifier )
	: '';
$managed_package_url        = '' === $managed_package_identifier
	? ''
	: add_query_arg(
		array(
			'page'    => $package_view->get_page_slug(),
			'package' => $managed_package_identifier,
		) + array_map( 'rawurlencode', $package_return_args ?? array() ),
		$admin_url
	);

?>
<h2 id="ran-booster-package-create-heading" class="ran-booster-package-settings__heading ran-booster-page-heading__title"><?php echo esc_html( sprintf( /* translators: %s is Plugin or Theme. */ __( 'Install New %s', 'ran-booster' ), $package_view->get_singular_label() ) ); ?></h2>

<div class="ran-booster-package-settings ran-booster-package-settings--create">
	<div class="ran-booster-package-settings__main">
		<?php if ( ! empty( $install_local_development_notice ) ) { ?>
			<div class="notice notice-info inline is-dismissible ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-development-safety data-ran-booster-notice-state="<?php echo esc_attr( \RAN\Admin\DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE ); ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><strong><?php esc_html_e( 'Local development detected', 'ran-booster' ); ?></strong></p>
				<p><?php esc_html_e( 'Booster can still download and replace managed plugins and themes on this site. Disable updates for packages you’re editing.', 'ran-booster' ); ?></p>
				<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $admin_url . '?page=ran-booster&tab=documentation#ran-booster-file-protection' ); ?>"><?php esc_html_e( 'Learn about local development', 'ran-booster' ); ?></a></p>
			</div>
			<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'ran-booster' ); ?></span></button>
			<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
			</div>
		<?php } ?>
		<form
			id="ran-booster-package-create-form"
			action=""
			method="POST"
			data-ran-booster-package-mutation
			data-ran-booster-native-submit
			data-ran-booster-submit-busy
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dispatcher verifies the action nonce before failed form repopulation. ?>
			<?php echo $submitted_action === $package_view->get_action( 'install' ) ? 'data-ran-booster-attempted' : ''; ?>
			data-ran-booster-package-create="1"
			data-ran-booster-repository-found="<?php echo esc_attr( $repository_found ? '1' : '0' ); ?>"
			data-ran-booster-explicit-provider="<?php echo esc_attr( $explicit_provider ? '1' : '0' ); ?>"
			data-ran-booster-open-picker="<?php echo esc_attr( $open_repository_picker ? '1' : '0' ); ?>"
			data-ran-booster-package-mutation-available="<?php echo esc_attr( $package_mutation_available ? '1' : '0' ); ?>"
		>
			<?php \RAN\Admin\Component\NonceField::print( $package_view->get_action( 'install' ) ); ?>
			<?php if ( $package_mutation_available && '' === $managed_package_identifier ) { ?>
				<button type="submit" class="screen-reader-text hide-if-js" tabindex="-1" aria-hidden="true" data-ran-booster-default-submit></button>
			<?php } ?>
			<?php if ( '' !== $link_identifier ) { ?>
				<?php $escaped_link_identifier = htmlspecialchars( $link_identifier, ENT_QUOTES, 'UTF-8', true ); ?>
				<p><?php echo esc_html( '' !== $recovery_identifier ? __( 'Link this exact installed target. To restore published-release management, first link it, then enable release tracking in its settings.', 'ran-booster' ) : ( 'theme' === $package_view->get_type() ? __( 'Connect this installed theme:', 'ran-booster' ) : __( 'Connect this installed plugin:', 'ran-booster' ) ) ); ?> <code><?php echo $escaped_link_identifier; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like plugin filenames such as a&amp;b.php cannot alias to a&b.php. ?></code></p>
				<input type="hidden" name="ran_booster[exact_identifier]" value="1">
				<input type="hidden" name="ran_booster[dry-run]" value="1">
				<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo $escaped_link_identifier; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like plugin filenames such as a&amp;b.php cannot alias to a&b.php. ?>">
			<?php } ?>
			<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'install' ) ); ?>">
			<input type="hidden" name="ran_booster[provider_repository_id]" class="ran-booster-provider-repository-id-input" value="<?php echo esc_attr( $provider_repository_id ); ?>">
			<input type="hidden" name="ran_booster[provider_repository_identity_source]" class="ran-booster-provider-repository-identity-source-input" value="<?php echo esc_attr( $provider_repository_identity_source ); ?>">
			<input type="hidden" name="ran_booster[branch_auto_filled_value]" class="ran-booster-branch-auto-filled-input" value="<?php echo esc_attr( $branch_auto_filled_value ); ?>">
			<?php $package_field_layout = 'grid'; ?>

			<?php require __DIR__ . '/repository-configuration.php'; ?>

			<?php require __DIR__ . '/source-settings.php'; ?>

			<section class="ran-booster-settings-section ran-booster-package-operation-settings" aria-labelledby="ran-booster-package-operation-heading">
				<header class="ran-booster-settings-section__header">
					<h3 id="ran-booster-package-operation-heading" class="ran-booster-section__title"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></h3>
				</header>
				<div class="ran-booster-settings-section__body ran-booster-settings-section__body--footed">
					<fieldset <?php disabled( ! $package_mutation_available ); ?>>
						<div class="ran-booster-settings-fields">
							<?php
							// The Updates field uses the same layout as the Edit Package operation card; the hint and the pause warning follow the active source.
							$package_operation_layout      = true;
							$package_policy_source_toggle  = true;
							$package_policy_labelled_by    = 'ran-booster-package-operation-heading';
							$package_operation_notice_html = '';
							if ( true === ( $package_branch_paused ?? false ) ) {
								ob_start();
								?>
							<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" data-ran-booster-policy-source="branch" id="ran-booster-branch-paused-warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>
								<?php
								$package_settings_linked = current_user_can( 'manage_options' );
								echo wp_kses_post(
									sprintf(
										/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing; 3: plugin or theme. */
										esc_html__( 'Branch installs are paused by a %1$ssite setting%2$s. You can still link an installed %3$s.', 'ran-booster' ),
										$package_settings_linked ? '<a href="' . esc_url( add_query_arg( 'page', 'ran-booster-settings', $package_view->get_admin_url() ) . '#ran-booster-general-branch_sources' ) . '">' : '',
										$package_settings_linked ? '</a>' : '',
										esc_html( $package_view->get_type() )
									)
								);
								?>
							</p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
								<?php
								$package_operation_notice_html = (string) ob_get_clean();
							}
							require __DIR__ . '/fields/deployment-policy.php';
							unset( $package_operation_layout, $package_policy_source_toggle, $package_policy_labelled_by, $package_operation_notice_html );
							?>
						</div>
					</fieldset>
					<div data-ran-booster-branch-install-actions>
						<div data-ran-booster-branch-link-choice>
							<fieldset class="ran-booster-package-link-choice" <?php disabled( ! $package_mutation_available ); ?>>
								<div class="ran-booster-settings-fields">
									<div class="ran-booster-settings-field ran-booster-settings-field--wide">
										<label>
											<input type="checkbox" name="ran_booster[dry-run]" aria-describedby="ran-booster-link-installed-help" <?php checked( $is_linking ); ?> <?php disabled( '' !== $link_identifier ); ?>>
											<?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Link an already installed %s', 'ran-booster' ), $package_view->get_type() ) ); ?>
										</label>
										<p class="description" id="ran-booster-link-installed-help"><?php echo esc_html( '' !== $link_identifier ? sprintf( /* translators: %s is plugin or theme. */ __( 'Locked to linking this installed %s without deploying it; its folder name must match the repository.', 'ran-booster' ), $package_view->get_type() ) : sprintf( /* translators: %s is plugin or theme. */ __( 'Manage an installed %s without deploying it; its folder name must match the repository.', 'ran-booster' ), $package_view->get_type() ) ); ?></p>
									</div>
								</div>
							</fieldset>
						</div>
						<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" role="alert" data-ran-booster-release-install-error data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" hidden>
							<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content></div>
							<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?>
						</div>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
						<?php $package_paused_ids = true === ( $package_branch_paused ?? false ) ? ' ran-booster-branch-paused-warning' : ''; // While paused the script disables Install unless linking; the warning says why. ?>
						<div class="ran-booster-card-footer ran-booster-package-install-actions" role="group" aria-label="<?php esc_attr_e( 'Installation actions', 'ran-booster' ); ?>">
							<?php if ( '' !== $managed_package_url ) { ?>
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" aria-describedby="ran-booster-link-installed-help" href="<?php echo esc_url( $managed_package_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Manage %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"<?php echo '' !== $package_paused_ids ? ' aria-describedby="ran-booster-branch-paused-warning"' : ''; ?> data-ran-booster-busy-label="<?php echo esc_attr( __( 'Installing…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Installing. This can take a few seconds.', 'ran-booster' ) ); ?>" name="ran_booster[install_another]" value="1" <?php disabled( ! $package_mutation_available || $has_blocking_lookup_error || ! $repository_found ); ?>><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></button>
							<?php } else { ?>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" aria-describedby="ran-booster-link-installed-help<?php echo esc_attr( $package_paused_ids ); ?>" data-ran-booster-install-submit="primary" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Installing…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Installing. This can take a few seconds.', 'ran-booster' ) ); ?>" <?php disabled( ! $package_mutation_available || $has_blocking_lookup_error || ! $repository_found ); ?>><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install %s', 'ran-booster' ), $package_view->get_type() ) ); ?></button>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"<?php echo '' !== $package_paused_ids ? ' aria-describedby="ran-booster-branch-paused-warning"' : ''; ?> data-ran-booster-install-submit="another" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Installing…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Installing and preparing another. This can take a few seconds.', 'ran-booster' ) ); ?>" name="ran_booster[install_another]" value="1" <?php disabled( ! $package_mutation_available || $has_blocking_lookup_error || ! $repository_found ); ?>><?php esc_html_e( 'Install and add another', 'ran-booster' ); ?></button>
							<?php } ?>
						</div>
					</div>
				</div>
			</section>
		</form>
	</div>

	<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone" aria-label="<?php esc_attr_e( 'Install summary', 'ran-booster' ); ?>" data-ran-booster-install-summary>
		<div data-ran-booster-install-summary-repository<?php echo $repository_found ? '' : ' hidden'; ?>>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Repository', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value" data-ran-booster-install-summary-repository-value><?php echo esc_html( $repository_found && '' !== trim( $repository_value ) ? trim( $repository_value ) : '—' ); ?></p>
			<p class="ran-booster-package-summary__meta" data-ran-booster-install-summary-repository-meta><?php echo esc_html( $summary_repository_meta ); ?></p>
		</div>
		<div data-ran-booster-install-summary-source<?php echo $repository_found ? '' : ' hidden'; ?>>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline" data-ran-booster-install-summary-source-value>
				<span data-ran-booster-install-summary-source-label><?php esc_html_e( 'Branch', 'ran-booster' ); ?></span>
				<span data-ran-booster-install-summary-source-badge hidden></span>
			</p>
			<p class="ran-booster-package-summary__meta" data-ran-booster-install-summary-source-meta><?php echo esc_html( $summary_branch_meta ); ?></p>
		</div>
		<div data-ran-booster-install-summary-updates>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline" data-ran-booster-install-summary-updates-value>
				<span data-ran-booster-install-summary-updates-badge><?php \RAN\Admin\Component\StatusBadge::print_intent( $summary_updates_label, \RAN\Admin\PackageStatusProjection::policy_intent( $deployment_policy ) ); ?></span>
				<?php if ( true === ( $package_branch_paused ?? false ) ) { ?>
					<span data-ran-booster-install-summary-paused><?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Paused', 'ran-booster' ), 'warning' ); ?></span>
				<?php } ?>
			</p>
		</div>
		<div data-ran-booster-install-summary-wordpress>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'WordPress', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline" data-ran-booster-install-summary-wordpress-value>
				<span><?php echo esc_html( $package_view->get_singular_label() ); ?></span>
				<span data-ran-booster-install-summary-wordpress-badge><?php \RAN\Admin\Component\StatusBadge::print_intent( $is_linking ? __( 'Unchanged', 'ran-booster' ) : __( 'Inactive', 'ran-booster' ), 'none' ); ?></span>
			</p>
			<p class="ran-booster-package-summary__meta" data-ran-booster-install-summary-wordpress-meta<?php echo $is_linking ? ' hidden' : ''; ?>><?php esc_html_e( 'Activate it after installing.', 'ran-booster' ); ?></p>
		</div>
	</aside>
</div>

<?php // End of package template. ?>
