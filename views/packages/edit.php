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
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// The dispatcher verifies the action nonce before this template repopulates submitted values.

$provider_options      = $package_provider_settings['providers'];
$default_provider_code = $package_provider_settings['default_provider'];
// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
$submitted_package = isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] )
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
	? $_POST['ran_booster']
	: array();
$submitted_action            = isset( $submitted_package['action'] ) && is_scalar( $submitted_package['action'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['action'] ) )
	: '';
$selected_credential_id      = isset( $submitted_package['credential_id'] ) && is_scalar( $submitted_package['credential_id'] )
	? sanitize_text_field( wp_unslash( (string) $submitted_package['credential_id'] ) )
	: $package->get_credential_id();
$repository_value            = (string) $package->repository;
$branch_value                = isset( $submitted_package['branch'] ) && is_scalar( $submitted_package['branch'] )
	? sanitize_text_field( wp_unslash( (string) $submitted_package['branch'] ) )
	: (string) $package->get_branch();
$subdirectory_value          = isset( $submitted_package['subdirectory'] ) && is_scalar( $submitted_package['subdirectory'] )
	? sanitize_text_field( wp_unslash( (string) $submitted_package['subdirectory'] ) )
	: (string) $package->get_subdirectory();
$saved_subdirectory_value    = (string) $package->get_subdirectory();
$saved_branch_value          = (string) $package->get_branch();
$package_deployed_commit     = is_string( $package_source['deployed_commit'] ?? null ) && '' !== $package_source['deployed_commit']
	? $package_source['deployed_commit']
	: null;
$submitted_deployment_policy = isset( $submitted_package['deployment_policy'] ) && is_scalar( $submitted_package['deployment_policy'] )
	? \RAN\Deployment\DeploymentPolicy::tryFrom( sanitize_key( wp_unslash( (string) $submitted_package['deployment_policy'] ) ) )
	: null;
$deployment_policy           = ( $submitted_deployment_policy ?? $package->get_deployment_policy() )->value;
$identifier_value            = (string) $package->get_identifier();
$stored_provider_code        = (string) ( $package->get_provider_code() ?? '' );
// The Git provider and repository are fixed once installed, so a failed save never repopulates them.
$provider_code                       = $stored_provider_code;
$provider_repository_id              = isset( $submitted_package['provider_repository_id'] ) && is_scalar( $submitted_package['provider_repository_id'] )
	? wp_strip_all_tags( wp_unslash( (string) $submitted_package['provider_repository_id'] ), true )
	: (string) ( $package->get_provider_repository_id() ?? '' );
$provider_repository_identity_source = isset( $submitted_package['provider_repository_identity_source'] ) && is_scalar( $submitted_package['provider_repository_identity_source'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['provider_repository_identity_source'] ) )
	: 'stored';
$public_lookup_profile_id            = isset( $submitted_package['public_lookup_profile_id'] ) && is_scalar( $submitted_package['public_lookup_profile_id'] )
	? sanitize_text_field( wp_unslash( (string) $submitted_package['public_lookup_profile_id'] ) )
	: '';
if ( '' !== $public_lookup_profile_id && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $public_lookup_profile_id ) ) {
	$public_lookup_profile_id = '';
}

if ( ! in_array( $provider_repository_identity_source, array( 'stored', 'picker', 'manual' ), true ) ) {
	$provider_repository_identity_source = '';
}

$selected_provider_option = null;
foreach ( $provider_options as $provider_option ) {
	if ( $provider_option['code'] === $provider_code ) {
		$selected_provider_option = $provider_option;
		break;
	}
}
if ( null === $selected_provider_option ) {
	$provider_code = $stored_provider_code;
	foreach ( $provider_options as $provider_option ) {
		if ( $provider_option['code'] === $provider_code ) {
			$selected_provider_option = $provider_option;
			break;
		}
	}
}

