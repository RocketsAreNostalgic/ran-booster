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
 *     credentials_url: string, available: bool, browse: bool,
 *     provider_default_public_lookup_profile: bool, deploy: bool, webhooks: bool,
 *     default_credential_id: string, credential_kind_labels?: array<string, string>,
 *     credential_example?: string, credential_permission_hint?: string, trust_notice?: ?string,
 *     public_lookup: array{supports_default: bool, configured_id: string, configured_label: string, stale: bool}|null,
 *     credential_profiles: list<array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool}>
 *   }>,
 *   restore_args?: array<string, string>,
 *   unavailable_notice_html?: string
 * } $package_provider_settings
 * @var \RAN\Admin\PackagePagePresenter $package_view
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// The dispatcher verifies the action nonce before this template repopulates submitted values.

$can_connect           = current_user_can( 'manage_options' )
	&& current_user_can( 'theme' === $package_view->get_type() ? 'install_themes' : 'install_plugins' )
	&& current_user_can( 'theme' === $package_view->get_type() ? 'update_themes' : 'update_plugins' );
$connect_identifier    = $can_connect && isset( $connect_identifier ) && is_string( $connect_identifier ) && 1 === preg_match( '//u', $connect_identifier ) ? $connect_identifier : '';
$connect_data          = $can_connect && isset( $connect_choices ) && is_array( $connect_choices ) ? $connect_choices : null;
$package_type_icon     = 'theme' === $package_view->get_type() ? 'site-frame' : 'blocks';
$package_create_title  = 'theme' === $package_view->get_type()
	? __( 'Install new theme', 'ran-booster' )
	: __( 'Install new plugin', 'ran-booster' );
$provider_options      = $package_provider_settings['providers'];
$default_provider_code = $package_provider_settings['default_provider'];
?>
<section class="ran-booster-page-shell ran-booster-package-create" aria-labelledby="ran-booster-package-create-heading">
	<?php \RAN\Admin\Component\PageHeader::print( $package_type_icon, $package_create_title, 'ran-booster-package-create-heading', __( 'Install a plugin or theme directly from a Git repository.', 'ran-booster' ) ); ?>
<?php
if ( array() === $provider_options ) {
	$empty_provider_notice = is_string( $package_provider_settings['unavailable_notice_html'] ?? null ) && '' !== $package_provider_settings['unavailable_notice_html']
		? $package_provider_settings['unavailable_notice_html']
		: \RAN\Admin\GitHubSupplierNotice::active_recovery_html(
			__( "No Git provider is available because Booster's GitHub module could not load.", 'ran-booster' )
		);
	if ( null === $empty_provider_notice ) {
		// Nothing can be installed without a Git provider; the link goes to where one is restored.
		$extensions_link       = current_user_can( 'manage_options' ) ? '<a href="' . esc_url( add_query_arg( $package_provider_settings['restore_args'] ?? array( 'page' => 'ran-booster-extensions' ), $package_view->get_admin_url() ) ) . '">' : '';
		$empty_provider_notice = sprintf(
			/* translators: 1: opening link tag to Extensions, or nothing; 2: closing link tag, or nothing. */
			esc_html__( 'No Git provider is available. %1$sRestore one%2$s before installing a package.', 'ran-booster' ),
			$extensions_link,
			'' === $extensions_link ? '' : '</a>'
		);
	}
	\RAN\Admin\Component\AdminNotice::print( 'warning', '<p>' . wp_kses_post( $empty_provider_notice ) . '</p>' );
	echo '</section>';
	return;
}
// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
$submitted_package = isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] )
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; output is escaped in the field and the action handler owns nonce verification.
	? $_POST['ran_booster']
	: array();
$submitted_action                 = isset( $submitted_package['action'] ) && is_scalar( $submitted_package['action'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['action'] ) )
	: '';
$install_lookup_result            = $package_view->take_install_lookup_result();
$install_subdirectory_error       = $package_view->take_install_subdirectory_error();
$install_subdirectory_error_taken = true;
$package_field_errors             = \RAN\Admin\PackageAdminController::take_form_field_errors( 'create:' . $package_view->get_type() );
$package_field_errors_taken       = true;
$has_repository_submit_error      = isset( $package_field_errors['repository'] ) && '' !== $package_field_errors['repository'];
$has_subdirectory_error           = ( is_string( $install_subdirectory_error ) && '' !== $install_subdirectory_error )
	|| ( isset( $package_field_errors['subdirectory'] ) && '' !== $package_field_errors['subdirectory'] );
