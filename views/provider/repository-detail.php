<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Single-repository detail view and manual/automated Push-to-Deploy setup assembly
 * included by views/provider.php.
 *
 * @var string $activity_url
 * @var bool $credentials_read_only
 * @var string|null $credentials_read_only_cause
 * @var bool $credential_authority_held
 * @var bool $has_webhook_settings
 * @var array<string, mixed> $provider
 * @var string $provider_return_url
 * @var string $requested_repository_id
 * @var array<string, mixed>|null $selected_repository_row
 * @var bool $storage_unavailable
 * @var bool|null $storage_setup_on_save
 * @var bool $webhook_assistance_site_ready
 * @var bool $webhook_at_capacity
 * @var string $webhook_capacity_note
 * @var string $webhook_endpoint
 * @var list<array<string, mixed>>|null $webhook_profiles
 * @var array<string, mixed>|null $webhook_assistance_readiness
 * @var array<string, mixed>|null $webhook_setup
 * @var list<string> $webhook_site_reasons
 * @var \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls|null $webhook_management
 * @var \RAN\Admin\Component\RepositoryDetailRenderer $repository_detail_renderer
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! is_array( $selected_repository_row ) ) {
	?>
	<header class="ran-booster-page-shell__header ran-booster-provider__header ran-booster-identity-header">
		<?php \RAN\Admin\Component\AdminIcon::print_identity_mark( 'repo' ); ?>
		<div class="ran-booster-identity-header__title-row">
			<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1"><?php esc_html_e( 'Repository unavailable', 'ran-booster' ); ?></h2>
		</div>
		<p class="ran-booster-page-heading__description ran-booster-identity-header__meta"><?php esc_html_e( 'Managed repository details and Push-to-Deploy status.', 'ran-booster' ); ?></p>
	</header>
	<?php
	$missing_repository_list_url = null;
	if ( current_user_can( 'manage_options' ) ) {
		if ( is_string( $repository_list_url ?? null ) && '' !== trim( $repository_list_url ) ) {
			$missing_repository_list_url = $repository_list_url;
		} elseif ( is_string( $provider['code'] ?? null ) && '' !== trim( $provider['code'] ) ) {
			$missing_repository_list_url = \RAN\Admin\WebhookManagement\WebhookManagementAdminUrl::for_path( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider['code'] ) . '&panel=repositories' );
		}
	}
	\RAN\Admin\Component\AdminNotice::print(
		'error',
		'<p>' . wp_kses(
			\RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
				/* translators: 1: opening link tag to the provider repository list; 2: closing link tag. */
				__( 'That managed repository is no longer available. Return to the %1$srepository list%2$s and choose a current repository.', 'ran-booster' ),
				$missing_repository_list_url,
				true,
				false
			),
			array( 'a' => array( 'href' => true ) )
		) . '</p>'
	);
	return;
}

$has_branch_consumer   = ! empty( $selected_repository_row['has_branch_consumer'] );
$selected_repo_locator = is_string( $selected_repository_row['repository'] ?? null ) ? $selected_repository_row['repository'] : '';
$selected_repo_id      = is_string( $selected_repository_row['repository_id'] ?? null ) ? $selected_repository_row['repository_id'] : '';
$webhook_scope_labels  = array();
foreach ( is_array( $provider['webhook_scopes'] ?? null ) ? $provider['webhook_scopes'] : array() as $scope_meta ) {
	if ( is_array( $scope_meta ) && is_string( $scope_meta['code'] ?? null ) ) {
		$webhook_scope_labels[ $scope_meta['code'] ] = is_string( $scope_meta['label'] ?? null ) ? $scope_meta['label'] : $scope_meta['code'];
	}
}
$webhook_scope_codes         = array_map( 'strval', array_keys( $webhook_scope_labels ) );
$has_repository_scope        = isset( $webhook_scope_labels['repository'] );
$repository_webhook_profiles = $credential_authority_held && isset( $webhook_profiles ) && is_array( $webhook_profiles ) ? $webhook_profiles : array();
$matched_webhook_profiles    = \RAN\Admin\WebhookManagement\WebhookReadiness::applicable_webhook_profiles(
	$selected_repo_id,
	$selected_repo_locator,
	$repository_webhook_profiles,
	$webhook_scope_labels
);
$manual_profiles             = $matched_webhook_profiles['profiles'];
$editable_repository_profile = $matched_webhook_profiles['replaceable_repository_profile'];
$preferred_secret_ids        = array();
if ( $credential_authority_held && isset( $webhook_assistance_readiness ) && is_array( $webhook_assistance_readiness ) && is_array( $webhook_assistance_readiness['repositories'] ?? null ) ) {
	$selected_repo_key = \RAN\Admin\WebhookManagement\WebhookReadiness::repository_key( $selected_repo_locator );
	foreach ( $webhook_assistance_readiness['repositories'] as $readiness_repo ) {
		if ( ! is_array( $readiness_repo ) ) {
			continue;
		}
		$candidate_repo_id = is_string( $readiness_repo['repository_id'] ?? null ) ? $readiness_repo['repository_id'] : '';
		$matches_readiness = ( '' !== $selected_repo_id && '' !== $candidate_repo_id && hash_equals( $selected_repo_id, $candidate_repo_id ) )
			|| ( '' !== $selected_repo_key && \RAN\Admin\WebhookManagement\WebhookReadiness::repository_key( (string) ( $readiness_repo['repository'] ?? '' ) ) === $selected_repo_key );
		if ( ! $matches_readiness ) {
			continue;
		}
		foreach ( array( 'last_verified_secret_id', 'created_secret_id' ) as $secret_key ) {
			if ( is_string( $readiness_repo[ $secret_key ] ?? null ) && '' !== $readiness_repo[ $secret_key ] ) {
				$preferred_secret_ids[] = $readiness_repo[ $secret_key ];
			}
		}
		break;
	}
}
$active_repository_secret    = $credential_authority_held
	? \RAN\Admin\WebhookManagement\WebhookReadiness::active_repository_webhook_secret(
		$selected_repo_id,
		$selected_repo_locator,
		$repository_webhook_profiles,
		$webhook_scope_labels,
		$preferred_secret_ids,
		array() !== $webhook_scope_codes ? $webhook_scope_codes : null
	)
	: null;