if ( null === $selected_provider_option ) {
	$selected_provider_option = array(
		'code'                  => $stored_provider_code,
		'label'                 => $stored_provider_code,
		'owner_label'           => '',
		'repository_url_base'   => '',
		'available'             => false,
		'browse'                => false,
		'deploy'                => false,
		'webhooks'              => false,
		'default_credential_id' => '',
		'credential_profiles'   => array(),
	);
}

// A lookup profile the user cannot choose is not carried over from a refused save (#1350).
if ( null === ( $selected_provider_option['public_lookup'] ?? null ) ) {
	$public_lookup_profile_id = '';
}

$provider_unavailable       = false === $selected_provider_option['available'];
$release_managed            = \RAN\PackageSource::RELEASE_ASSET === $package->get_source();
$package_mutation_available = ! $provider_unavailable && true === $selected_provider_option['deploy'];
$package_extension_panels   = isset( $package_extension_panels ) && is_array( $package_extension_panels )
	? $package_extension_panels
	: array();
$package_branch_readiness   = isset( $package_branch_readiness ) && is_array( $package_branch_readiness )
	? $package_branch_readiness
	: null;

$repository_branch_check_outcome = isset( $repository_branch_check_outcome ) && is_string( $repository_branch_check_outcome )
	&& ( 'subdirectory_deferred' === $repository_branch_check_outcome || in_array( $repository_branch_check_outcome, \RAN\Admin\RepositoryBranchCheckEvidenceStore::OUTCOMES, true ) )
	? $repository_branch_check_outcome
	: null;
// Saved credential labels (already screened by CredentialAuthority) for credential-caused readiness rows only.
$saved_credential_id                 = $package->get_credential_id();
$saved_effective_update_credential   = '' !== $saved_credential_id
	? $saved_credential_id
	: ( $package->is_private() ? (string) $selected_provider_option['default_credential_id'] : '' );
$saved_credential_labels             = array_column( $selected_provider_option['credential_profiles'], 'label', 'id' );
$saved_update_credential_label       = '' !== $saved_effective_update_credential && isset( $saved_credential_labels[ $saved_effective_update_credential ] )
	? (string) $saved_credential_labels[ $saved_effective_update_credential ]
	: null;
$saved_branch_check_credential_label = $saved_update_credential_label;
if ( null === $saved_branch_check_credential_label
	&& '' === $saved_credential_id
	&& ! $package->is_private()
	&& is_array( $selected_provider_option['public_lookup'] ?? null )
	&& true === $selected_provider_option['public_lookup']['supports_default']
	&& false === $selected_provider_option['public_lookup']['stale']
	&& '' !== $selected_provider_option['public_lookup']['configured_label'] ) {
	$saved_branch_check_credential_label = (string) $selected_provider_option['public_lookup']['configured_label'];
}
$saved_update_uses_credential       = '' !== $saved_credential_id || $package->is_private();
$saved_branch_check_uses_credential = $saved_update_uses_credential || null !== $saved_branch_check_credential_label;
$package_source_choices             = is_array( $package_source['choices'] ?? null ) ? $package_source['choices'] : array();
$package_advanced_sections          = is_array( $package_source['advanced_sections'] ?? null ) ? $package_source['advanced_sections'] : array();
$package_advanced_summary           = is_string( $package_source['advanced_summary'] ?? null )
	? $package_source['advanced_summary']
	: __( 'Branch · repository default', 'ran-booster' );
$package_source_view                = is_string( $package_source['selected'] ?? null ) ? $package_source['selected'] : $package->get_source()->value;
$package_current_source             = is_string( $package_source['current'] ?? null ) ? $package_source['current'] : $package->get_source()->value;
$package_source_unavailable         = array_key_exists( 'unavailable', $package_source ?? array() )
	? true === $package_source['unavailable']
	: \RAN\PackageSource::BRANCH !== $package->get_source();