$package_first_error_field        = match ( true ) {
	$has_repository_submit_error => 'repository',
	isset( $package_field_errors['branch'] ) && '' !== $package_field_errors['branch'] => 'branch',
	$has_subdirectory_error => 'subdirectory',
	default => '',
};
$package_summary_errors = array();
if ( count( $package_field_errors ) > 1 ) {
	foreach ( array(
		'repository'   => 'ran-booster-repository-name',
		'branch'       => 'ran-booster-repository-branch',
		'subdirectory' => 'ran-booster-repository-subdirectory',
	) as $error_field => $error_target_id ) {
		if ( isset( $package_field_errors[ $error_field ] ) ) {
			$package_summary_errors[ $error_target_id ] = $package_field_errors[ $error_field ];
		}
	}
}
$selected_credential_id = isset( $submitted_package['credential_id'] ) && is_scalar( $submitted_package['credential_id'] )
	? sanitize_text_field( wp_unslash( (string) $submitted_package['credential_id'] ) )
	: ( isset( $return_credential_id ) && is_string( $return_credential_id ) ? $return_credential_id : '' );
// A failed Connect submission keeps its chosen package; otherwise an entry link may preselect one (#959, #1515).
$selected_connect        = isset( $submitted_package['connect'] ) && is_scalar( $submitted_package['connect'] )
	? wp_unslash( (string) $submitted_package['connect'] )
	: $connect_identifier;
$selected_connect_choice = null;
foreach ( $connect_data['choices'] ?? array() as $connect_choice ) {
	if ( $connect_choice['eligible'] && $connect_choice['identifier'] === $selected_connect ) {
		$selected_connect_choice = $connect_choice;
		break;
	}
}
$selected_connect         = null === $selected_connect_choice ? '' : $selected_connect;
$repository_value         = isset( $submitted_package['repository'] ) && is_scalar( $submitted_package['repository'] )
	? wp_unslash( (string) $submitted_package['repository'] )
	: ( $can_connect && isset( $connect_repository ) && is_string( $connect_repository )
		? $connect_repository
		: ( isset( $return_repository ) && is_string( $return_repository ) ? $return_repository : '' ) );
$branch_value             = isset( $submitted_package['branch'] ) && is_scalar( $submitted_package['branch'] )
	? wp_unslash( (string) $submitted_package['branch'] )
	: '';
$branch_auto_filled_value = isset( $submitted_package['branch_auto_filled_value'] ) && is_scalar( $submitted_package['branch_auto_filled_value'] )
	? trim( wp_unslash( (string) $submitted_package['branch_auto_filled_value'] ) )
	: '';
$branch_was_auto_filled   = '' !== $branch_auto_filled_value && trim( $branch_value ) === $branch_auto_filled_value;
$subdirectory_value       = isset( $submitted_package['subdirectory'] ) && is_scalar( $submitted_package['subdirectory'] )
	? wp_unslash( (string) $submitted_package['subdirectory'] )
	: ( $can_connect && isset( $connect_subdirectory ) && is_string( $connect_subdirectory ) ? $connect_subdirectory : '' );
$connect_working_copy     = is_array( $selected_connect_choice ) ? $selected_connect_choice['working_copy'] : '';
// A working copy connects link-only, so Updates is fixed to Disabled (#1424).
$deployment_policy                   = '' !== $connect_working_copy
	? \RAN\Deployment\DeploymentPolicy::DISABLED->value
	: ( isset( $submitted_package['deployment_policy'] ) && is_scalar( $submitted_package['deployment_policy'] )
		? sanitize_key( wp_unslash( (string) $submitted_package['deployment_policy'] ) )
		: ( is_string( $return_deployment_policy ?? null ) && null !== \RAN\Deployment\DeploymentPolicy::tryFrom( $return_deployment_policy )
			? $return_deployment_policy
			: \RAN\Deployment\DeploymentPolicy::MANUAL->value ) );
$release_install_failed              = true === ( $release_install_failed ?? false );
$provider_code                       = isset( $submitted_package['provider'] ) && is_scalar( $submitted_package['provider'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['provider'] ) )
	: ( $can_connect && isset( $connect_provider ) && is_string( $connect_provider ) ? $connect_provider : $default_provider_code );