$repository_editable_webhook = false;
if ( $has_webhook_settings && ! $credentials_read_only && $credential_authority_held && array() !== $manual_profiles ) {
	$applicable_webhook_ids = array_column( $manual_profiles, 'id' );
	foreach ( $repository_webhook_profiles as $candidate_webhook ) {
		if ( ! is_array( $candidate_webhook ) ) {
			continue;
		}
		$candidate_id     = is_string( $candidate_webhook['id'] ?? null ) ? $candidate_webhook['id'] : '';
		$candidate_origin = is_string( $candidate_webhook['origin'] ?? null ) ? $candidate_webhook['origin'] : 'manual';
		$candidate_source = is_string( $candidate_webhook['source'] ?? null ) ? $candidate_webhook['source'] : 'file';
		$candidate_edit   = array_key_exists( 'editable', $candidate_webhook )
			? ( ! empty( $candidate_webhook['editable'] ) && empty( $candidate_webhook['retired'] ) )
			: ( empty( $candidate_webhook['immutable'] ) && 'file' === $candidate_source );
		if ( '' !== $candidate_id && in_array( $candidate_id, $applicable_webhook_ids, true ) && $candidate_edit && 'manual' === $candidate_origin ) {
			$repository_editable_webhook = true;
			break;
		}
	}
}
$repository_edit_base_url      = add_query_arg(
	array(
		'edit_webhook_secret' => false,
		'add_webhook_secret'  => false,
	),
	$provider_return_url
);
$active_repository_secret_view = is_array( $active_repository_secret ) && $has_branch_consumer
	? array_merge(
		$active_repository_secret,
		array(
			'provider_code'      => (string) $provider['code'],
			'nonce'              => wp_create_nonce(
				\RAN\Admin\ProviderProfileAdminController::nonce_action(
					'save-webhook-profile',
					(string) $provider['code'],
					(string) $active_repository_secret['id']
				)
			),
			'can_edit'           => $active_repository_secret['can_edit'] && $has_webhook_settings && $credential_authority_held,
			'file_mods_disabled' => $credentials_read_only,
			'edit_url'           => add_query_arg( 'edit_webhook_secret', rawurlencode( $active_repository_secret['id'] ), $repository_edit_base_url ) . '#ran-booster-webhook-editor',
		)
	)
	: null;