$package_source_mode                = 'edit';
$package_repository_ready           = true;
// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
$package_advanced_open = isset( $_POST['ran_booster'] )
	|| true === ( $package_source['advanced_open'] ?? false );
$package_danger_open   = in_array(
	$submitted_action,
	array( $package_view->get_action( 'unlink' ), $package_view->get_action( 'unlink-delete' ) ),
	true
);

if ( $provider_unavailable ) {
	$selected_credential_id   = $package->get_credential_id();
	$repository_value         = (string) $package->repository;
	$branch_value             = (string) $package->get_branch();
	$subdirectory_value       = (string) $package->get_subdirectory();
	$deployment_policy        = $package->get_deployment_policy()->value;
	$provider_repository_id   = (string) ( $package->get_provider_repository_id() ?? '' );
	$public_lookup_profile_id = '';

} elseif ( $release_managed ) {
	$repository_value   = (string) $package->repository;
	$branch_value       = (string) $package->get_branch();
	$subdirectory_value = (string) $package->get_subdirectory();
}

if ( '' === $selected_credential_id && $package->is_private() && ! $provider_unavailable ) {
	$selected_credential_id = $selected_provider_option['default_credential_id'];
}
$provider_browse_available  = $selected_provider_option['browse'];
$provider_webhook_available = $selected_provider_option['webhooks'];
$stored_repository_url_base = '';
foreach ( $provider_options as $provider_option ) {
	if ( $provider_option['code'] === $stored_provider_code ) {
		$stored_repository_url_base = (string) $provider_option['repository_url_base'];
		break;
	}
}
$repository_url             = $stored_repository_url_base . ltrim( (string) $package->repository, '/' );
$admin_url                  = $package_view->get_admin_url();
$install_another_url        = add_query_arg(
	array(
		'page'        => $package_view->get_create_page_slug(),
		'provider'    => $stored_provider_code,
		'open_picker' => '1',
	) + array_map( 'rawurlencode', $package_return_args ?? array() ),
	$admin_url
);
$settings_url               = add_query_arg(
	array(
		'page'    => $package_view->get_page_slug(),
		'package' => $identifier_value,
	) + array_map( 'rawurlencode', $package_return_args ?? array() ),
	$admin_url
);
$settings_save_url          = $package_source_view !== $package_current_source ? add_query_arg( 'source_view', $package_source_view, $settings_url ) : $settings_url;
$show_branch_settings       = 'branch' === $package_source_view;
$show_branch_operations     = $show_branch_settings && ! $release_managed;
$repository_read_only       = true;
$branch_read_only           = $release_managed || $provider_unavailable;
$package_mutation_available = $package_mutation_available && ! $package_source_unavailable;
$can_disable_updates_only   = $provider_unavailable
	&& ! $package_source_unavailable
	&& \RAN\Deployment\DeploymentPolicy::DISABLED !== $package->get_deployment_policy();
$can_save_package_settings  = $package_mutation_available || $can_disable_updates_only;
$word_press_enabled         = 'plugin' === $package_view->get_type()
	? ( function_exists( 'is_plugin_active' ) && is_plugin_active( $identifier_value ) )
	: ( function_exists( 'wp_get_theme' ) && wp_get_theme()->get_stylesheet() === $identifier_value );