$provider_repository_id              = isset( $submitted_package['provider_repository_id'] ) && is_scalar( $submitted_package['provider_repository_id'] )
	? (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', wp_unslash( (string) $submitted_package['provider_repository_id'] ) )
	: '';
$provider_repository_identity_source = isset( $submitted_package['provider_repository_identity_source'] ) && is_scalar( $submitted_package['provider_repository_identity_source'] )
	? sanitize_key( wp_unslash( (string) $submitted_package['provider_repository_identity_source'] ) )
	: 'manual';

$lookup_found = is_array( $install_lookup_result )
	&& true === ( $install_lookup_result['success'] ?? false )
	&& 'lookup' === ( $install_lookup_result['mode'] ?? '' )
	&& is_array( $install_lookup_result['data']['repository'] ?? null );

$lookup_match          = null;
$auto_selected_connect = '';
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
	// Detect unique managed or installed matches at lookup so no-JS pivots or prevents dead-end installs (#1473, #1781).
	if ( is_array( $connect_data ) && '' === $selected_connect ) {
		$lookup_provider = (string) ( $looked_up_repository['provider'] ?? '' );
		$lookup_id       = (string) ( $looked_up_repository['provider_repository_id'] ?? '' );
		$lookup_folder   = trim( $subdirectory_value, " \t/" );
		$managed_matches = array();
		foreach ( $connect_data['managed'] as $managed_repository ) {
			if ( '' !== $lookup_id && $managed_repository['provider'] === $lookup_provider && $managed_repository['repository_id'] === $lookup_id && $managed_repository['subdirectory'] === $lookup_folder ) {
				$managed_matches[] = $managed_repository;
			}
		}
		if ( 1 === count( $managed_matches ) ) {
			$lookup_match = array( 'managed', $managed_matches[0]['name'], $managed_matches[0]['url'] );
		} elseif ( array() === $managed_matches ) {
			$lookup_locator    = (string) ( $looked_up_repository['locator'] ?? '' );
			$installed_matches = array();
			if ( '' !== $lookup_locator ) {
				foreach ( $connect_data['choices'] as $lookup_choice ) {
					if ( $lookup_choice['eligible'] && $lookup_choice['provider'] === $lookup_provider && 0 === strcasecmp( $lookup_choice['repository'], $lookup_locator ) ) {
						$installed_matches[] = $lookup_choice;
					}
				}
			}
			if ( 1 === count( $installed_matches ) ) {
				$lookup_choice           = $installed_matches[0];
				$lookup_match            = array(
					'installed',
					$lookup_choice['name'],
					add_query_arg(
						array(
							'page'    => $package_view->get_create_page_slug(),
							'connect' => rawurlencode( $lookup_choice['identifier'] ),
						),
						$package_view->get_admin_url()
					),
					$lookup_choice['identifier'],
				);
				$selected_connect        = $lookup_choice['identifier'];
				$auto_selected_connect   = $lookup_choice['identifier'];
				$selected_connect_choice = $lookup_choice;
				$connect_working_copy    = $lookup_choice['working_copy'];
				if ( '' !== $connect_working_copy ) {
					$deployment_policy = \RAN\Deployment\DeploymentPolicy::DISABLED->value;
				}
			}
		}
	}
} elseif ( is_array( $install_lookup_result ) ) {
	if ( $branch_was_auto_filled ) {
		$branch_value = '';
	}
	$branch_auto_filled_value = '';
}
$is_managed_lookup_match = is_array( $lookup_match ) && 'managed' === $lookup_match[0];

// Only an Update URI that names the repository locks it; an entry link's &repository= fills it unlocked.
$repository_update_uri_locked = is_array( $selected_connect_choice ) && '' !== $selected_connect_choice['repository'];
if ( $repository_update_uri_locked && ! isset( $submitted_package['repository'] ) ) {
	$repository_value = $selected_connect_choice['repository'];
}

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
$provider_browse_available     = $selected_provider_option['browse'];
$provider_webhook_available    = $selected_provider_option['webhooks'];
$package_mutation_available    = isset( $package_mutation_available ) ? true === $package_mutation_available : true;
$release_managed               = false;
$repository_read_only          = false;
$branch_read_only              = false;
$package_source_choices        = isset( $package_source ) && is_array( $package_source['choices'] ?? null ) ? $package_source['choices'] : array();
$package_advanced_sections     = isset( $package_source ) && is_array( $package_source['advanced_sections'] ?? null ) ? $package_source['advanced_sections'] : array();
$package_source_view           = 'branch';
$package_source_mode           = 'create';
$has_blocking_repository_error = $has_repository_submit_error
	|| ( is_array( $install_lookup_result )
		&& false === ( $install_lookup_result['success'] ?? null )
		&& 'repository' === ( $install_lookup_result['data']['field'] ?? '' ) );
