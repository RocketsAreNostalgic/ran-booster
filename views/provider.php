<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Provider page shell and view dispatcher assembled by Dashboard::get_index(),
 * ProviderSettingsPresenter, and ProviderRepositoryRowsNormalizer.
 *
 * @var array{message:string,available:bool,message_html?:string}|null $github_supplier
 * @var array{sections:list<array{message:string,repositories:list<array{repository:string,url:?string}>}>}|null $webhook_rotation_notice
 * @var string $activity_url
 * @var string $credential_management_description
 * @var string $add_credential_url
 * @var array<string, mixed> $credential_form
 * @var string $credentials_url
 * @var string|null $credential_return_url
 * @var array{kind: string, heading: string, descriptions: list<string>, packages: list<array{type: string, identifier: string, display_name?: string, installed: bool, edit_url: ?string}>, replacement_options?: list<array{id: string, label: string}>, replacement_error?: string, replacement_label?: string, replacement_help?: string, transfer_public_lookup?: array{label: string, help: string, checked: bool, error?: string}, confirm_intent?: 'danger'|'primary', can_confirm: bool, confirm_label: string, cancel_url: string, form_action: string, nonce_action: ?string, hidden_fields: array<string, string>}|null $provider_confirm_action
 * @var list<array{id: string, label: string}>|null $delete_replacement_credentials
 * @var string $delete_webhook_interaction_values
 * @var string $empty_repository_description
 * @var string $install_plugin_url
 * @var string $install_theme_url
 * @var string $manual_setup_description
 * @var string $overview_url
 * @var string $provider_instructions_label
 * @var string $provider_list_action_url
 * @var string $provider_return_url
 * @var string $provider_task
 * @var string $provider_view
 * @var string $repository_list_url
 * @var string $repository_row_count_label
 * @var string $repository_webhook_description
 * @var string $requested_repository_id
 * @var string $secret_management_description
 * @var string $secrets_url
 * @var string $webhook_endpoint
 * @var string $webhook_operations_url
 * @var bool $has_credential_settings
 * @var bool $has_webhook_settings
 * @var bool $provider_has_webhook_settings
 * @var bool $repository_inventory_available
 * @var bool $repository_integration_available
 * @var bool $storage_unavailable
 * @var bool|null $storage_setup_on_save
 * @var array{message: string, settings_url: string}|null $storage_manual_setup
 * @var bool|null $file_mods_disabled
 * @var string|null $file_mods_disabled_cause
 * @var list<array<string, mixed>>|null $webhook_profiles
 * @var array<string, mixed>|null $webhook_assistance_readiness
 * @var bool $webhook_assistance_provider_capable
 * @var bool $webhook_assistance_site_ready
 * @var int $credential_row_count
 * @var int $ready_webhook_profile_count
 * @var int $webhook_row_count
 * @var int $webhook_secret_limit
 * @var bool $webhook_at_capacity
 * @var bool|null $webhook_over_limit
 * @var bool $webhook_owner_scope
 * @var int|null $branch_repository_count
 * @var int|null $verified_branch_repository_count
 * @var list<array{type:string,display_name:string,settings_url:string}>|null $automatic_branch_packages
 * @var int|null $automatic_branch_packages_omitted
 * @var list<array{step:string,message_html:string}>|null $repository_enrichment_warnings
 * @var array<string, string> $credential_scopes
 * @var array<string, string> $credential_sort_urls
 * @var array<string, string> $package_type_labels
 * @var array<string, string> $task_request_urls
 * @var array<string, string> $task_urls
 * @var array<string, string> $webhook_sort_urls
 * @var array{item_count_label:string,page_label:string,current:int,pages:int,per_page:int,action_url:string,hidden_fields:array<string,scalar>,previous_url:string,next_url:string} $credential_pagination
 * @var array<string, mixed> $provider
 * @var array<string, mixed> $provider_list_state
 * @var array{item_count_label:string,page_label:string,current:int,pages:int,per_page:int,action_url:string,hidden_fields:array<string,scalar>,previous_url:string,next_url:string,page_size:bool} $webhook_pagination
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int} $credential_list
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int} $webhook_list
 * @var array{tone: string, status: string, heading: string, description: string, affected_packages?: list<array{type: string, identifier: string, display_name?: string, installed: bool, edit_url: ?string}>, affected_packages_omitted?: int} $credential_summary
 * @var array{tone: string, status: string, heading: string, description: string} $webhook_summary
 * @var array<string, mixed>|null $selected_repository_row
 * @var array<string, mixed>|null $webhook_setup
 * @var array{configured_id: string, stale: bool}|null $public_lookup_profile
 * @var list<array<string, mixed>> $repository_table_rows
 * @var list<string> $webhook_site_reasons
 * @var \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls|null $webhook_management
 * @var \RAN\Admin\Component\AdminStatusSummaryRenderer $status_summary_renderer
 * @var \RAN\Admin\Component\RepositoryDetailRenderer $repository_detail_renderer
 * @var \RAN\Admin\Component\RepositoryTableRenderer $repository_table_renderer
 * @var \RAN\Admin\Component\ProviderManagementTableRenderer $provider_management_table_renderer
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$credentials_read_only          = isset( $file_mods_disabled ) && true === $file_mods_disabled;
$credentials_read_only_cause    = $credentials_read_only && is_string( $file_mods_disabled_cause ?? null )
	? trim( $file_mods_disabled_cause )
	: '';