$word_press_state           = $word_press_enabled ? __( 'Enabled', 'ran-booster' ) : __( 'Disabled', 'ran-booster' );
$word_press_action_url      = null;
$word_press_action_label    = null;
if ( ! $word_press_enabled && 'plugin' === $package_view->get_type() && current_user_can( 'activate_plugins' ) ) {
	$word_press_action_url   = add_query_arg(
		array(
			'action'   => 'activate',
			'plugin'   => $identifier_value,
			'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $identifier_value ),
		),
		admin_url( 'plugins.php' )
	);
	$word_press_action_label = __( 'Activate plugin', 'ran-booster' );
} elseif ( ! $word_press_enabled && 'theme' === $package_view->get_type() && current_user_can( is_multisite() ? 'manage_network_themes' : 'switch_themes' ) ) {
	$word_press_action_url   = add_query_arg(
		array(
			'action'     => is_multisite() ? 'enable' : 'activate',
			'stylesheet' => $identifier_value,
			'_wpnonce'   => wp_create_nonce( ( is_multisite() ? 'enable-theme_' : 'switch-theme_' ) . $identifier_value ),
		),
		is_multisite() ? network_admin_url( 'themes.php' ) : admin_url( 'themes.php' )
	);
	$word_press_action_label = is_multisite() ? __( 'Enable theme', 'ran-booster' ) : __( 'Activate theme', 'ran-booster' );
}
$show_package_operation_actions = $show_branch_operations || ( is_string( $word_press_action_url ) && is_string( $word_press_action_label ) );
$package_settings_save_label    = 'plugin' === $package_view->get_type()
	? __( 'Save plugin settings', 'ran-booster' )
	: __( 'Save theme settings', 'ran-booster' );
$source_summary                 = 'branch' === $package_current_source
	? sprintf(
		/* translators: %s is the repository branch name. */
		__( 'Branch · %s', 'ran-booster' ),
		'' !== (string) $package->get_branch() ? (string) $package->get_branch() : __( 'repository default', 'ran-booster' )
	)
	: (string) ( $package_source_choices[ $package_current_source ]['heading'] ?? __( 'Unavailable update source', 'ran-booster' ) );