$has_blocking_lookup_error     = $has_repository_submit_error
	|| ( is_array( $install_lookup_result )
		&& false === ( $install_lookup_result['success'] ?? null )
		&& in_array( $install_lookup_result['data']['field'] ?? '', array( 'repository', 'credential' ), true ) );
$repository_found              = $lookup_found
	|| $has_subdirectory_error
	|| ( ( $submitted_action === $package_view->get_action( 'install' ) || $release_install_failed )
		&& ! $has_blocking_lookup_error
		&& '' !== trim( $repository_value ) );
$package_repository_ready      = ! $has_blocking_repository_error
	&& '' !== trim( $repository_value )
	&& strlen( $repository_value ) <= 512
	&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $repository_value );
$is_linking                    = '' !== $selected_connect;
$connect_older_commit          = $package_view->take_connect_older();
$connect_older                 = null !== $connect_older_commit;
$summary_provider_label        = $selected_provider_option['label'];
$summary_access_label          = __( 'Public', 'ran-booster' );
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
	\RAN\Deployment\DeploymentPolicy::DISABLED->value  => _x( 'Disabled', 'updates policy', 'ran-booster' ),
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
$admin_url             = $package_view->get_admin_url();
$connect_docs_url      = $admin_url . '?page=ran-booster&tab=documentation#ran-booster-connecting-packages';
$connect_type_label    = $package_view->get_type();
$connect_primary_label = match ( true ) {
	'' === $selected_connect => '',
	'' !== $connect_working_copy => 'theme' === $connect_type_label ? __( 'Connect theme', 'ran-booster' ) : __( 'Connect plugin', 'ran-booster' ),
	default => __( 'Replace files and connect', 'ran-booster' ),
};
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
// Explicit canonical action excludes transient ran_booster_release_* PRG query params on POST.
$create_form_action_args = array(
	'page' => $package_view->get_create_page_slug(),
);
if ( '' !== $selected_connect ) {
	$create_form_action_args['connect'] = rawurlencode( $selected_connect );
}
$create_form_action_url = add_query_arg(
	$create_form_action_args + array_map( 'rawurlencode', is_array( $package_return_args ?? null ) ? $package_return_args : array() ),
	$admin_url
);

?>