$credential_authority_held      = \RAN\Secrets\CredentialAuthority::held();
$credential_replacement_options = isset( $delete_replacement_credentials ) && is_array( $delete_replacement_credentials )
	? $delete_replacement_credentials
	: array();
$file_mods_notice_id            = 'ran-booster-provider-file-mods-notice';
$provider_trust_notice          = is_string( $provider['trust_notice'] ?? null ) ? $provider['trust_notice'] : '';
$provider_trust_notice_state    = is_string( $provider['trust_notice_state'] ?? null ) ? trim( $provider['trust_notice_state'] ) : '';
$provider_trust_banner_hidden   = true === ( $provider['trust_banner_dismissed'] ?? false );
$webhook_can_add                = $has_webhook_settings && array() !== $provider['webhook_scopes'];
$add_webhook_url                = add_query_arg( 'add_webhook_secret', '1', $secrets_url ) . '#ran-booster-webhook-editor';
$webhook_capacity_note          = sprintf( /* translators: %d: the Git provider's webhook-secret limit. */ __( 'Limit of %d webhook secrets reached.', 'ran-booster' ), $webhook_secret_limit ) . ' '
	. ( $webhook_owner_scope ? __( 'One shared owner secret can verify several repositories.', 'ran-booster' ) : __( 'Remove a secret before adding another.', 'ran-booster' ) );
$render_credential_package_item = static function ( array $package_usage ): void {
	$identifier   = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
	$display_name = is_string( $package_usage['display_name'] ?? null ) && '' !== trim( $package_usage['display_name'] )
		? trim( $package_usage['display_name'] )
		: $identifier;
	$edit_url     = is_string( $package_usage['edit_url'] ?? null ) ? $package_usage['edit_url'] : null;
	if ( null !== $edit_url ) {
		?>
		<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $display_name ); ?></a>
		<?php
		return;
	}
	?>
	<span><?php echo esc_html( $display_name ); ?><?php echo empty( $package_usage['installed'] ) ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
	<?php
};
$render_repository_locator = static function ( string $locator ): void {
	$parts = explode( '/', $locator );
	$last  = count( $parts ) - 1;
	foreach ( $parts as $index => $part ) {
		$has_more = $index < $last;
		echo '<span class="ran-booster-usage-list__locator-part">' . esc_html( $part . ( $has_more ? '/' : '' ) ) . '</span>';
		if ( $has_more ) {
			echo '<wbr>';
		}
	}
};
/*
 * Branch repositories a webhook secret may sign for: a link to the
 * repository's Push-to-Deploy card, or plain text when no live repository
 * page can open it.
 *
 * @param list<array{repository: string, url: ?string}> $repositories
 */