$package_paused      = true === ( $package_paused ?? false );
$package_paused_text = sprintf(
	/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing. */
	esc_html__( 'Updates are paused by a %1$ssite setting%2$s.', 'ran-booster' ),
	current_user_can( 'manage_options' ) ? '<a href="' . esc_url( admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-' . ( 'branch' === $package_current_source ? 'branch_sources' : 'prerelease_sources' ) ) ) . '">' : '',
	current_user_can( 'manage_options' ) ? '</a>' : ''
);
$automation_summary = match ( $package->get_deployment_policy()->value ) {
	\RAN\Deployment\DeploymentPolicy::DISABLED->value => __( 'Disabled', 'ran-booster' ),
	\RAN\Deployment\DeploymentPolicy::AUTOMATIC->value => __( 'Automatic', 'ran-booster' ),
	default => __( 'Manual', 'ran-booster' ),
};
$package_receiver_ready          = ! $provider_unavailable
	&& $provider_webhook_available
	&& is_array( $package_branch_readiness )
	&& is_array( $package_branch_readiness['site'] ?? null )
	&& 'ready' === ( $package_branch_readiness['site']['status'] ?? null );
$package_verified_push_available = is_array( $package_branch_readiness )
	&& true === ( $package_branch_readiness['verified_push_available'] ?? false );
$package_verified_push_at        = $package_verified_push_available
	&& is_string( $package_branch_readiness['verified_push_at'] ?? null )
	? $package_branch_readiness['verified_push_at']
	: null;
$stored_deployment_policy        = $package->get_deployment_policy()->value;
$package_awaiting_first_push     = \RAN\Admin\PackagePagePresenter::awaiting_first_push(
	$package->get_source()->value,
	$stored_deployment_policy,
	$package_receiver_ready,
	$package_verified_push_available,
	$package_verified_push_at
);
$edit_readiness_repository       = is_array( $package_branch_readiness['repository'] ?? null )
	? $package_branch_readiness['repository']
	: null;
$edit_readiness_reasons          = is_array( $edit_readiness_repository['reason_codes'] ?? null )
	? $edit_readiness_repository['reason_codes']
	: array();
$edit_readiness_repository_id    = \RAN\Admin\AdminRoutes::repository_id( $edit_readiness_repository['repository_id'] ?? null );
$edit_push_repository_id         = '' !== $edit_readiness_repository_id
	? $edit_readiness_repository_id
	: ( ! in_array( 'repository_identity_conflict', $edit_readiness_reasons, true )
		? (string) ( $package->get_provider_repository_id() ?? '' )
		: '' );
$package_push_setup_url          = $package_awaiting_first_push
	? \RAN\Admin\PackagePagePresenter::push_to_deploy_url( $admin_url, $stored_provider_code, $edit_push_repository_id, ! $provider_unavailable )
	: null;

?>
<div class="ran-booster-package-settings__heading">
	<h2 class="ran-booster-page-heading__title"><?php echo esc_html( sprintf( /* translators: %s is the item being edited. */ __( 'Edit %s', 'ran-booster' ), $package->name ) ); ?></h2>
	<?php if ( true === ( $package_working_copy ?? false ) ) { ?>
		<?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Working copy', 'ran-booster' ), 'warning' ); ?>
	<?php } ?>
</div>

<?php if ( $provider_unavailable ) { ?>
	<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error">
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
		<p><strong><?php esc_html_e( 'Git provider unavailable.', 'ran-booster' ); ?></strong>
			<?php
			if ( isset( $selected_provider_option['unavailable_message'] ) ) {
				echo esc_html( $selected_provider_option['unavailable_message'] );
			} else {
				echo wp_kses_post(
					sprintf(
						/* translators: 1: opening link tag to where the provider is restored, or nothing; 2: closing link tag, or nothing. */
						esc_html__( 'This package remains linked, but it cannot be deployed or changed except to turn updates off until its Git provider is %1$sregistered again%2$s.', 'ran-booster' ),
						current_user_can( 'manage_options' ) ? '<a href="' . esc_url( add_query_arg( $package_provider_settings['restore_args'] ?? array( 'page' => 'ran-booster-extensions' ), $package_view->get_admin_url() ) ) . '">' : '',
						current_user_can( 'manage_options' ) ? '</a>' : ''
					)
				);
			}
			?>
		</p>
		<p>
			<?php esc_html_e( 'Git provider:', 'ran-booster' ); ?> <code><?php echo esc_html( $stored_provider_code ); ?></code><br>
			<?php esc_html_e( 'Repository:', 'ran-booster' ); ?> <code><?php echo esc_html( (string) $package->repository ); ?></code><br>
			<?php esc_html_e( 'Git provider repository ID:', 'ran-booster' ); ?> <code><?php echo esc_html( (string) ( $package->get_provider_repository_id() ?? '' ) ); ?></code>
		</p>
		</div>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?>
	</div>
<?php } ?>

<div class="ran-booster-package-settings">
	<div class="ran-booster-package-settings__main">
		<?php if ( $package_source_unavailable ) { ?>
			<section class="ran-booster-settings-section" aria-labelledby="ran-booster-package-source-unavailable-heading">
				<header class="ran-booster-settings-section__header">
					<h3 id="ran-booster-package-source-unavailable-heading" class="ran-booster-section__title"><?php esc_html_e( 'Update source unavailable', 'ran-booster' ); ?></h3>
					<p class="ran-booster-section__description"><?php esc_html_e( 'The package remains linked, but its update source controls require an add-on that is not currently available.', 'ran-booster' ); ?></p>
				</header>
				<div class="ran-booster-settings-section__body">
					<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
						<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
						<p>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: 1: opening link tag to Extensions, or nothing; 2: closing link tag, or nothing. */
								esc_html__( 'Booster will not reinterpret this package as a branch deployment. Restore the update source %1$sadd-on%2$s to manage updates or unlink the package.', 'ran-booster' ),
								current_user_can( 'manage_options' ) ? '<a href="' . esc_url( add_query_arg( 'page', 'ran-booster-extensions', $admin_url ) ) . '">' : '',
								current_user_can( 'manage_options' ) ? '</a>' : ''
							)
						);
						?>
						</p>
						</div>
						<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
					</div>
					<div class="ran-booster-settings-actions" role="group" aria-label="<?php esc_attr_e( 'Package settings actions', 'ran-booster' ); ?>">
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
					</div>
				</div>
			</section>
		<?php } else { ?>
			<form id="ran-booster-package-edit-form" action="" method="POST" data-ran-booster-package-mutation <?php echo $submitted_action === $package_view->get_action( 'edit' ) ? 'data-ran-booster-attempted' : ''; ?>>
						<?php \RAN\Admin\Component\NonceField::print( $package_view->get_action( 'edit' ) ); ?>
						<?php if ( $show_branch_operations ) { ?>
							<input type="hidden" name="_ran_booster_reinstall_nonce" value="<?php echo esc_attr( wp_create_nonce( $package_view->get_action( 'update' ) ) ); ?>">
						<?php } ?>
						<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'edit' ) ); ?>">
						<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo esc_attr( $identifier_value ); ?>">
						<?php require __DIR__ . '/expected-package.php'; ?>
						<input type="hidden" name="ran_booster[provider_repository_id]" class="ran-booster-provider-repository-id-input" value="<?php echo esc_attr( $provider_repository_id ); ?>">
						<input type="hidden" name="ran_booster[provider_repository_identity_source]" class="ran-booster-provider-repository-identity-source-input" value="<?php echo esc_attr( $provider_repository_identity_source ); ?>">
						<input type="hidden" name="ran_booster[public_lookup_profile_id]" class="ran-booster-public-lookup-profile-input" value="<?php echo esc_attr( $public_lookup_profile_id ); ?>">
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
					<h3 id="ran-booster-package-operation-heading" class="ran-booster-section__title"><?php esc_html_e( 'Package operation', 'ran-booster' ); ?></h3>
				</header>
				<div class="ran-booster-settings-section__body">
					<?php
					$package_field_form             = 'ran-booster-package-edit-form';
					$package_automation_source      = $package_current_source;
					$package_operation_layout       = true;
					$package_operation_actions_html = '';
					$package_operation_notice_html  = '';
					ob_start();
					if ( $release_managed ) {
						/**
						 * Lets an add-on append source-specific buttons to the Package operations group.
						 *
						 * @param string $package_current_source Current package update source.
						 * @param string $package_source_view    Update source selected for this view.
						 * @param string $type                  Package type.
						 * @param string $identifier            Installed package identifier.
						 * @param int    $source_revision       Package source revision.
						 */
						do_action( 'ran_booster_admin_package_operation_actions', $package_current_source, $package_source_view, $package_view->get_type(), $identifier_value, $package->get_source_revision() );
					}
					$package_add_on_operation_actions = trim( (string) ob_get_clean() );
					if ( $show_package_operation_actions || '' !== $package_add_on_operation_actions ) {
						ob_start();
						?>
					<div class="ran-booster-package-operation-settings__actions" role="group" aria-label="<?php esc_attr_e( 'Package operations', 'ran-booster' ); ?>">
						<?php if ( is_string( $word_press_action_url ) && is_string( $word_press_action_label ) ) { ?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $word_press_action_url ); ?>"><?php echo esc_html( $word_press_action_label ); ?></a>
						<?php } ?>
						<?php if ( $show_branch_operations ) { ?>
							<?php require __DIR__ . '/reinstall.php'; ?>
						<?php } ?>
						<?php echo $package_add_on_operation_actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Add-on hook output is rendered as-is, like other package hooks. ?>
					</div>
						<?php
						$package_operation_actions_html = (string) ob_get_clean();
					}
					if ( $package_paused ) {
						$package_operation_notice_html = '<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>' . wp_kses_post( $package_paused_text ) . ' ' . esc_html__( 'Changes here are saved and apply only when re-enabled.', 'ran-booster' ) . '</p></div>' . \RAN\Admin\Component\NoticeIcon::markup( 'warning' ) . '</div>';
					}
					require __DIR__ . '/fields/deployment-policy.php';
					unset( $package_field_form, $package_operation_layout, $package_operation_actions_html, $package_operation_notice_html, $package_add_on_operation_actions );
					?>
				</div>
			</div></div></section>

			<div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-package-settings__save-card">
				<div class="ran-wp-ui-card__content ran-booster-package-settings__save-actions" role="group" aria-label="<?php esc_attr_e( 'Package settings actions', 'ran-booster' ); ?>">
					<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" form="ran-booster-package-edit-form" id="ran-booster-package-settings-save" data-ran-booster-package-settings-save data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-package-mutation-error" data-ran-booster-package-mutation hx-post="<?php echo esc_url( wp_make_link_relative( $settings_save_url ) ); ?>" hx-target="#ran-booster-package-edit-region" hx-select="#ran-booster-package-edit-region" hx-swap="outerHTML show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-include="#ran-booster-package-edit-form, [form=&quot;ran-booster-package-edit-form&quot;]" <?php disabled( ! $can_save_package_settings ); ?><?php echo $can_disable_updates_only ? ' data-ran-booster-disable-updates-only="1"' : ''; ?> data-ran-booster-busy-label="<?php echo esc_attr( __( 'Saving…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Saving package settings. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php echo esc_html( $package_settings_save_label ); ?></button>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
				</div>
			</div>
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
				<p class="ran-booster-package-summary__value"><?php echo esc_html( $source_summary ); ?></p>
				<p class="ran-booster-package-summary__meta">
					<?php if ( $provider_unavailable ) { ?>
						<code><?php echo esc_html( (string) $package->repository ); ?></code>
					<?php } else { ?>
						<a href="<?php echo esc_url( $repository_url ); ?>" class="ran-booster-repository-link" data-repository-base="<?php echo esc_attr( $stored_repository_url_base ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open repository', 'ran-booster' ); ?><span class="screen-reader-text"> <?php echo esc_html( (string) $package->repository ); ?></span> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
					<?php } ?>
				</p>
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
			<p class="ran-booster-package-summary__value"><?php echo esc_html( $automation_summary ); ?></p>
			<?php if ( $package_awaiting_first_push ) { ?>
				<p class="ran-booster-package-summary__meta ran-booster-package-summary__push-state">
					<?php if ( null !== $package_push_setup_url ) { ?>
						<a href="<?php echo esc_url( $package_push_setup_url ); ?>"><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></a>
					<?php } else { ?>
						<?php esc_html_e( 'No push received yet', 'ran-booster' ); ?>
					<?php } ?>
				</p>
			<?php } ?>
			<p class="ran-booster-package-summary__meta"><?php esc_html_e( 'Source changes reset Automatic to Manual', 'ran-booster' ); ?></p>
		</div>
		<div>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'WordPress state', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value"><?php echo esc_html( $word_press_state ); ?></p>
			<p class="ran-booster-package-summary__meta"><?php esc_html_e( 'Independent of package source', 'ran-booster' ); ?></p>
			<?php
			$word_press_screen_url = 'plugin' === $package_view->get_type()
				? ( current_user_can( is_multisite() ? 'manage_network_plugins' : 'activate_plugins' ) ? ( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ) : '' )
				: ( current_user_can( is_multisite() ? 'manage_network_themes' : 'switch_themes' ) ? ( is_multisite() ? network_admin_url( 'themes.php' ) : admin_url( 'themes.php' ) ) : '' );
			if ( '' !== $word_press_screen_url ) {
				?>
				<p class="ran-booster-package-summary__meta"><a href="<?php echo esc_url( $word_press_screen_url ); ?>"><?php echo esc_html( 'plugin' === $package_view->get_type() ? __( 'Open WordPress Plugins', 'ran-booster' ) : __( 'Open WordPress Themes', 'ran-booster' ) ); ?></a></p>
			<?php } ?>
		</div>
	</aside>
</div>
<?php // End of package template. ?>