$selected_repo_credential_id   = null;
if ( isset( $webhook_assistance_readiness ) && is_array( $webhook_assistance_readiness ) && is_array( $webhook_assistance_readiness['repositories'] ?? null ) ) {
	$selected_repo_key_for_cred = \RAN\Admin\WebhookManagement\WebhookReadiness::repository_key( $selected_repo_locator );
	foreach ( $webhook_assistance_readiness['repositories'] as $readiness_repo ) {
		if ( ! is_array( $readiness_repo ) ) {
			continue;
		}
		$candidate_repo_id = is_string( $readiness_repo['repository_id'] ?? null ) ? $readiness_repo['repository_id'] : '';
		$matches_readiness = ( '' !== $selected_repo_id && '' !== $candidate_repo_id && hash_equals( $selected_repo_id, $candidate_repo_id ) )
			|| ( '' !== $selected_repo_key_for_cred && \RAN\Admin\WebhookManagement\WebhookReadiness::repository_key( (string) ( $readiness_repo['repository'] ?? '' ) ) === $selected_repo_key_for_cred );
		if ( ! $matches_readiness ) {
			continue;
		}
		if ( is_string( $readiness_repo['preselected_credential_id'] ?? null ) && '' !== $readiness_repo['preselected_credential_id'] ) {
			$selected_repo_credential_id = $readiness_repo['preselected_credential_id'];
		}
		break;
	}
}
$manual_webhooks_url = null;
if ( null !== $webhook_management && method_exists( $webhook_management, 'repository_webhooks_url' ) ) {
	$manual_webhooks_url = $webhook_management->repository_webhooks_url( $provider['code'], $selected_repo_locator, $selected_repo_id, $selected_repo_credential_id );
}
if ( null === $manual_webhooks_url ) {
	$provider_webhook_action = is_array( $selected_repository_row['actions']['core:provider-webhooks'] ?? null )
		? $selected_repository_row['actions']['core:provider-webhooks']
		: null;
	if ( is_array( $provider_webhook_action ) && true === ( $provider_webhook_action['external'] ?? false ) && is_string( $provider_webhook_action['url'] ?? null ) && '' !== $provider_webhook_action['url'] && ! str_ends_with( $provider_webhook_action['url'], '#ran-booster-repository-webhook-heading' ) ) {
		$manual_webhooks_url = $provider_webhook_action['url'];
	}
}
$manual_has_repo_profile          = array() !== array_filter( $manual_profiles, static fn ( array $item ): bool => ! empty( $item['is_repository'] ) );
$manual_save_disabled_reason      = '';
$manual_save_disabled_reason_html = '';
if ( ! $credential_authority_held ) {
	$manual_save_disabled_reason = __( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' );
} elseif ( $credentials_read_only ) {
	$manual_save_disabled_reason = __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' );
	$raw_file_mods_cause         = $credentials_read_only_cause ?? ( $file_mods_disabled_cause ?? null );
	$repository_file_mods_cause  = is_string( $raw_file_mods_cause ) ? trim( $raw_file_mods_cause ) : '';
	if ( '' !== $repository_file_mods_cause ) {
		$manual_save_disabled_reason .= ' ' . $repository_file_mods_cause;
	}
} elseif ( $storage_unavailable ) {
	/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. */
	$storage_unavailable_sentence     = __( '%1$sSaved credentials%2$s are unavailable.', 'ran-booster' );
	$storage_settings_url             = current_user_can( 'manage_options' )
		? \RAN\Admin\WebhookManagement\WebhookManagementAdminUrl::for_path( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-storage'
		: null;
	$manual_save_disabled_reason      = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( $storage_unavailable_sentence, null, false );
	$manual_save_disabled_reason_html = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( $storage_unavailable_sentence, $storage_settings_url, true, false );
} elseif ( null === $editable_repository_profile && ! $manual_has_repo_profile && $webhook_at_capacity ) {
	$manual_save_disabled_reason = $webhook_capacity_note;
}
$can_save_manual_secret        = $credential_authority_held && $has_webhook_settings && $has_repository_scope && '' === $manual_save_disabled_reason && ( null !== $editable_repository_profile || ! $manual_has_repo_profile );
$manual_setup_html             = '';
$editor_pending_webhook_failed = null;
$manual_setup_has_failure      = false;
if ( ! empty( $provider['capabilities']['webhooks'] ) ) {
	$manual_secret_error     = '';
	$manual_form_error       = '';
	$pending_webhook_failure = \RAN\Admin\ProviderProfileAdminController::take_webhook_failure( (string) $provider['code'] );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form routing between Manual setup and the shared secret editor.
	$requested_edit_webhook = isset( $_GET['edit_webhook_secret'] ) && is_string( $_GET['edit_webhook_secret'] ) ? trim( wp_unslash( $_GET['edit_webhook_secret'] ) ) : '';
	$manual_consumed_error  = false;
	if ( is_array( $pending_webhook_failure ) ) {
		$failure_source = is_string( $pending_webhook_failure['form_source'] ?? null ) ? $pending_webhook_failure['form_source'] : '';
		$failure_fields = array_keys( $pending_webhook_failure['field_errors'] );
		if ( 'manual_setup' === $failure_source ) {
			$manual_other_errors = array();
			foreach ( $pending_webhook_failure['field_errors'] as $field_key => $field_message ) {
				$trimmed_message = trim( $field_message );
				if ( '' === $trimmed_message ) {
					continue;
				}
				if ( 'secret' === $field_key ) {
					$manual_secret_error = $trimmed_message;
				} else {
					$manual_other_errors[] = $trimmed_message;
				}
			}
			if ( array() !== $manual_other_errors ) {
				$manual_form_error = implode( ' ', $manual_other_errors );
			} elseif ( '' === $manual_secret_error && '' !== trim( $pending_webhook_failure['error'] ) ) {
				$manual_form_error = trim( $pending_webhook_failure['error'] );
			}
			$manual_consumed_error = true;
		} elseif ( 'webhook_editor' !== $failure_source
			&& array( 'secret' ) === $failure_fields
			&& '' !== trim( $pending_webhook_failure['field_errors']['secret'] )
			&& '' === $requested_edit_webhook ) {
			$pending_target = strtolower( trim( $pending_webhook_failure['target'], " \t\n\r\0\x0B/" ) );
			$current_target = strtolower( trim( $selected_repo_locator, " \t\n\r\0\x0B/" ) );
			$matches_repo   = ( is_array( $editable_repository_profile ) && '' !== $pending_webhook_failure['id'] && $pending_webhook_failure['id'] === $editable_repository_profile['id'] )
				|| ( 'repository' === $pending_webhook_failure['scope'] && '' !== $current_target && $pending_target === $current_target );
			if ( $matches_repo ) {
				$manual_secret_error   = trim( $pending_webhook_failure['field_errors']['secret'] );
				$manual_consumed_error = true;
			}
		}
		if ( $manual_consumed_error ) {
			$manual_setup_has_failure = true;
		} else {
			$editor_pending_webhook_failed = $pending_webhook_failure;
		}
	}
	$manual_interaction_values = wp_json_encode(
		array(
			'ran_booster_interaction[operation]' => 'core:save-webhook-profile',
			'ran_booster_interaction[target]'    => \RAN\Admin\ProviderProfileAdminController::TARGET_KEY,
		)
	);
	$manual_setup              = array(
		'provider_code'               => $provider['code'],
		'provider_label'              => $provider['label'],
		'repository'                  => $selected_repo_locator,
		'webhooks_url'                => $manual_webhooks_url,
		'payload_url'                 => $webhook_endpoint,
		'event'                       => is_array( $webhook_setup ) && is_string( $webhook_setup['event'] ?? null ) ? $webhook_setup['event'] : '',
		'profiles'                    => $manual_profiles,
		'selected_profile_id'         => isset( $manual_profiles[0] ) ? $manual_profiles[0]['id'] : '',
		'repository_profile'          => $editable_repository_profile,
		'can_save_secret'             => $can_save_manual_secret,
		'save_disabled_reason'        => $manual_save_disabled_reason,
		'save_disabled_reason_html'   => $manual_save_disabled_reason_html,
		'storage_setup_on_save'       => isset( $storage_setup_on_save ) && true === $storage_setup_on_save,
		'interaction_values'          => is_string( $manual_interaction_values ) ? $manual_interaction_values : '{}',
		'field_prefix'                => 'ran-booster-manual-webhook',
		'secret_error'                => $manual_secret_error,
		'form_error'                  => $manual_form_error,
		'webhook_verification_scheme' => is_string( $provider['webhook_verification_scheme'] ?? null ) ? $provider['webhook_verification_scheme'] : '',
	);
	ob_start();
	require __DIR__ . '/manual-setup.php';
	$manual_setup_html = (string) ob_get_clean();
}
$summary_secret_label = $storage_unavailable
	? __( 'Unavailable', 'ran-booster' )
	: ( $credential_authority_held && is_array( $active_repository_secret )
		? $active_repository_secret['label'] . ' (' . $active_repository_secret['scope_label'] . ')'
		: '' );
$repository_detail_renderer->render(
	$selected_repository_row,
	$provider['label'],
	$activity_url,
	$webhook_assistance_site_ready,
	$webhook_assistance_site_ready ? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::receiver_ready_message() : implode( ' ', $webhook_site_reasons ),
	null !== $webhook_management && $webhook_management->has_management_capability( $provider['code'] )
		? static function () use ( $webhook_management, $provider, $requested_repository_id, $provider_return_url, $has_branch_consumer, $selected_repository_row, $manual_setup_html, $has_webhook_settings ): bool|string {
			return $webhook_management->render_repository_webhook_setup(
				$provider['code'],
				$requested_repository_id,
				$provider_return_url,
				$has_branch_consumer,
				(string) ( $selected_repository_row['repository'] ?? '' ),
				$selected_repository_row,
				$manual_setup_html,
				$has_webhook_settings
			) ?? true;
		}
		: null,
	array(
		'webhook_secret_label'  => $summary_secret_label,
		'active_webhook_secret' => $active_repository_secret_view,
		'manual_setup_html'     => $manual_setup_html,
		'webhooks_url'          => $manual_webhooks_url,
		'provider_extension'    => $provider_extension ?? null,
	)
);