<div id="ran-booster-package-create-region" class="ran-booster-package-settings ran-booster-package-settings--create">
	<div class="ran-booster-package-settings__main">
		<?php if ( ! empty( $install_local_development_notice ) ) { ?>
			<?php
			\RAN\Admin\Component\AdminNotice::print_text(
				'info',
				__( 'Booster never overwrites a folder under version control. Set Updates to Disabled for other packages you edit.', 'ran-booster' ),
				array(
					'title'          => __( 'Local development detected', 'ran-booster' ),
					'actions'        => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $admin_url . '?page=ran-booster&tab=documentation#ran-booster-file-protection' ) . '">' . esc_html__( 'Learn about local development', 'ran-booster' ) . '</a>',
					'dismissible'    => true,
					'dismiss_button' => true,
					'attributes'     => array(
						'data-ran-booster-development-safety' => true,
						'data-ran-booster-notice-state' => \RAN\Admin\DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE,
					),
				)
			);
			?>
		<?php } ?>
		<form
			id="ran-booster-package-create-form"
			action="<?php echo esc_url( $create_form_action_url ); ?>"
			method="POST"
			novalidate
			data-ran-booster-package-mutation
			data-ran-booster-native-submit
			data-ran-booster-submit-busy
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dispatcher verifies the action nonce before failed form repopulation. ?>
			<?php echo $submitted_action === $package_view->get_action( 'install' ) ? 'data-ran-booster-attempted' : ''; ?>
			<?php echo array() !== $package_summary_errors ? 'aria-describedby="ran-booster-package-error-summary"' : ''; ?>
			data-ran-booster-package-create="1"
			data-ran-booster-repository-found="<?php echo esc_attr( $repository_found ? '1' : '0' ); ?>"
			<?php echo $release_install_failed ? 'data-ran-booster-release-install-failed="1"' : ''; ?>
			<?php echo $release_install_failed && 'prerelease' === ( $return_release_channel ?? '' ) ? 'data-ran-booster-return-release-channel="prerelease"' : ''; ?>
			data-ran-booster-explicit-provider="<?php echo esc_attr( $explicit_provider ? '1' : '0' ); ?>"
			data-ran-booster-open-picker="<?php echo esc_attr( $open_repository_picker ? '1' : '0' ); ?>"
			data-ran-booster-package-mutation-available="<?php echo esc_attr( $package_mutation_available ? '1' : '0' ); ?>"
			<?php echo $is_managed_lookup_match ? 'data-ran-booster-managed-match="1"' : ''; ?>
			<?php if ( '' !== $auto_selected_connect ) { ?>
				data-ran-booster-auto-selected-connect="<?php echo htmlspecialchars( $auto_selected_connect, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers match option values verbatim. ?>"
			<?php } ?>
		>
			<?php
			\RAN\Admin\Component\AdminNotice::print_field_error_summary(
				$package_summary_errors,
				'ran-booster-package-error-summary',
				__( 'Review the highlighted fields before saving.', 'ran-booster' ),
				array( 'data-ran-booster-package-error-summary' => true )
			);
			?>
			<?php \RAN\Admin\Component\NonceField::print( $package_view->get_action( 'install' ) ); ?>
			<?php if ( $package_mutation_available && '' === $managed_package_identifier && ! $is_managed_lookup_match ) { ?>
				<button type="submit" class="screen-reader-text hide-if-js" tabindex="-1" aria-hidden="true" data-ran-booster-default-submit></button>
			<?php } ?>
			<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'install' ) ); ?>">
			<?php $escaped_provider_repository_id = htmlspecialchars( $provider_repository_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
			<input type="hidden" name="ran_booster[provider_repository_id]" class="ran-booster-provider-repository-id-input" value="<?php echo $escaped_provider_repository_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like opaque repository IDs such as repo&amp;id or repo&#65;id survive browser attribute round-trip. ?>">
			<input type="hidden" name="ran_booster[provider_repository_identity_source]" class="ran-booster-provider-repository-identity-source-input" value="<?php echo esc_attr( $provider_repository_identity_source ); ?>">
			<input type="hidden" name="ran_booster[branch_auto_filled_value]" class="ran-booster-branch-auto-filled-input" value="<?php echo esc_attr( $branch_auto_filled_value ); ?>">

			<?php require __DIR__ . '/repository-configuration.php'; ?>

			<?php require __DIR__ . '/source-settings.php'; ?>

			<?php \RAN\Admin\Component\AdminCard::open( 'package-create', tag: 'section', classes: array( 'ran-booster-settings-section', 'ran-booster-package-operation-settings' ), aria_labelledby: 'ran-booster-package-operation-heading' ); ?>
				<header class="ran-booster-settings-section__header">
					<h3 id="ran-booster-package-operation-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'sync', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Updates', 'ran-booster' ); ?></span></span></h3>
				</header>
				<div class="ran-booster-settings-section__body ran-booster-settings-section__body--footed">
					<?php if ( '' !== $connect_working_copy ) { ?>
						<input type="hidden" name="ran_booster[deployment_policy]" value="<?php echo esc_attr( \RAN\Deployment\DeploymentPolicy::DISABLED->value ); ?>">
					<?php } ?>
					<fieldset <?php disabled( ! $package_mutation_available || '' !== $connect_working_copy ); ?>>
						<div class="ran-booster-settings-fields">
							<?php
							// The Updates field uses the same layout as the Edit Package operation card; the hint and the pause warning follow the active source.
							$package_policy_source_toggle  = true;
							$package_policy_labelled_by    = 'ran-booster-package-operation-heading';
							$package_operation_notice_html = '';
							if ( true === ( $package_branch_paused ?? false ) ) {
								$package_settings_linked       = current_user_can( 'manage_options' );
								$package_operation_notice_html = \RAN\Admin\Component\AdminNotice::markup(
									'warning',
									'<p>' . wp_kses_post(
										sprintf(
											/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing. */
											esc_html__( 'Branch installs and connections are paused by a %1$ssite setting%2$s.', 'ran-booster' ),
											$package_settings_linked ? '<a href="' . esc_url( add_query_arg( 'page', 'ran-booster-settings', $package_view->get_admin_url() ) . '#ran-booster-general-branch_sources' ) . '">' : '',
											$package_settings_linked ? '</a>' : ''
										)
									) . '</p>',
									array(
										'id'         => 'ran-booster-branch-paused-warning',
										'attributes' => array( 'data-ran-booster-policy-source' => 'branch' ),
									)
								);
							}
							require __DIR__ . '/fields/deployment-policy.php';
							unset( $package_policy_source_toggle, $package_policy_labelled_by, $package_operation_notice_html );
							?>
						</div>
					</fieldset>
					<div data-ran-booster-branch-install-actions>
						<div data-ran-booster-branch-link-choice>
							<?php // Replacing an installed package's files needs explicit consent; with JavaScript the dialog asks and ticks this box (#1424). ?>
							<fieldset class="ran-booster-package-link-choice" data-ran-booster-connect-confirm<?php echo '' !== $selected_connect && '' === $connect_working_copy ? '' : ' hidden'; ?> <?php disabled( ! $package_mutation_available ); ?>>
								<div class="ran-booster-settings-fields">
									<div class="ran-booster-settings-field ran-booster-settings-field--wide">
										<?php
										$bound_connect_short_sha = $connect_older
											&& is_string( $connect_older_commit )
											&& 1 === preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/i', $connect_older_commit )
											? substr( $connect_older_commit, 0, 7 )
											: '';
										$connect_replace_help    = match ( true ) {
											'theme' === $connect_type_label && '' !== $trimmed_branch && '' !== $bound_connect_short_sha => sprintf(
												/* translators: 1: Git provider label, 2: repository branch name, 3: short commit hash. */
												__( 'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (branch %2$s, commit %3$s). Any file changes you have made locally will be lost.', 'ran-booster' ),
												$summary_provider_label,
												$trimmed_branch,
												$bound_connect_short_sha
											),
											'theme' === $connect_type_label && '' !== $trimmed_branch => sprintf(
												/* translators: 1: Git provider label, 2: repository branch name. */
												__( 'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (branch %2$s). Any file changes you have made locally will be lost.', 'ran-booster' ),
												$summary_provider_label,
												$trimmed_branch
											),
											'theme' === $connect_type_label => sprintf(
												/* translators: %s: Git provider label. */
												__( 'When connecting an already installed theme, Booster downloads and replaces its files from %s (default branch). Any file changes you have made locally will be lost.', 'ran-booster' ),
												$summary_provider_label
											),
											'' !== $trimmed_branch && '' !== $bound_connect_short_sha => sprintf(
												/* translators: 1: Git provider label, 2: repository branch name, 3: short commit hash. */
												__( 'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (branch %2$s, commit %3$s). Any file changes you have made locally will be lost.', 'ran-booster' ),
												$summary_provider_label,
												$trimmed_branch,
												$bound_connect_short_sha
											),
											'' !== $trimmed_branch => sprintf(
												/* translators: 1: Git provider label, 2: repository branch name. */
												__( 'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (branch %2$s). Any file changes you have made locally will be lost.', 'ran-booster' ),
												$summary_provider_label,
												$trimmed_branch
											),
											default => sprintf(
												/* translators: %s: Git provider label. */
												__( 'When connecting an already installed plugin, Booster downloads and replaces its files from %s (default branch). Any file changes you have made locally will be lost.', 'ran-booster' ),
												$summary_provider_label
											),
										};
										?>
										<label>
											<input type="checkbox" name="ran_booster[confirm_replace]" value="1" aria-describedby="ran-booster-connect-replace-help" data-ran-booster-connect-confirm-replace <?php checked( $connect_older ); ?>>
											<?php esc_html_e( 'I understand this will replace the installed files.', 'ran-booster' ); ?>
										</label>
										<p class="description" id="ran-booster-connect-replace-help"><?php echo esc_html( $connect_replace_help ); ?></p>
									</div>
									<?php if ( $connect_older ) { ?>
										<div class="ran-booster-settings-field ran-booster-settings-field--wide" data-ran-booster-connect-older>
											<?php if ( is_string( $connect_older_commit ) && '' !== $connect_older_commit ) { ?>
												<input type="hidden" name="ran_booster[connect_older_commit]" value="<?php echo esc_attr( $connect_older_commit ); ?>">
											<?php } ?>
											<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-connect-older-error', __( 'This branch version is older than what\'s installed. Connecting replaces the code but cannot roll back database changes. Have a recent database backup ready. No files were changed.', 'ran-booster' ) ); ?>
											<label>
												<input type="checkbox" name="ran_booster[confirm_older]" value="1" required aria-describedby="ran-booster-connect-older-error" autofocus>
												<?php esc_html_e( 'I have a database backup. Install the older version.', 'ran-booster' ); ?>
											</label>
										</div>
									<?php } ?>
								</div>
							</fieldset>
						</div>
						<?php
						\RAN\Admin\Component\AdminNotice::print(
							'error',
							'',
							array(
								'id'         => 'ran-booster-release-install-error',
								'attributes' => array(
									'data-ran-booster-release-install-error' => true,
									'hidden' => true,
								),
							)
						);
						?>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
						<?php $package_paused_ids = true === ( $package_branch_paused ?? false ) ? ' ran-booster-branch-paused-warning' : ''; // While paused the script disables Install unless linking; the warning says why. ?>
						<div class="ran-booster-card-footer ran-booster-package-install-actions" role="group" aria-label="<?php esc_attr_e( 'Installation actions', 'ran-booster' ); ?>">
							<?php if ( '' !== $managed_package_url ) { ?>
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $managed_package_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Manage %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"<?php echo '' !== $package_paused_ids ? ' aria-describedby="ran-booster-branch-paused-warning"' : ''; ?> data-ran-booster-busy-label="<?php echo esc_attr( __( 'Installing…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Installing. This can take a few seconds.', 'ran-booster' ) ); ?>" name="ran_booster[install_another]" value="1" <?php disabled( ! $package_mutation_available || $has_blocking_lookup_error || ! $repository_found ); ?>><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></button>
							<?php } else { ?>
								<?php if ( is_array( $lookup_match ) && 'managed' === $lookup_match[0] ) { ?>
									<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $lookup_match[2] ); ?>" data-ran-booster-managed-match-link><?php echo esc_html( sprintf( /* translators: %s: plugin or theme name. */ _x( 'Manage %s', 'package name', 'ran-booster' ), $lookup_match[1] ) ); ?></a>
								<?php } ?>
								<?php
								$connect_branch_dialog_attrs = '' !== $selected_connect && ! $connect_older
									? ' data-ran-booster-connect-branch-trigger'
										. ' data-ran-booster-enhanced-mutation'
										. ' data-ran-booster-error-target="#ran-booster-package-mutation-error"'
										. ' hx-post="' . esc_url( wp_make_link_relative( $create_form_action_url ) ) . '"'
										. ' hx-trigger="ran-booster:connect-branch-dialog"'
										. ' hx-target="#ran-booster-connect-branch-dialog-host"'
										. ' hx-swap="innerHTML"'
										. ' hx-sync="this:drop"'
										. ' hx-include="#ran-booster-package-create-form"'
										. ' hx-vals=\'{"ran_booster[connect_consent_dialog]":"1"}\''
										. ' hx-push-url="false"'
										. ' hx-history="false"'
									: '';
								$primary_busy_label          = match ( true ) {
									'' !== $selected_connect && ! $connect_older => __( 'Checking…', 'ran-booster' ),
									'' !== $selected_connect                     => __( 'Connecting…', 'ran-booster' ),
									default                                      => __( 'Installing…', 'ran-booster' ),
								};
								$primary_busy_message = match ( true ) {
									'' !== $selected_connect && ! $connect_older => __( 'Checking package details. This can take a few seconds.', 'ran-booster' ),
									'' !== $selected_connect                     => __( 'Connecting. This can take a few seconds.', 'ran-booster' ),
									default                                      => __( 'Installing. This can take a few seconds.', 'ran-booster' ),
								};
	?>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"<?php echo '' !== trim( $package_paused_ids ) ? ' aria-describedby="' . esc_attr( trim( $package_paused_ids ) ) . '"' : ''; ?> data-ran-booster-install-submit="primary" data-ran-booster-install-label="<?php echo esc_attr( sprintf( /* translators: %s is plugin or theme. */ __( 'Install %s', 'ran-booster' ), $connect_type_label ) ); ?>" data-ran-booster-connect-label="<?php echo esc_attr( 'theme' === $connect_type_label ? __( 'Connect theme', 'ran-booster' ) : __( 'Connect plugin', 'ran-booster' ) ); ?>" data-ran-booster-replace-label="<?php esc_attr_e( 'Replace files and connect', 'ran-booster' ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( $primary_busy_label ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( $primary_busy_message ); ?>"<?php echo $connect_branch_dialog_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static HTMX attributes with esc_url() applied to hx-post above. ?><?php echo $is_managed_lookup_match ? ' hidden' : ''; ?> <?php disabled( ! $package_mutation_available || $has_blocking_lookup_error || ! $repository_found || $is_managed_lookup_match ); ?>><?php echo esc_html( '' !== $connect_primary_label ? $connect_primary_label : sprintf( /* translators: %s is plugin or theme. */ __( 'Install %s', 'ran-booster' ), $connect_type_label ) ); ?></button>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"<?php echo '' !== $package_paused_ids ? ' aria-describedby="ran-booster-branch-paused-warning"' : ''; ?> data-ran-booster-install-submit="another" data-ran-booster-busy-label="<?php esc_attr_e( 'Installing…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Installing and preparing another. This can take a few seconds.', 'ran-booster' ); ?>" name="ran_booster[install_another]" value="1"<?php echo '' !== $selected_connect || $is_managed_lookup_match ? ' hidden' : ''; ?> <?php disabled( ! $package_mutation_available || $has_blocking_lookup_error || ! $repository_found || $is_managed_lookup_match ); ?>><?php esc_html_e( 'Install and add another', 'ran-booster' ); ?></button>
							<?php } ?>
						</div>
					</div>
				</div>
			<?php \RAN\Admin\Component\AdminCard::close( 'section' ); ?>
		</form>
		<div hidden data-ran-booster-connect-release-dialog-host></div>
		<div id="ran-booster-connect-branch-dialog-host" hidden data-ran-booster-dialog-host data-ran-booster-connect-branch-dialog-host></div>
	</div>

	<?php
	$single_provider_extension = 1 === count( $provider_options )
		&& isset( $provider_extensions )
		&& is_array( $provider_extensions )
		&& ( $provider_extensions[ $provider_code ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
		? $provider_extensions[ $provider_code ]
		: null;
	?>
	<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone" aria-label="<?php esc_attr_e( 'Install summary', 'ran-booster' ); ?>" data-ran-booster-install-summary>
		<div data-ran-booster-install-summary-repository<?php echo $repository_found ? '' : ' hidden'; ?>>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Repository', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline">
				<?php
				if ( null !== $single_provider_extension ) {
					\RAN\Admin\Component\AdminIcon::print_provider( $single_provider_extension, 'ran-booster-icon--muted', 14, true );
				} else {
					\RAN\Admin\Component\AdminIcon::print( 'repo', 'ran-booster-icon--muted', 14 );
				}
				?>
				<span data-ran-booster-install-summary-repository-value><?php echo esc_html( $repository_found && '' !== trim( $repository_value ) ? trim( $repository_value ) : '—' ); ?></span>
			</p>
			<p class="ran-booster-package-summary__meta" data-ran-booster-install-summary-repository-meta><?php echo esc_html( $summary_repository_meta ); ?></p>
		</div>
		<div data-ran-booster-install-summary-source<?php echo $repository_found ? '' : ' hidden'; ?>>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline" data-ran-booster-install-summary-source-value>
				<span data-ran-booster-install-summary-source-label><?php esc_html_e( 'Branch', 'ran-booster' ); ?></span>
				<span data-ran-booster-install-summary-source-badge hidden><?php \RAN\Admin\Component\StatusBadge::print_intent( '', 'none' ); ?></span>
			</p>
			<p class="ran-booster-package-summary__meta" data-ran-booster-install-summary-source-meta><?php echo esc_html( $summary_branch_meta ); ?></p>
		</div>
		<div data-ran-booster-install-summary-updates>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline" data-ran-booster-install-summary-updates-value>
				<?php \RAN\Admin\Component\AdminIcon::print( 'sync', 'ran-booster-icon--muted', 14 ); ?>
				<span data-ran-booster-install-summary-updates-badge><?php \RAN\Admin\Component\StatusBadge::print_intent( $summary_updates_label, \RAN\Admin\PackageStatusProjection::policy_intent( $deployment_policy ) ); ?></span>
				<?php if ( true === ( $package_branch_paused ?? false ) ) { ?>
					<span data-ran-booster-install-summary-paused><?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Paused', 'ran-booster' ), 'warning' ); ?></span>
				<?php } ?>
			</p>
		</div>
		<div data-ran-booster-install-summary-wordpress>
			<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'WordPress', 'ran-booster' ); ?></p>
			<p class="ran-booster-package-summary__value ran-booster-package-summary__value--inline" data-ran-booster-install-summary-wordpress-value>
				<?php \RAN\Admin\Component\AdminIcon::print( $package_type_icon, 'ran-booster-icon--muted', 14 ); ?>
				<span><?php echo esc_html( $package_view->get_singular_label() ); ?></span>
				<span data-ran-booster-install-summary-wordpress-badge><?php \RAN\Admin\Component\StatusBadge::print_intent( $is_linking ? __( 'Unchanged', 'ran-booster' ) : __( 'Inactive', 'ran-booster' ), 'none' ); ?></span>
			</p>
			<p class="ran-booster-package-summary__meta" data-ran-booster-install-summary-wordpress-meta<?php echo $is_linking ? ' hidden' : ''; ?>><?php esc_html_e( 'Activate it after installing.', 'ran-booster' ); ?></p>
		</div>
	</aside>
</div>
</section>

<?php // End of package template. ?>