$render_push_repositories    = static function ( array $repositories, ?string $list_class = null ) use ( $render_repository_locator ): void {
	?>
	<ul<?php echo null !== $list_class ? ' class="' . esc_attr( $list_class ) . '"' : ''; ?>>
		<?php foreach ( $repositories as $push_repository ) { ?>
			<li>
				<?php if ( null !== $push_repository['url'] ) { ?>
					<a<?php echo null !== $list_class ? ' class="ran-booster-usage-list__locator"' : ''; ?> href="<?php echo esc_url( $push_repository['url'] ); ?>"><?php $render_repository_locator( $push_repository['repository'] ); ?></a>
				<?php } elseif ( null !== $list_class ) { ?>
					<span class="ran-booster-usage-list__locator"><?php $render_repository_locator( $push_repository['repository'] ); ?></span>
				<?php } else { ?>
					<?php echo esc_html( $push_repository['repository'] ); ?>
				<?php } ?>
			</li>
		<?php } ?>
	</ul>
	<?php
};
$provider_extension          = isset( $provider_extensions )
	&& is_array( $provider_extensions )
	&& is_string( $provider['code'] ?? null )
	&& ( $provider_extensions[ $provider['code'] ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
	? $provider_extensions[ $provider['code'] ]
	: null;
$is_repository_detail        = 'overview' === $provider_view && 'repositories' === $provider_task && '' !== $requested_repository_id;
$provider_is_card            = in_array( $provider_view, \RAN\Admin\AdminRoutes::PROVIDER_MANAGEMENT_VIEWS, true );
$shows_file_mods_notice      = $credential_authority_held && $credentials_read_only && ! $is_repository_detail && (
	( 'overview' === $provider_view && ( $has_credential_settings || $has_webhook_settings ) )
	|| ( 'credentials' === $provider_view && $has_credential_settings )
	|| ( 'signing-secrets' === $provider_view && $has_webhook_settings )
);
$provider_modal_endpoint_url = '';
$provider_can_open_modals    = ( $credential_authority_held && ! $credentials_read_only && ( $has_credential_settings || $has_webhook_settings ) )
	|| ( $is_repository_detail && current_user_can( 'manage_options' ) && ! empty( $provider['capabilities']['webhooks'] ) );
if ( $provider_can_open_modals && is_string( $provider['code'] ?? null ) && '' !== $provider['code'] ) {
	$raw_modal_uri             = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? wp_unslash( $_SERVER['REQUEST_URI'] )
		: '';
	$modal_uri_fragment        = strpos( $raw_modal_uri, '#' );
	$provider_modal_return_uri = trim( esc_url_raw( false === $modal_uri_fragment ? $raw_modal_uri : substr( $raw_modal_uri, 0, $modal_uri_fragment ) ) );
	if ( ! str_starts_with( $provider_modal_return_uri, '/' ) || str_starts_with( $provider_modal_return_uri, '//' ) || str_starts_with( $provider_modal_return_uri, '/\\' ) ) {
		$provider_modal_return_uri = '';
	}
	$provider_modal_args = array(
		'action'   => \RAN\Admin\ProviderProfileAdminController::MODAL_AJAX_ACTION,
		'provider' => (string) $provider['code'],
		'_wpnonce' => wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::modal_nonce_action( (string) $provider['code'] ) ),
	);
	if ( '' !== $provider_modal_return_uri ) {
		$provider_modal_args['return_url'] = $provider_modal_return_uri;
	}
	if ( $is_repository_detail ) {
		$provider_modal_args['context'] = 'repository';
	}
	$provider_modal_endpoint_url = add_query_arg(
		array_map( 'rawurlencode', $provider_modal_args ),
		\RAN\Admin\AdminRoutes::admin_url( 'admin-ajax.php' )
	);
}
$provider_modal_url        = static function ( string $modal, string $id = '', array $extra = array() ) use ( $provider_modal_endpoint_url ): string {
	if ( '' === $provider_modal_endpoint_url ) {
		return '';
	}
	$args = array( 'modal' => rawurlencode( $modal ) );
	if ( '' !== $id ) {
		$args['id'] = rawurlencode( $id );
	}
	foreach ( $extra as $extra_key => $extra_value ) {
		if ( is_string( $extra_key ) && '' !== $extra_key && is_string( $extra_value ) && '' !== $extra_value ) {
			$args[ $extra_key ] = rawurlencode( $extra_value );
		}
	}

	return add_query_arg( $args, $provider_modal_endpoint_url );
};
$provider_modal_attrs      = static function ( string $modal, string $id = '', array $extra = array() ) use ( $provider_modal_url ): string {
	$url = $provider_modal_url( $modal, $id, $extra );

	return '' === $url
		? ''
		: ' hx-get="' . esc_url( $url ) . '" hx-target="#ran-booster-provider-modal-host" hx-select="unset" hx-swap="innerHTML" hx-sync="#ran-booster-provider-modal-host:replace" hx-push-url="false"';
};
$render_add_profile_action = static function ( string $modal, bool $is_primary, bool $at_capacity = false ) use ( $add_credential_url, $add_webhook_url, $credentials_read_only, $file_mods_notice_id, $provider_modal_attrs ): void {
	$is_webhook = 'webhook' === $modal;
	$label      = $is_webhook ? __( 'Add webhook secret', 'ran-booster' ) : __( 'Add credential', 'ran-booster' );
	if ( $credentials_read_only || $at_capacity ) {
		$describedby = trim( ( $credentials_read_only ? $file_mods_notice_id : '' ) . ( $at_capacity ? ' ran-booster-webhook-capacity-note' : '' ) );
		$class       = $is_primary ? \RAN\Admin\Component\ButtonClasses::primary() : \RAN\Admin\Component\ButtonClasses::secondary();
		?>
		<button type="button" class="<?php echo esc_attr( $class ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $describedby ); ?>"><?php echo esc_html( $label ); ?></button>
		<?php
		return;
	}
	$class = $is_primary
		? \RAN\Admin\Component\ButtonClasses::primary( false, true )
		: \RAN\Admin\Component\ButtonClasses::secondary( false, true );
	?>
	<a href="<?php echo esc_url( $is_webhook ? $add_webhook_url : $add_credential_url ); ?>" class="<?php echo esc_attr( $class . ' ran-booster-open-credential-modal' ); ?>" data-modal="<?php echo esc_attr( $modal ); ?>"<?php echo $provider_modal_attrs( $modal ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $provider_modal_attrs escapes its URL and emits constant attribute tokens. ?>><?php echo esc_html( $label ); ?></a>
	<?php
};
$active_confirm_action = null;
if ( $credential_authority_held && $is_repository_detail && is_object( $webhook_management ) && method_exists( $webhook_management, 'confirm_remove_action' ) ) {
	$confirm_repository_label = is_array( $selected_repository_row ) && is_string( $selected_repository_row['repository'] ?? null )
		? $selected_repository_row['repository']
		: '';
	$active_confirm_action    = $webhook_management->confirm_remove_action( $provider['code'], $requested_repository_id, $confirm_repository_label, $provider_return_url );
} elseif ( $credential_authority_held && isset( $provider_confirm_action ) && is_array( $provider_confirm_action ) ) {
	$active_confirm_action = $provider_confirm_action;
}
$provider_focus_attributes   = array(
	'data-ran-booster-provider-profile-focus' => true,
	'tabindex'                                => '-1',
);
$provider_heading_attributes = is_array( $active_confirm_action ) ? array() : $provider_focus_attributes;
?>

<div id="ran-booster-provider-profile-region" data-ran-booster-admin-mutation-region="provider-profiles"<?php echo '' !== $provider_modal_endpoint_url ? ' data-ran-booster-provider-modal-url="' . esc_url( $provider_modal_endpoint_url ) . '"' : ''; ?>>
<section class="ran-booster-page-shell ran-booster-provider<?php echo $is_repository_detail ? ' ran-booster-repository-page' : ( 'overview' === $provider_view ? ' ran-booster-provider--overview' : '' ); ?>" aria-labelledby="ran-booster-provider-heading">
	<?php
	if ( 'overview' !== $provider_view ) {
		$is_credentials_view              = 'credentials' === $provider_view;
		$provider_management_actions_html = '';
		if ( $is_credentials_view && $has_credential_settings && $credential_authority_held ) {
			ob_start();
			$render_add_profile_action( 'access', true );
			$provider_management_actions_html = (string) ob_get_clean();
		} elseif ( 'signing-secrets' === $provider_view && $webhook_can_add && $credential_authority_held ) {
			ob_start();
			$render_add_profile_action( 'webhook', true, $webhook_at_capacity );
			$provider_management_actions_html = (string) ob_get_clean();
		}
		$provider_management_description_html = esc_html( $is_credentials_view ? $credential_management_description : $secret_management_description );
		if ( 'signing-secrets' === $provider_view && $webhook_can_add && $webhook_at_capacity && $credential_authority_held ) {
			$provider_management_description_html .= ' <span id="ran-booster-webhook-capacity-note">' . esc_html( $webhook_capacity_note ) . '</span>';
		}
		\RAN\Admin\Component\PageHeader::print(
			$is_credentials_view ? 'key' : 'broadcast',
			$is_credentials_view ? __( 'Credentials', 'ran-booster' ) : __( 'Webhook secrets', 'ran-booster' ),
			'ran-booster-provider-heading',
			description_html: $provider_management_description_html,
			actions_html: $provider_management_actions_html,
			heading_attributes: $provider_heading_attributes
		);
	} elseif ( $is_repository_detail && is_array( $selected_repository_row ) ) {
		echo \RAN\Admin\Component\RepositoryDetailRenderer::header_markup( $selected_repository_row, (string) $provider['label'], $provider_extension, $provider_heading_attributes, $webhook_assistance_site_ready ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RepositoryDetailRenderer::header_markup() delegates to PageHeader::markup() and escapes every value.
	} elseif ( $is_repository_detail ) {
		\RAN\Admin\Component\PageHeader::print( 'repo', __( 'Repository unavailable', 'ran-booster' ), 'ran-booster-provider-heading', __( 'Managed repository details and Push-to-Deploy status.', 'ran-booster' ), heading_attributes: $provider_heading_attributes );
	} else {
		\RAN\Admin\Component\PageHeader::print( $provider_extension, (string) $provider['label'], 'ran-booster-provider-heading', __( 'Repository access, integrations and connected packages.', 'ran-booster' ), heading_attributes: $provider_heading_attributes, use_brand_color: true );
	}
	?>

	<?php
	if ( $credential_authority_held && isset( $webhook_rotation_notice ) ) {
		ob_start();
		foreach ( $webhook_rotation_notice['sections'] as $rotation_section ) {
			echo '<p>' . esc_html( $rotation_section['message'] ) . '</p>';
			if ( array() !== $rotation_section['repositories'] ) {
				$render_push_repositories( $rotation_section['repositories'] );
			}
		}
		\RAN\Admin\Component\AdminNotice::print(
			'warning',
			(string) ob_get_clean(),
			array(
				'classes'    => array( 'ran-booster-provider__notice' ),
				'attributes' => array( 'data-ran-booster-webhook-rotation-notice' => true ),
			)
		);
	}
	?>

	<?php if ( isset( $github_supplier ) && is_array( $github_supplier ) && ! $is_repository_detail ) { ?>
		<section class="ran-booster-provider__management" aria-label="<?php esc_attr_e( 'GitHub provider source', 'ran-booster' ); ?>">
		<?php if ( $github_supplier['available'] ) { ?>
			<p class="ran-booster-provider__supplier"><?php echo esc_html( $github_supplier['message'] ); ?></p>
			<?php
		} elseif ( is_string( $github_supplier['message_html'] ?? null ) && '' !== $github_supplier['message_html'] ) {
			\RAN\Admin\Component\AdminNotice::print( 'warning', '<p>' . wp_kses_post( $github_supplier['message_html'] ) . '</p>', array( 'classes' => array( 'ran-booster-provider__notice' ) ) );
		} else {
			\RAN\Admin\Component\AdminNotice::print_text( 'warning', $github_supplier['message'], array( 'classes' => array( 'ran-booster-provider__notice' ) ) );
		}
		?>
		</section>
	<?php } ?>

	<?php
	if ( '' !== $provider_trust_notice && ! $provider_trust_banner_hidden && ! $is_repository_detail ) {
		$provider_trust_dismissible = '' !== $provider_trust_notice_state;
		$provider_trust_attributes  = array( 'data-ran-booster-provider-trust-notice' => true );
		if ( $provider_trust_dismissible ) {
			$provider_trust_attributes['data-ran-booster-notice-preference'] = 'provider-trust';
			$provider_trust_attributes['data-ran-booster-notice-state']      = $provider_trust_notice_state;
		}
		\RAN\Admin\Component\AdminNotice::print_text(
			'info',
			$provider_trust_notice,
			array(
				'classes'        => array( 'ran-booster-provider__trust-notice' ),
				'dismissible'    => $provider_trust_dismissible,
				'dismiss_button' => $provider_trust_dismissible,
				'attributes'     => $provider_trust_attributes,
			)
		);
	}
	$provider_invalid_constant_notice = is_string( $provider['invalid_constant_notice'] ?? null ) ? trim( $provider['invalid_constant_notice'] ) : '';
	if ( '' !== $provider_invalid_constant_notice && ! $is_repository_detail ) {
		\RAN\Admin\Component\AdminNotice::print_text(
			'warning',
			$provider_invalid_constant_notice,
			array(
				'title'      => __( 'Credential in wp-config.php cannot be used', 'ran-booster' ),
				'classes'    => array( 'ran-booster-provider__notice' ),
				'attributes' => array( 'data-ran-booster-invalid-constant-notice' => true ),
			)
		);
	}
	if ( $storage_unavailable && ! $is_repository_detail ) {
		\RAN\Admin\Component\AdminNotice::print_text(
			'error',
			__( 'Saved credentials are unavailable.', 'ran-booster' ),
			array(
				'actions'    => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( ( function_exists( 'is_network_admin' ) && is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-settings#ran-booster-storage' ) . '">' . esc_html__( 'Review Secure credential storage in Settings', 'ran-booster' ) . '</a>',
				'classes'    => array( 'ran-booster-provider__notice' ),
				'attributes' => array( 'data-ran-booster-provider-storage-notice' => true ),
			)
		);
	}
	if ( $shows_file_mods_notice ) {
		$file_mods_notice_message = __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' );
		if ( '' !== $credentials_read_only_cause ) {
			$file_mods_notice_message .= ' ' . $credentials_read_only_cause;
		}
		\RAN\Admin\Component\AdminNotice::print_text(
			'info',
			$file_mods_notice_message,
			array(
				'id'         => $file_mods_notice_id,
				'classes'    => array( 'ran-booster-provider__notice' ),
				'attributes' => array( 'data-ran-booster-file-mods-notice' => true ),
			)
		);
	}
	$provider_http_notice                = $credential_authority_held && ! $credentials_read_only && ( $has_credential_settings || $has_webhook_settings )
		? \RAN\Admin\ProviderSettingsPresenter::insecure_transport_notice( 'provider' )
		: null;
	$shows_webhook_http_endpoint         = 'signing-secrets' === $provider_view && $has_webhook_settings && is_string( $webhook_endpoint ?? null ) && 0 === stripos( trim( $webhook_endpoint ), 'http://' );
	$webhook_endpoint_http_reminder_html = $shows_webhook_http_endpoint
		? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
			/* translators: 1: opening link tag to WordPress site address settings; 2: closing link tag. */
			__( 'This site’s webhook endpoint URL uses plain HTTP. Use an %1$sHTTPS site URL%2$s so Git providers can deliver webhooks securely; manual updates and inbound verification are not blocked.', 'ran-booster' ),
			\RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::site_address_settings_url(),
			true,
			false
		)
		: '';
	if ( null !== $provider_http_notice || $shows_webhook_http_endpoint ) {
		$http_notice_parts      = array();
		$http_notice_attributes = array();
		if ( null !== $provider_http_notice ) {
			$http_notice_parts[] = esc_html( $provider_http_notice['message'] );
			$http_notice_attributes['data-ran-booster-http-transport-notice'] = $provider_http_notice['mode'];
		}
		if ( $shows_webhook_http_endpoint ) {
			$http_notice_parts[] = wp_kses( $webhook_endpoint_http_reminder_html, array( 'a' => array( 'href' => true ) ) );
			$http_notice_attributes['data-ran-booster-webhook-http-endpoint-notice'] = true;
		}
		\RAN\Admin\Component\AdminNotice::print(
			'warning',
			'<p>' . implode( ' ', $http_notice_parts ) . '</p>',
			array(
				'classes'    => array( 'ran-booster-provider__notice' ),
				'attributes' => $http_notice_attributes,
			)
		);
	}
	?>
	<?php if ( $provider_is_card ) { ?>
		<div class="ran-booster-card" data-ran-booster-card="provider"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
	<?php } ?>
	<?php
	if ( is_array( $active_confirm_action ) ) {
		if ( ! $provider_is_card ) {
			echo '<div class="ran-booster-card"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">';
		}
		$confirm_action = $active_confirm_action + array(
			'heading_attributes' => $provider_focus_attributes,
			'form_class'         => 'ran-booster-credential-modal__form',
		);
		require __DIR__ . '/confirm-action.php';
		if ( ! $provider_is_card ) {
			echo '</div></div></div>';
		}
	} elseif ( $is_repository_detail ) {
		require __DIR__ . '/provider/repository-detail.php';
	} elseif ( 'overview' === $provider_view ) {
		require __DIR__ . '/provider/overview.php';
	} elseif ( 'credentials' === $provider_view ) {
		require __DIR__ . '/provider/credentials.php';
	} elseif ( 'signing-secrets' === $provider_view ) {
		require __DIR__ . '/provider/signing-secrets.php';
	}
	?>
	<?php if ( $provider_is_card ) { ?>
		</div></div></div>
	<?php } ?>
</section>

<?php
if ( '' !== $provider_modal_endpoint_url ) {
	?>
	<div id="ran-booster-provider-modal-host" data-ran-booster-provider-modal-host hx-history="false" hidden></div>
	<?php
}
$provider_modal_inline_only = true;
if ( ! $is_repository_detail ) {
	require __DIR__ . '/provider/modals.php';
} elseif ( ! empty( $repository_editable_webhook ) ) {
	$webhook_modal_only      = true;
	$pending_webhook_failure = $editor_pending_webhook_failed ?? null;
	require __DIR__ . '/provider/modals.php';
}
?>
</div>
