<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Provider page inputs assembled by Dashboard::get_index(), ProviderSettingsPresenter
 * and ProviderRepositoryRowsNormalizer.
 *
 * @var array{message:string,available:bool}|null $github_supplier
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
 * @var bool|null $file_mods_disabled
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
$credential_authority_held      = \RAN\Admin\CredentialAuthority::held();
$credential_replacement_options = isset( $delete_replacement_credentials ) && is_array( $delete_replacement_credentials )
	? $delete_replacement_credentials
	: array();
$file_mods_notice_id            = 'ran-booster-provider-file-mods-notice';
$provider_trust_notice          = is_string( $provider['trust_notice'] ?? null ) ? $provider['trust_notice'] : '';
$webhook_can_add                = $has_webhook_settings && array() !== $provider['webhook_scopes'];
$add_webhook_url                = add_query_arg( 'add_webhook_secret', '1', $secrets_url ) . '#ran-booster-webhook-editor';
$webhook_capacity_note          = sprintf( /* translators: %d: the Git provider's webhook-secret limit. */ __( 'Limit of %d webhook secrets reached.', 'ran-booster' ), $webhook_secret_limit ) . ' '
	. ( $webhook_owner_scope ? __( 'One shared owner secret can verify several repositories.', 'ran-booster' ) : __( 'Remove a secret before adding another.', 'ran-booster' ) );
$credential_validation_feedback = isset( $credential_validation_feedback ) && is_array( $credential_validation_feedback ) ? $credential_validation_feedback : null;
$credential_feedback_for        = static function ( array $profile ) use ( $provider, $credential_validation_feedback ): array {
	$matches = ( $credential_validation_feedback['provider'] ?? null ) === $provider['code'] && ( $credential_validation_feedback['id'] ?? null ) === (string) $profile['id'];

	return array(
		'message' => $matches ? ( $credential_validation_feedback['message'] ?? null ) : null,
		'error'   => $matches ? ( $credential_validation_feedback['error'] ?? null ) : null,
	);
};
$credential_result_visibility   = static function ( array $profile ) use ( $provider, $credential_feedback_for ): ?bool {
	$has_validation = ! empty( $profile['configured'] ) && ! empty( $provider['capabilities']['credentials'] );
	if ( ! $has_validation ) {
		return null;
	}
	$feedback = $credential_feedback_for( $profile );

	return null !== $feedback['message'] || null !== $feedback['error'];
};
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
/**
 * Append package type and identifier only when two or more confirmation items
 * share the same normalized rendered display name in the list.
 *
 * @param array<int|string, mixed> $packages
 * @return array<int|string, string>
 */
$confirm_package_labels    = static function ( array $packages ) use ( $package_type_labels ): array {
	$labels = array();
	$keys   = array();
	$counts = array();
	foreach ( $packages as $index => $package_usage ) {
		if ( ! is_array( $package_usage ) ) {
			continue;
		}
		$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
		$raw_label  = is_string( $package_usage['display_name'] ?? null ) ? $package_usage['display_name'] : '';
		$trimmed    = preg_replace( '/^\s+|\s+$/u', '', $raw_label );
		$label      = is_string( $trimmed ) ? $trimmed : trim( $raw_label );
		if ( '' === $label ) {
			$label = $identifier;
		}
		$rendered  = html_entity_decode( esc_html( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$collapsed = preg_replace( '/\s+/u', ' ', $rendered );
		$key       = is_string( $collapsed ) ? trim( $collapsed ) : trim( $rendered );
		if ( class_exists( \Normalizer::class ) ) {
			$nfc = \Normalizer::normalize( $key, \Normalizer::FORM_C );
			if ( is_string( $nfc ) ) {
				$key = $nfc;
			}
		}
		$key              = function_exists( 'mb_strtolower' ) ? mb_strtolower( $key, 'UTF-8' ) : strtolower( $key );
		$labels[ $index ] = $label;
		$keys[ $index ]   = $key;
		$counts[ $key ]   = ( $counts[ $key ] ?? 0 ) + 1;
	}
	foreach ( $packages as $index => $package_usage ) {
		if ( ! is_array( $package_usage ) || ! isset( $keys[ $index ], $labels[ $index ] ) ) {
			continue;
		}
		$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
		if ( 1 >= $counts[ $keys[ $index ] ] || '' === $identifier ) {
			continue;
		}
		$type             = is_string( $package_usage['type'] ?? null ) ? trim( $package_usage['type'] ) : '';
		$type_label       = $package_type_labels[ $type ] ?? ucfirst( $type );
		$labels[ $index ] = '' !== $type_label
			? sprintf(
				/* translators: 1: package display name, 2: package type label (e.g. Plugin or Theme), 3: package identifier. */
				__( '%1$s (%2$s: %3$s)', 'ran-booster' ),
				$labels[ $index ],
				$type_label,
				$identifier
			)
			: $labels[ $index ] . ' (' . $identifier . ')';
	}

	return $labels;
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
$credential_delete_base    = isset( $credential_return_url ) && is_string( $credential_return_url ) && '' !== $credential_return_url
	? $credential_return_url
	: $credentials_url;
$render_credential_cell    = static function ( array $profile, string $column ) use ( $provider, $credentials_url, $credential_delete_base, $credential_feedback_for, $credentials_read_only, $credential_authority_held, $credential_replacement_options, $file_mods_notice_id, $render_credential_package_item, $confirm_package_labels ): void {
	if ( 'name' === $column ) {
		$is_config_managed = 'constant' === ( $profile['source'] ?? null ) || empty( $profile['editable'] );
		?>
		<strong<?php echo $is_config_managed ? ' class="ran-booster-provider-management-table__config-id"' : ''; ?>><?php echo esc_html( $profile['label'] ); ?></strong>
		<?php if ( '' !== $profile['configuration_label'] ) { ?>
			<p class="description"><?php echo esc_html( $profile['configuration_label'] ); ?></p>
		<?php } ?>
		<?php
		return;
	}

	if ( 'kind' === $column ) {
		echo esc_html( $profile['kind_label'] );

		return;
	}

	if ( 'scope' === $column ) {
		echo esc_html( $profile['scope_label'] );

		return;
	}

	if ( 'usage' === $column ) {
		$usage          = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array();
		$usage_packages = ! empty( $usage['available'] ) && is_array( $usage['packages'] ?? null ) ? $usage['packages'] : array();
		$usage_total    = ! empty( $usage['available'] ) ? (int) ( $usage['total'] ?? 0 ) : 0;
		if ( array() === $usage_packages ) {
			echo esc_html( $profile['usage_label'] );

			return;
		}
		if ( 1 === $usage_total && 1 === count( $usage_packages ) && is_array( $usage_packages[0] ) ) {
			$render_credential_package_item( $usage_packages[0] );

			return;
		}
		$usage_omitted = max( 0, $usage_total - count( $usage_packages ) );
		?>
		<details class="ran-booster-usage-disclosure">
			<summary><?php echo esc_html( $profile['usage_label'] ); ?></summary>
			<ul class="ran-booster-usage-disclosure__list">
				<?php foreach ( $usage_packages as $package_usage ) { ?>
					<?php if ( is_array( $package_usage ) ) { ?>
						<li><?php $render_credential_package_item( $package_usage ); ?></li>
					<?php } ?>
				<?php } ?>
				<?php if ( 0 < $usage_omitted ) { ?>
					<?php /* translators: %d is the number of additional packages not listed. */ ?>
					<li class="ran-booster-usage-disclosure__omitted"><?php echo esc_html( sprintf( _n( '%d more package', '%d more packages', $usage_omitted, 'ran-booster' ), $usage_omitted ) ); ?></li>
				<?php } ?>
			</ul>
		</details>
		<?php
		return;
	}

	if ( 'health' === $column ) {
		$credential_health_id        = (string) $profile['id'];
		$credential_health_label     = (string) $profile['health_label'];
		$credential_health_label_oob = false;
		require __DIR__ . '/provider-credential-health-label.php';
		return;
	}

	if ( 'result' === $column ) {
		if ( ! empty( $profile['configured'] ) && ! empty( $provider['capabilities']['credentials'] ) ) {
			$credential_health_id          = (string) $profile['id'];
			$feedback                      = $credential_feedback_for( $profile );
			$credential_validation_message = $feedback['message'];
			$credential_validation_error   = $feedback['error'];
			require __DIR__ . '/provider-credential-health.php';
		}
		return;
	}

	$usage                = $profile['usage'];
	$usage_available      = ! empty( $usage['available'] );
	$usage_total          = $usage_available ? (int) ( $usage['total'] ?? 0 ) : 0;
	$holds_public_lookup  = ! empty( $profile['public_lookup_default'] );
	$has_other_credential = array() !== array_filter(
		$credential_replacement_options,
		static fn ( array $candidate ): bool => ( $candidate['id'] ?? '' ) !== ( $profile['id'] ?? '' )
	);
	$can_swap_consumers   = $credential_authority_held && ! $credentials_read_only && $usage_available
		&& $has_other_credential && ( $usage_total > 0 || $holds_public_lookup );
	$expiry_stage         = is_array( $profile['expiry_status'] ?? null ) && is_string( $profile['expiry_status']['stage'] ?? null )
		? $profile['expiry_status']['stage']
		: '';
	$can_replace_token    = $credential_authority_held && ! $credentials_read_only && ! empty( $profile['editable'] )
		&& in_array( $expiry_stage, array( 'expired', 'urgent', 'warning' ), true );
	$usage_template_id    = 'ran-booster-delete-credential-usage-' . (string) $profile['profile_index'];
	$render_usage_list    = static function () use ( $usage, $usage_template_id, $confirm_package_labels ): void {
		$package_labels = $confirm_package_labels( $usage['packages'] );
		?>
		<template id="<?php echo esc_attr( $usage_template_id ); ?>">
			<ul class="ran-booster-delete-credential-package-list">
				<?php foreach ( $usage['packages'] as $package_index => $package_usage ) { ?>
					<?php $package_label = $package_labels[ $package_index ] ?? $package_usage['identifier']; ?>
					<li class="ran-booster-delete-credential-package-list__item">
						<?php if ( null !== $package_usage['edit_url'] ) { ?>
							<a class="ran-booster-delete-credential-package-link" href="<?php echo esc_url( $package_usage['edit_url'] ); ?>"><?php echo esc_html( $package_label ); ?></a>
						<?php } else { ?>
							<span class="ran-booster-delete-credential-package-link ran-booster-delete-credential-package-link--unavailable"><?php echo esc_html( $package_label ); ?><?php echo empty( $package_usage['installed'] ) ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
						<?php } ?>
					</li>
				<?php } ?>
			</ul>
		</template>
		<?php
	};
	$swap_credential_url = add_query_arg(
		array(
			'ran_booster_confirm' => 'swap-credential',
			'confirm_id'          => $profile['id'],
		),
		$credential_delete_base
	);
	$render_swap_link    = static function () use ( $profile, $provider, $swap_credential_url, $usage_total, $usage_template_id, $holds_public_lookup ): void {
		$swap_nonce = wp_create_nonce(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'swap-access-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<a href="<?php echo esc_url( $swap_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-swap-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $swap_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="<?php echo esc_attr( (string) $usage_total ); ?>" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo $holds_public_lookup ? '1' : '0'; ?>"><?php esc_html_e( 'Swap consumers', 'ran-booster' ); ?></a>
		<?php
	};
	$render_access_link = static function ( string $url, string $label, bool $require_secret ) use ( $profile, $provider ): void {
		$edit_nonce = wp_create_nonce(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'save-access-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-credential-modal' ); ?>" data-modal="access"<?php echo $require_secret ? ' data-require-secret="1"' : ''; ?> data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $edit_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-kind="<?php echo esc_attr( $profile['kind'] ); ?>" data-configuration="<?php echo esc_attr( $profile['configuration_json'] ); ?>" data-expires-on="<?php echo esc_attr( $profile['expiry']['manual_expires_on'] ?? '' ); ?>" data-provider-expires-on="<?php echo esc_attr( $profile['provider_expires_on'] ); ?>" data-self-destruct="<?php echo ! empty( $profile['self_destruct'] ) ? '1' : '0'; ?>" data-destroy-on="<?php echo esc_attr( $profile['destroy_on'] ?? '' ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php
	};
	if ( $profile['configured'] && $provider['capabilities']['credentials'] ) {
		?>
		<form method="post" action="" class="ran-booster-inline-form" data-ran-booster-enhanced-mutation data-ran-booster-credential-validation data-ran-booster-error-target="#ran-booster-credential-validation-error-<?php echo esc_attr( $profile['id'] ); ?>" hx-post="" hx-target="#ran-booster-credential-validation-error-<?php echo esc_attr( $profile['id'] ); ?>" hx-swap="outerHTML" hx-sync="this:drop">
		<?php
		\RAN\Admin\Component\NonceField::print(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'validate-access-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<input type="hidden" name="ran_booster[action]" value="validate-access-profile"><input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $profile['id'] ); ?>"><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"><?php esc_html_e( 'Validate', 'ran-booster' ); ?></button></form>
		<?php
	}
	if ( ! $profile['editable'] ) {
		if ( $can_swap_consumers ) {
			$render_swap_link();
			$render_usage_list();
		}
		?>
		<span class="description"><?php esc_html_e( 'Managed by deployment configuration', 'ran-booster' ); ?></span>
		<?php
		return;
	}
	if ( ! $credential_authority_held ) {
		return;
	}
	if ( $credentials_read_only ) {
		?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></button><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
		<?php
		return;
	}
	$delete_credential_url = add_query_arg(
		array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => $profile['id'],
		),
		$credential_delete_base
	);
	if ( $can_replace_token ) {
		$render_access_link(
			add_query_arg(
				array(
					'replace_credential' => $profile['id'],
					'require_secret'     => '1',
				),
				$credentials_url
			) . '#ran-booster-credential-editor',
			__( 'Replace token', 'ran-booster' ),
			true
		);
	}
	$render_access_link(
		add_query_arg( 'replace_credential', $profile['id'], $credentials_url ) . '#ran-booster-credential-editor',
		__( 'Edit', 'ran-booster' ),
		false
	);
	if ( $can_swap_consumers ) {
		$render_swap_link();
	}
	$delete_credential_nonce = wp_create_nonce(
		\RAN\Admin\ProviderProfileAdminController::nonce_action(
			'delete-access-profile',
			(string) $provider['code'],
			(string) $profile['id']
		)
	);
	?>
	<?php if ( $usage_available ) { ?>
		<a href="<?php echo esc_url( $delete_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid', false, true ) . ' ran-booster-open-delete-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $delete_credential_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="<?php echo esc_attr( (string) $usage['total'] ); ?>" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo $holds_public_lookup ? '1' : '0'; ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></a>
	<?php } else { ?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) . ' ran-booster-open-delete-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $delete_credential_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo $holds_public_lookup ? '1' : '0'; ?>" aria-haspopup="dialog" aria-controls="ran-booster-delete-access-modal" <?php disabled( true ); ?>><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
	<?php } ?>
	<?php
	$render_usage_list();
};
/*
 * Branch repositories a webhook secret may sign for: a link to the
 * repository's Push-to-Deploy card, or plain text when no live repository
 * page can open it.
 *
 * @param list<array{repository: string, url: ?string}> $repositories
 */
$render_push_repositories = static function ( array $repositories, ?string $list_class = null ) use ( $render_repository_locator ): void {
	?>
	<ul<?php echo null !== $list_class ? ' class="' . esc_attr( $list_class ) . '"' : ''; ?>>
		<?php foreach ( $repositories as $push_repository ) { ?>
			<li>
				<?php if ( null === $push_repository['url'] ) { ?>
					<?php if ( null !== $list_class ) { ?>
						<span class="ran-booster-usage-list__locator"><?php $render_repository_locator( $push_repository['repository'] ); ?></span>
					<?php } else { ?>
						<?php echo esc_html( $push_repository['repository'] ); ?>
					<?php } ?>
				<?php } else { ?>
					<a<?php echo null !== $list_class ? ' class="ran-booster-usage-list__locator"' : ''; ?> href="<?php echo esc_url( $push_repository['url'] ); ?>"><?php $render_repository_locator( $push_repository['repository'] ); ?></a>
				<?php } ?>
			</li>
		<?php } ?>
	</ul>
	<?php
};
$render_webhook_cell      = static function ( array $profile, string $column ) use ( $render_push_repositories, $render_repository_locator, $provider, $secrets_url, $delete_webhook_interaction_values, $credentials_read_only, $credential_authority_held, $file_mods_notice_id ): void {
	if ( ! $credential_authority_held ) {
		return;
	}

	if ( 'name' === $column ) {
		$is_config_managed = 'constant' === ( $profile['source'] ?? null ) || empty( $profile['editable'] );
		?>
		<strong<?php echo $is_config_managed ? ' class="ran-booster-provider-management-table__config-id"' : ''; ?>><?php echo esc_html( $profile['label'] ); ?></strong>
		<?php
		return;
	}

	if ( 'scope' === $column ) {
		?>
		<span><?php echo esc_html( $profile['scope_label'] . ' · ' ); ?><?php $render_repository_locator( (string) $profile['target'] ); ?></span>
		<?php

		return;
	}

	if ( 'usage' === $column ) {
		$push_repositories = is_array( $profile['push_repositories'] ?? null ) ? $profile['push_repositories'] : array();
		$push_count        = count( $push_repositories );
		if ( 1 === $push_count ) {
			$push_repository = $push_repositories[0];
			if ( null === $push_repository['url'] ) {
				?>
				<span class="ran-booster-usage-list__locator"><?php $render_repository_locator( $push_repository['repository'] ); ?></span>
				<?php
			} else {
				?>
				<a class="ran-booster-usage-list__locator" href="<?php echo esc_url( $push_repository['url'] ); ?>"><?php $render_repository_locator( $push_repository['repository'] ); ?></a>
				<?php
			}

			return;
		}
		if ( 1 < $push_count ) {
			?>
			<details class="ran-booster-usage-disclosure ran-booster-webhook-secret-repositories">
				<?php /* translators: %d is the number of repositories. */ ?>
				<summary><?php echo esc_html( sprintf( _n( '%d repository', '%d repositories', $push_count, 'ran-booster' ), $push_count ) ); ?></summary>
				<?php $render_push_repositories( $push_repositories, 'ran-booster-usage-disclosure__list' ); ?>
			</details>
			<?php
			return;
		}
		$usage       = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array();
		$usage_total = ! empty( $usage['available'] ) ? (int) ( $usage['total'] ?? 0 ) : -1;
		$is_not_used = array_key_exists( 'not_used', $profile )
			? ! empty( $profile['not_used'] )
			: 0 === $usage_total;
		if ( $is_not_used ) {
			\RAN\Admin\Component\StatusBadge::print_intent( __( 'Not used', 'ran-booster' ), 'none' );

			return;
		}
		echo esc_html( $profile['usage_label'] );

		return;
	}

	if ( 'health' === $column ) {
		echo esc_html( $profile['health_label'] );

		return;
	}

	if ( ! $profile['editable'] ) {
		?>
		<span class="description"><?php esc_html_e( 'Managed by deployment configuration', 'ran-booster' ); ?></span>
		<?php
		return;
	}

	$is_manual_origin = 'manual' === ( is_string( $profile['origin'] ?? null ) ? $profile['origin'] : 'manual' );
	$can_edit_webhook = empty( $profile['retired'] ) && $is_manual_origin;

	if ( $credentials_read_only ) {
		if ( $can_edit_webhook ) {
			?>
			<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></button><?php } ?><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
		<?php
		return;
	}

	if ( $can_edit_webhook ) {
		$webhook_in_use     = is_array( $profile['push_repositories'] ?? null ) && array() !== $profile['push_repositories'];
		$edit_webhook_nonce = wp_create_nonce(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'save-webhook-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<a href="<?php echo esc_url( add_query_arg( 'edit_webhook_secret', $profile['id'], $secrets_url ) . '#ran-booster-webhook-editor' ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $edit_webhook_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-scope="<?php echo esc_attr( $profile['scope'] ); ?>" data-target="<?php echo esc_attr( $profile['target'] ); ?>" data-webhook-in-use="<?php echo $webhook_in_use ? '1' : '0'; ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></a><?php } ?><form method="post" action="" class="ran-booster-inline-form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $delete_webhook_interaction_values ); ?>">
	<?php
	\RAN\Admin\Component\NonceField::print(
		\RAN\Admin\ProviderProfileAdminController::nonce_action(
			'delete-webhook-profile',
			(string) $provider['code'],
			(string) $profile['id']
		)
	);
	?>
	<input type="hidden" name="ran_booster[action]" value="delete-webhook-profile"><input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $profile['id'] ); ?>"><input type="hidden" name="ran_booster[confirmed]" value="0" data-ran-booster-confirm-input><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-confirm="<?php echo esc_attr( $profile['delete_confirmation'] ); ?>" data-confirm-title="<?php echo esc_attr( (string) ( $profile['delete_confirmation_title'] ?? __( 'Delete webhook secret', 'ran-booster' ) ) ); ?>" data-confirm-action="<?php echo esc_attr( (string) ( $profile['delete_confirmation_action'] ?? __( 'Delete', 'ran-booster' ) ) ); ?>" data-confirm-intent="irreversible"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button></form>
	<?php
};
$is_repository_detail   = 'overview' === $provider_view && 'repositories' === $provider_task && '' !== $requested_repository_id;
$provider_is_card       = in_array( $provider_view, \RAN\Admin\AdminRoutes::PROVIDER_MANAGEMENT_VIEWS, true );
$shows_file_mods_notice = $credential_authority_held && $credentials_read_only && ! $is_repository_detail && (
	( 'overview' === $provider_view && ( $has_credential_settings || $has_webhook_settings ) )
	|| ( 'credentials' === $provider_view && $has_credential_settings )
	|| ( 'signing-secrets' === $provider_view && $has_webhook_settings )
);
/*
 * One shared "delivery not ready" notice, printed at the top of every
 * repository integrations sub-panel while the site cannot receive webhook
 * deliveries. Severity is always warning (yellow) because Push-to-Deploy
 * cannot receive deliveries regardless of whether the blocker is a site
 * address requirement or a storage failure.
 */
$render_webhook_delivery_notice = static function () use ( $webhook_assistance_provider_capable, $webhook_assistance_site_ready, $webhook_site_reasons ): void {
	if ( ! $webhook_assistance_provider_capable || $webhook_assistance_site_ready ) {
		return;
	}
	$reason_html = trim( implode( ' ', $webhook_site_reasons ) );
	?>
	<div class="notice notice-warning inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
		<?php if ( '' !== $reason_html ) { ?>
			<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php esc_html_e( 'Push-to-Deploy is not ready.', 'ran-booster' ); ?></div>
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php echo wp_kses_post( $reason_html ); ?></p>
			</div>
		<?php } else { ?>
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php esc_html_e( 'Push-to-Deploy is not ready.', 'ran-booster' ); ?></p>
			</div>
		<?php } ?>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
	</div>
	<?php
};

?>

<div id="ran-booster-provider-profile-region" data-ran-booster-admin-mutation-region="provider-profiles">
<?php settings_errors(); ?>
<?php if ( $credential_authority_held && isset( $webhook_rotation_notice ) ) { ?>
	<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-webhook-rotation-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<?php foreach ( $webhook_rotation_notice['sections'] as $rotation_section ) { ?>
				<p><?php echo esc_html( $rotation_section['message'] ); ?></p>
				<?php if ( array() !== $rotation_section['repositories'] ) { ?>
					<?php $render_push_repositories( $rotation_section['repositories'] ); ?>
				<?php } ?>
			<?php } ?>
		</div>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
	</div>
<?php } ?>
<?php if ( 'overview' !== $provider_view ) { ?>
	<header class="ran-booster-action-row ran-booster-provider-management__header">
		<div>
			<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1"><?php echo esc_html( 'credentials' === $provider_view ? __( 'Credentials', 'ran-booster' ) : __( 'Webhook secrets', 'ran-booster' ) ); ?></h2>
			<p class="ran-booster-page-heading__description">
				<?php
				echo esc_html(
					'credentials' === $provider_view
						? $credential_management_description
						: $secret_management_description
				);
				?>
			</p>
			<?php if ( 'signing-secrets' === $provider_view && $webhook_can_add && $webhook_at_capacity && $credential_authority_held ) { ?>
				<p id="ran-booster-webhook-capacity-note" class="ran-booster-page-heading__description"><?php echo esc_html( $webhook_capacity_note ); ?></p>
			<?php } ?>
		</div>
		<?php if ( 'credentials' === $provider_view && $has_credential_settings && $credential_authority_held ) { ?>
			<?php if ( $credentials_read_only ) { ?>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></button>
			<?php } else { ?>
				<?php $create_access_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-access-profile', (string) $provider['code'] ) ); ?>
				<a href="<?php echo esc_url( $add_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="access" data-nonce="<?php echo esc_attr( $create_access_nonce ); ?>"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></a>
			<?php } ?>
		<?php } elseif ( 'signing-secrets' === $provider_view && $webhook_can_add && $credential_authority_held ) { ?>
			<?php if ( $credentials_read_only || $webhook_at_capacity ) { ?>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( trim( ( $credentials_read_only ? $file_mods_notice_id : '' ) . ( $webhook_at_capacity ? ' ran-booster-webhook-capacity-note' : '' ) ) ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></button>
			<?php } else { ?>
				<?php $create_webhook_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $provider['code'] ) ); ?>
				<a href="<?php echo esc_url( $add_webhook_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook" data-nonce="<?php echo esc_attr( $create_webhook_nonce ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></a>
			<?php } ?>
		<?php } ?>
	</header>
<?php } ?>
<section class="ran-booster-page-shell ran-booster-provider<?php echo $is_repository_detail ? ' ran-booster-repository-page' : ( 'overview' === $provider_view ? ' ran-booster-provider--overview' : '' ); ?><?php echo $provider_is_card ? ' ran-booster-card' : ''; ?>"<?php echo $provider_is_card ? ' data-ran-booster-card="provider"' : ''; ?> aria-labelledby="ran-booster-provider-heading">
<?php if ( $provider_is_card ) { ?>
	<div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
<?php } ?>
	<?php if ( 'overview' === $provider_view && ! $is_repository_detail ) { ?>
		<header class="ran-booster-page-shell__header ran-booster-provider__header">
			<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1"><?php echo esc_html( $provider['label'] ); ?></h2>
			<p class="ran-booster-page-heading__description"><?php esc_html_e( 'Repository access, integrations and connected packages.', 'ran-booster' ); ?></p>
		</header>
	<?php } ?>


	<?php if ( isset( $github_supplier ) && is_array( $github_supplier ) && ! $is_repository_detail ) { ?>
		<section class="ran-booster-provider__management" aria-label="<?php esc_attr_e( 'GitHub provider source', 'ran-booster' ); ?>">
		<?php if ( $github_supplier['available'] ) { ?>
			<p class="ran-booster-provider__supplier"><?php echo esc_html( $github_supplier['message'] ); ?></p>
		<?php } else { ?>
			<div class="notice notice-warning inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php echo esc_html( $github_supplier['message'] ); ?></p>
			</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
		<?php } ?>
		</section>
	<?php } ?>

	<?php if ( '' !== $provider_trust_notice && ! $is_repository_detail ) { ?>
		<div class="notice notice-info inline ran-booster-provider__trust-notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-provider-trust-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $provider_trust_notice ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
	<?php } ?>

	<?php if ( $storage_unavailable && ! $is_repository_detail ) { ?>
		<div class="notice notice-error inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-storage-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error">
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php esc_html_e( 'Saved credentials are unavailable.', 'ran-booster' ); ?></p>
			</div>
			<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>
				<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="<?php echo esc_url( ( function_exists( 'is_network_admin' ) && is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-settings#ran-booster-storage' ); ?>"><?php esc_html_e( 'Review Secure credential storage in Settings', 'ran-booster' ); ?></a>
			</div>
			<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?>
		</div>
	<?php } ?>

	<?php if ( $shows_file_mods_notice ) { ?>
		<div id="<?php echo esc_attr( $file_mods_notice_id ); ?>" class="notice notice-info inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-file-mods-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><?php esc_html_e( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' ); ?></p>
		</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
	<?php } ?>

	<?php
	$active_confirm_action = null;
	if ( $credential_authority_held && $is_repository_detail && is_object( $webhook_management ) && method_exists( $webhook_management, 'confirm_remove_action' ) ) {
		$confirm_repository_label = is_array( $selected_repository_row ) && is_string( $selected_repository_row['repository'] ?? null )
			? $selected_repository_row['repository']
			: '';
		$active_confirm_action    = $webhook_management->confirm_remove_action( $provider['code'], $requested_repository_id, $confirm_repository_label, $provider_return_url );
	} elseif ( $credential_authority_held && isset( $provider_confirm_action ) && is_array( $provider_confirm_action ) ) {
		$active_confirm_action = $provider_confirm_action;
	}
	?>
	<?php if ( is_array( $active_confirm_action ) ) { ?>
		<?php
		$confirm_action = $active_confirm_action;
		require __DIR__ . '/provider/confirm-action.php';
		?>
	<?php } elseif ( $is_repository_detail ) { ?>
		<?php if ( is_array( $selected_repository_row ) ) { ?>
			<?php
			$has_branch_consumer   = ! empty( $selected_repository_row['has_branch_consumer'] );
			$selected_repo_locator = is_string( $selected_repository_row['repository'] ?? null ) ? $selected_repository_row['repository'] : '';
			$selected_repo_id      = is_string( $selected_repository_row['repository_id'] ?? null ) ? $selected_repository_row['repository_id'] : '';
			$webhook_scope_labels  = array();
			$webhook_scope_codes   = array();
			$has_repository_scope  = false;
			foreach ( is_array( $provider['webhook_scopes'] ?? null ) ? $provider['webhook_scopes'] : array() as $scope_meta ) {
				if ( is_array( $scope_meta ) && is_string( $scope_meta['code'] ?? null ) ) {
					$webhook_scope_labels[ $scope_meta['code'] ] = is_string( $scope_meta['label'] ?? null ) ? $scope_meta['label'] : $scope_meta['code'];
					$webhook_scope_codes[]                       = $scope_meta['code'];
					if ( 'repository' === $scope_meta['code'] ) {
						$has_repository_scope = true;
					}
				}
			}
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
			$manual_webhooks_url           = null;
			if ( null !== $webhook_management && method_exists( $webhook_management, 'repository_webhooks_url' ) ) {
				$manual_webhooks_url = $webhook_management->repository_webhooks_url( $provider['code'], $selected_repo_locator );
			}
			if ( null === $manual_webhooks_url ) {
				$provider_webhook_action = is_array( $selected_repository_row['actions']['core:provider-webhooks'] ?? null )
					? $selected_repository_row['actions']['core:provider-webhooks']
					: null;
				if ( is_array( $provider_webhook_action ) && true === ( $provider_webhook_action['external'] ?? false ) && is_string( $provider_webhook_action['url'] ?? null ) && '' !== $provider_webhook_action['url'] && ! str_ends_with( $provider_webhook_action['url'], '#ran-booster-repository-webhook-heading' ) ) {
					$manual_webhooks_url = $provider_webhook_action['url'];
				}
			}
			$manual_has_repo_profile = false;
			foreach ( $manual_profiles as $manual_profile_item ) {
				if ( ! empty( $manual_profile_item['is_repository'] ) ) {
					$manual_has_repo_profile = true;
					break;
				}
			}
			$manual_save_disabled_reason = '';
			if ( ! $credential_authority_held ) {
				$manual_save_disabled_reason = __( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' );
			} elseif ( $credentials_read_only ) {
				$manual_save_disabled_reason = __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' );
			} elseif ( $storage_unavailable ) {
				$manual_save_disabled_reason = __( 'Saved credentials are unavailable.', 'ran-booster' );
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
						'ran_booster_interaction[target]' => \RAN\Admin\ProviderProfileAdminController::TARGET_KEY,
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
					'storage_setup_on_save'       => isset( $storage_setup_on_save ) && true === $storage_setup_on_save,
					'interaction_values'          => is_string( $manual_interaction_values ) ? $manual_interaction_values : '{}',
					'field_prefix'                => 'ran-booster-manual-webhook',
					'secret_error'                => $manual_secret_error,
					'form_error'                  => $manual_form_error,
					'webhook_verification_scheme' => is_string( $provider['webhook_verification_scheme'] ?? null ) ? $provider['webhook_verification_scheme'] : '',
				);
				ob_start();
				require __DIR__ . '/provider/manual-setup.php';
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
				)
			);
			?>
		<?php } else { ?>
			<header class="ran-booster-page-shell__header ran-booster-provider__header">
				<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1"><?php esc_html_e( 'Repository unavailable', 'ran-booster' ); ?></h2>
			</header>
			<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'That managed repository is no longer available. Return to the repository list and choose a current repository.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
		<?php } ?>
	<?php } elseif ( 'overview' === $provider_view ) { ?>
		<?php if ( ! empty( $provider['credential_kinds'] ) ) { ?>
		<section class="ran-booster-provider-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-access-tokens-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<header class="ran-booster-provider-section__header">
					<h3 id="ran-booster-access-tokens-heading" class="ran-booster-section__title"><?php esc_html_e( 'Repository access', 'ran-booster' ); ?></h3>
					<p class="ran-booster-section__description"><?php echo esc_html( __( 'Saved credentials are used for repository access.', 'ran-booster' ) ); ?></p>
				</header>
			<div class="ran-booster-provider-section__body">
				<?php
				$status_summary_renderer->render(
					$credential_summary['tone'],
					$credential_summary['heading'],
					$credential_summary['description'],
					static function () use ( $credential_row_count, $credentials_url, $add_credential_url, $has_credential_settings, $credential_authority_held, $storage_unavailable, $credentials_read_only, $file_mods_notice_id, $provider ): void {
						if ( 0 === $credential_row_count && $has_credential_settings && $credential_authority_held ) {
							if ( $credentials_read_only ) {
								?>
								<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></button>
								<?php
							} else {
								$overview_create_access_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-access-profile', (string) $provider['code'] ) );
								?>
								<a href="<?php echo esc_url( $add_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="access" data-nonce="<?php echo esc_attr( $overview_create_access_nonce ); ?>"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></a>
								<?php
							}
						} elseif ( ! $storage_unavailable ) {
							?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $credentials_url ); ?>"><?php esc_html_e( 'Manage credentials', 'ran-booster' ); ?></a>
							<?php
						}
					},
					$credential_summary['status']
				);
				$credential_affected_packages = is_array( $credential_summary['affected_packages'] ?? null ) ? $credential_summary['affected_packages'] : array();
				$credential_affected_omitted  = max( 0, (int) ( $credential_summary['affected_packages_omitted'] ?? 0 ) );
			if ( array() !== $credential_affected_packages ) {
				?>
					<div class="ran-booster-provider-expiry-packages" data-ran-booster-credential-expiry-packages>
						<p class="description"><strong><?php esc_html_e( 'Affected packages:', 'ran-booster' ); ?></strong></p>
						<ul class="ran-booster-credential-usage__list">
						<?php foreach ( $credential_affected_packages as $affected_package ) { ?>
								<li><?php $render_credential_package_item( $affected_package ); ?></li>
							<?php } ?>
						<?php if ( 0 < $credential_affected_omitted ) { ?>
								<?php /* translators: %d is the number of additional packages not listed. */ ?>
								<li><?php echo esc_html( sprintf( _n( '%d more package', '%d more packages', $credential_affected_omitted, 'ran-booster' ), $credential_affected_omitted ) ); ?></li>
							<?php } ?>
						</ul>
					</div>
					<?php
			}
			?>
			</div>
		</div></div></section>
		<?php } ?>

		<?php if ( null !== $public_lookup_profile ) { ?>
			<?php require __DIR__ . '/provider-public-lookup-profile.php'; ?>
		<?php } ?>

		<?php if ( $repository_integration_available ) { ?>
			<section class="ran-booster-provider-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-integrations-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<header class="ran-booster-provider-section__header">
					<h3 id="ran-booster-repository-integrations-heading" class="ran-booster-section__title"><?php esc_html_e( 'Repository integrations', 'ran-booster' ); ?></h3>
				</header>
				<div class="ran-booster-provider-section__body">
					<div
						id="ran-booster-provider-tasks"
						class="ran-booster-provider-tasks"
						hx-target="#ran-booster-provider-task-panel"
						hx-select="#ran-booster-provider-task-panel"
						hx-swap="outerHTML transition:false show:none"
						hx-push-url="true"
						hx-history="false"
						hx-sync="this:replace"
					>
						<nav class="ran-booster-provider-task-tabs" aria-label="<?php esc_attr_e( 'Repository integration views', 'ran-booster' ); ?>" hx-boost="true" data-ran-booster-ui-navigation="thin">
							<ul class="filter-links ran-section-navigation ran-section-navigation--thin">
							<?php
							foreach ( array(
								'repositories'   => __( 'Repositories', 'ran-booster' ),
								'push-to-deploy' => __( 'Push-to-Deploy', 'ran-booster' ),
							) as $task => $label ) {
								?>
								<li><a id="ran-booster-provider-task-tab-<?php echo esc_attr( $task ); ?>" class="ran-wp-ui-box-sizing ran-wp-ui-reset-a ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-link is-unstyled ran-booster-provider-task-tab ran-section-navigation__link<?php echo $provider_task === $task ? ' current' : ''; ?>" href="<?php echo esc_url( $task_urls[ $task ] ); ?>" hx-get="<?php echo esc_url( $task_request_urls[ $task ] ); ?>" data-ran-booster-provider-task="<?php echo esc_attr( $task ); ?>" aria-controls="ran-booster-provider-task-panel" <?php echo $provider_task === $task ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a></li>
							<?php } ?>
							</ul>
							<p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress hidden>
								<span class="spinner is-active" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Loading Git provider details…', 'ran-booster' ); ?></span>
							</p>
						</nav>
						<div class="notice notice-error inline ran-booster-provider-task-error ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-task-error tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
							<p><?php esc_html_e( 'Booster could not load that Git provider view. The current view is unchanged; choose the task again to retry.', 'ran-booster' ); ?></p>
						</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>

						<?php if ( 'push-to-deploy' === $provider_task ) { ?>
							<section id="ran-booster-provider-task-panel" class="ran-booster-provider-task-panel" data-ran-booster-provider-task="push-to-deploy" aria-labelledby="ran-booster-provider-task-tab-push-to-deploy">
							<?php if ( empty( $provider['capabilities']['webhooks'] ) ) { ?>
								<p><?php esc_html_e( 'Push-to-Deploy guidance is unavailable for this provider.', 'ran-booster' ); ?></p>
							<?php } else { ?>
								<?php
								$push_to_deploy_provider_label    = is_string( $provider['label'] ?? null ) ? $provider['label'] : '';
								$branch_repo_count                = is_int( $branch_repository_count ?? null ) ? $branch_repository_count : 0;
								$verified_branch_repo_count       = is_int( $verified_branch_repository_count ?? null ) ? $verified_branch_repository_count : 0;
								$automatic_packages               = is_array( $automatic_branch_packages ?? null ) ? $automatic_branch_packages : array();
								$automatic_packages_omitted_count = is_int( $automatic_branch_packages_omitted ?? null ) ? $automatic_branch_packages_omitted : 0;
								$secrets_over_limit               = true === ( $webhook_over_limit ?? false );
								$push_readiness                   = \RAN\Admin\WebhookManagement\WebhookReadiness::push_readiness_summary(
									$webhook_assistance_provider_capable,
									$webhook_assistance_site_ready,
									$storage_unavailable,
									$ready_webhook_profile_count,
									$secrets_over_limit,
									$branch_repo_count,
									$verified_branch_repo_count
								);
								$receiver_row_state               = ! $webhook_assistance_provider_capable
									? 'is-pending'
									: ( $webhook_assistance_site_ready ? 'is-ok' : 'is-warning' );
								$receiver_row_value               = ! $webhook_assistance_provider_capable
									? __( 'Readiness not assessed', 'ran-booster' )
									: ( $webhook_assistance_site_ready
										? __( 'Ready for public HTTPS delivery', 'ran-booster' )
										: __( 'Not ready for Git provider delivery', 'ran-booster' ) );
								$secrets_row_state                = $secrets_over_limit
									? 'is-error'
									: ( 0 < $ready_webhook_profile_count ? 'is-ok' : 'is-warning' );
								$secrets_row_value                = $secrets_over_limit
									? __( 'Deliveries refused: over the secret limit', 'ran-booster' )
									: sprintf( /* translators: %d is the number of locally ready signing profiles. */ _n( '%d ready locally', '%d ready locally', $ready_webhook_profile_count, 'ran-booster' ), $ready_webhook_profile_count );
								$branch_repos_row_state           = 0 >= $branch_repo_count
									? 'is-neutral'
									: ( $verified_branch_repo_count < $branch_repo_count ? 'is-warning' : 'is-ok' );
								$automatic_package_total          = count( $automatic_packages ) + $automatic_packages_omitted_count;
								$automatic_row_state              = 0 < $automatic_package_total ? 'is-info' : 'is-neutral';
								$automatic_row_value              = 0 === $automatic_package_total
									? __( "None yet. Set a Branch package's Updates to Automatic.", 'ran-booster' )
									: sprintf( /* translators: %d is the number of Branch packages set to Automatic. */ _n( '%d package', '%d packages', $automatic_package_total, 'ran-booster' ), $automatic_package_total );
								?>
							<div class="ran-booster-provider-task-panel__heading">
								<div>
									<p class="ran-booster-section__description"><?php echo esc_html( sprintf( /* translators: %s is the repository provider name. */ __( 'Updates a Branch package on this site when you push to its branch on %s, via a webhook trigger.', 'ran-booster' ), $push_to_deploy_provider_label ) ); ?></p>
								</div>
							</div>
								<div data-ran-booster-ui-disclosure="provider-push-readiness" data-ran-booster-ui-disclosure-density="compact">
									<details data-ran-booster-ui-disclosure-fallback class="ran-booster-provider-disclosure ran-booster-disclosure ran-booster-push-readiness-disclosure"<?php echo $push_readiness['open'] ? ' open' : ''; ?>>
										<summary>
											<span data-ran-booster-ui-disclosure-heading="h4"><?php esc_html_e( 'Readiness', 'ran-booster' ); ?></span>
											<span data-ran-booster-ui-disclosure-meta>
												<?php if ( ! in_array( $push_readiness['state'], array( 'set_up', 'neutral' ), true ) ) { ?>
													<span class="ran-booster-push-readiness-disclosure__summary"><?php echo esc_html( $push_readiness['summary'] ); ?></span>
												<?php } ?>
												<?php \RAN\Admin\Component\StatusBadge::print_intent( $push_readiness['badge'], $push_readiness['badge_intent'] ); ?>
											</span>
										</summary>
										<div data-ran-booster-ui-disclosure-content class="ran-booster-provider-disclosure__body ran-booster-disclosure__body ran-booster-readiness-disclosure__body">
											<ul class="ran-booster-readiness-list ran-booster-push-readiness__list">
												<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $receiver_row_state ); ?>">
													<?php \RAN\Admin\Component\NoticeIcon::print_state( $receiver_row_state ); ?>
													<strong><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></strong>
													<span class="ran-booster-push-readiness__value"><?php echo esc_html( $receiver_row_value ); ?></span>
												</li>
												<?php if ( ! $storage_unavailable ) { ?>
													<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $secrets_row_state ); ?>">
														<?php \RAN\Admin\Component\NoticeIcon::print_state( $secrets_row_state ); ?>
														<strong><?php esc_html_e( 'Webhook secrets', 'ran-booster' ); ?></strong>
														<span class="ran-booster-push-readiness__value"><?php echo esc_html( $secrets_row_value ); ?></span>
														<?php if ( $has_webhook_settings ) { ?>
															<div class="ran-booster-push-readiness__actions">
																<?php if ( 0 === $webhook_row_count && ! $secrets_over_limit && ! $credentials_read_only && $credential_authority_held ) { ?>
																	<?php $readiness_create_webhook_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $provider['code'] ) ); ?>
																	<a href="<?php echo esc_url( $add_webhook_url ); ?>" class="ran-booster-open-credential-modal" data-modal="webhook" data-nonce="<?php echo esc_attr( $readiness_create_webhook_nonce ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></a>
																<?php } else { ?>
																	<a href="<?php echo esc_url( $secrets_url ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
																<?php } ?>
															</div>
														<?php } ?>
													</li>
												<?php } ?>
												<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $branch_repos_row_state ); ?>">
													<?php \RAN\Admin\Component\NoticeIcon::print_state( $branch_repos_row_state ); ?>
													<strong><?php esc_html_e( 'A webhook on each Branch repository', 'ran-booster' ); ?></strong>
													<span class="ran-booster-push-readiness__value"><?php echo esc_html( $push_readiness['verified_label'] ); ?></span>
													<?php if ( 0 < $branch_repo_count ) { ?>
														<div class="ran-booster-push-readiness__actions"><a href="#ran-booster-receiver-setup"><?php esc_html_e( 'Set up a webhook', 'ran-booster' ); ?></a></div>
													<?php } ?>
												</li>
												<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $automatic_row_state ); ?>">
													<?php \RAN\Admin\Component\NoticeIcon::print_state( $automatic_row_state ); ?>
													<strong><?php esc_html_e( 'Packages set to Automatic', 'ran-booster' ); ?></strong>
													<span class="ran-booster-push-readiness__value"><?php echo esc_html( $automatic_row_value ); ?></span>
													<?php if ( array() !== $automatic_packages || 0 < $automatic_packages_omitted_count ) { ?>
														<div class="ran-booster-push-readiness__actions">
															<ul class="ran-booster-push-readiness__packages">
																<?php foreach ( $automatic_packages as $automatic_package ) { ?>
																	<li>
																		<?php if ( '' !== $automatic_package['settings_url'] ) { ?>
																			<a href="<?php echo esc_url( $automatic_package['settings_url'] ); ?>"><?php echo esc_html( $automatic_package['display_name'] ); ?></a>
																		<?php } else { ?>
																			<?php echo esc_html( $automatic_package['display_name'] ); ?>
																		<?php } ?>
																	</li>
																<?php } ?>
																<?php if ( 0 < $automatic_packages_omitted_count ) { ?>
																	<?php /* translators: %d is the number of additional packages not listed. */ ?>
																	<li><?php echo esc_html( sprintf( _n( '%d more package', '%d more packages', $automatic_packages_omitted_count, 'ran-booster' ), $automatic_packages_omitted_count ) ); ?></li>
																<?php } ?>
															</ul>
														</div>
													<?php } ?>
												</li>
											</ul>
										</div>
									</details>
								</div>
								<?php
								$receiver_rows = array_values(
									array_filter(
										$repository_table_rows,
										static fn ( array $receiver_row ): bool => '' !== ( is_string( $receiver_row['detail_url'] ?? null ) ? $receiver_row['detail_url'] : '' ) && empty( $receiver_row['historical'] ) && '' !== ( is_string( $receiver_row['repository_id'] ?? null ) ? $receiver_row['repository_id'] : '' )
									)
								);
								$receiver_tabs = array() !== $receiver_rows && null !== $webhook_management && $webhook_management->supports_provider( $provider['code'] );
								$receiver_form = array();
								parse_str( substr( (string) strstr( $overview_url, '?' ), 1 ), $receiver_form );
								unset( $receiver_form['repository'], $receiver_form['panel'] );
								?>
							<section id="ran-booster-receiver-setup" class="ran-booster-settings-section ran-booster-card ran-booster-provider-receiver" data-ran-booster-card="provider" data-ran-booster-receiver-setup><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
								<?php if ( $receiver_tabs ) { ?>
								<div class="ran-booster-provider-receiver__tabs" data-ran-booster-receiver-tabs data-ran-booster-receiver-tabs-label="<?php esc_attr_e( 'Webhook setup', 'ran-booster' ); ?>">
								<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated" data-ran-booster-receiver-panel-label="<?php esc_attr_e( 'Automated setup', 'ran-booster' ); ?>">
									<?php $render_webhook_delivery_notice(); ?>
									<p class="ran-booster-section__description"><?php esc_html_e( 'Booster can set up a Push-to-Deploy webhook for you. Choose a repository below to get started.', 'ran-booster' ); ?></p>
									<form class="ran-booster-provider-receiver__form" method="get" action="<?php echo esc_url( (string) strtok( $overview_url, '?' ) ); ?>">
										<?php foreach ( $receiver_form as $receiver_field => $receiver_value ) { ?>
											<?php if ( is_scalar( $receiver_value ) ) { ?>
												<input type="hidden" name="<?php echo esc_attr( (string) $receiver_field ); ?>" value="<?php echo esc_attr( (string) $receiver_value ); ?>">
											<?php } ?>
										<?php } ?>
										<input type="hidden" name="panel" value="repositories">
										<div class="ran-booster-provider-receiver__field">
											<label for="ran-booster-receiver-repository"><?php esc_html_e( 'Repository (required)', 'ran-booster' ); ?></label>
											<select id="ran-booster-receiver-repository" name="repository" required data-ran-booster-receiver-repository>
												<option value=""><?php esc_html_e( 'Choose a repository', 'ran-booster' ); ?></option>
												<?php
												foreach ( $receiver_rows as $receiver_row ) {
													$receiver_name = is_string( $receiver_row['repository'] ?? null ) ? $receiver_row['repository'] : '';
													$receiver_set  = false;
													$receiver_open = ! empty( $receiver_row['has_branch_consumer'] );
													foreach ( is_array( $receiver_row['details'] ?? null ) ? $receiver_row['details'] : array() as $receiver_detail ) {
														if ( is_array( $receiver_detail ) && 'core:webhook-recorded-status' === ( $receiver_detail['key'] ?? null ) ) {
															$receiver_set = true === ( $receiver_detail['recorded'] ?? false ) && false !== ( $receiver_detail['identified'] ?? true );
															break;
														}
													}
													?>
													<option value="<?php echo esc_attr( (string) $receiver_row['repository_id'] ); ?>" data-ran-booster-webhook-set="<?php echo $receiver_set ? 'true' : 'false'; ?>"<?php echo $receiver_open ? '' : ' disabled'; ?>>
														<?php
														if ( ! $receiver_open ) {
															/* translators: %s: repository name. */
															echo esc_html( sprintf( __( '%s — Push-to-Deploy ineligible', 'ran-booster' ), $receiver_name ) );
														} else {
															echo esc_html(
																$receiver_set
																	/* translators: %s: repository name. */
																	? sprintf( __( '%s — webhook set up', 'ran-booster' ), $receiver_name )
																	: $receiver_name
															);
														}
														?>
													</option>
												<?php } ?>
											</select>
											<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" data-ran-booster-receiver-submit><?php esc_html_e( 'Manage webhook', 'ran-booster' ); ?></button>
										</div>
									</form>
								</div>
								<?php } ?>
								<?php if ( $receiver_tabs ) { ?>
								<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual" data-ran-booster-receiver-panel-label="<?php esc_attr_e( 'Manual setup', 'ran-booster' ); ?>">
								<?php } else { ?>
								<div class="ran-booster-provider-receiver__panel">
									<?php $render_webhook_delivery_notice(); ?>
								<?php } ?>
							<p class="ran-booster-section__description"><?php esc_html_e( 'Generate a webhook for Push-to-Deploy manually using these values. Use a unique generated secret for each repository.', 'ran-booster' ); ?></p>
							<dl class="ran-booster-webhook-endpoint ran-booster-summary-grid">
								<div>
									<dt id="ran-booster-webhook-url-label"><?php esc_html_e( 'Payload URL', 'ran-booster' ); ?></dt>
									<dd><span class="ran-booster-webhook-url" data-copy-value-tools><input type="text" class="regular-text code" value="<?php echo esc_attr( $webhook_endpoint ); ?>" readonly aria-labelledby="ran-booster-webhook-url-label" data-copy-value>
										<?php
										$copy_label    = __( 'Copy payload URL', 'ran-booster' );
										$copy_disabled = '' === $webhook_endpoint;
										require __DIR__ . '/copy-button.php';
										?>
										<span class="ran-booster-portability__password-status" data-copy-value-status data-copied-message="<?php esc_attr_e( 'Payload URL copied to the clipboard.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The payload URL is selected; use your browser copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span></span></dd>
								</div>
								<div><dt><?php esc_html_e( 'Content type', 'ran-booster' ); ?></dt><dd><code>application/json</code></dd></div>
								<?php
								if ( null !== $webhook_setup ) {
									?>
									<div><dt><?php esc_html_e( 'Event', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $webhook_setup['event'] ); ?></dd></div><?php } ?>
							</dl>
								<?php if ( null !== $webhook_setup ) { ?>
								<div data-ran-booster-ui-disclosure="provider-webhook-setup" data-ran-booster-ui-disclosure-density="compact">
								<details data-ran-booster-ui-disclosure-fallback class="ran-booster-provider-disclosure ran-booster-disclosure">
									<summary><?php esc_html_e( 'Detailed manual setup and troubleshooting', 'ran-booster' ); ?></summary>
									<div data-ran-booster-ui-disclosure-content class="ran-booster-provider-disclosure__body ran-booster-disclosure__body">
										<p><?php echo esc_html( $manual_setup_description ); ?></p>
										<ol><li><?php esc_html_e( 'Paste the payload URL and a matching webhook secret.', 'ran-booster' ); ?></li><li><?php esc_html_e( 'Keep SSL verification enabled and select the push event.', 'ran-booster' ); ?></li><li><?php esc_html_e( 'Trigger a delivery and confirm the Git provider records a successful response.', 'ran-booster' ); ?></li></ol>
										<p><?php esc_html_e( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', 'ran-booster' ); ?></p>
										<p><?php esc_html_e( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', 'ran-booster' ); ?></p>
										<p><a href="<?php echo esc_url( $webhook_operations_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the webhook operations guide', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
										<p><a href="<?php echo esc_url( $webhook_setup['documentation_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $provider_instructions_label ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
										<?php if ( $webhook_setup['documentation_url'] !== $webhook_setup['delivery_documentation_url'] ) { ?>
											<p><a href="<?php echo esc_url( $webhook_setup['delivery_documentation_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Delivery troubleshooting', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
										<?php } ?>
									</div>
								</details></div>
							<?php } else { ?>
								<p><?php esc_html_e( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', 'ran-booster' ); ?></p>
								<p><?php esc_html_e( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', 'ran-booster' ); ?></p>
								<p><a href="<?php echo esc_url( $webhook_operations_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the webhook operations guide', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
								<p><a href="<?php echo esc_url( $task_urls['repositories'] ); ?>" hx-get="<?php echo esc_url( $task_request_urls['repositories'] ); ?>" hx-boost="true"><?php esc_html_e( 'Manage repositories', 'ran-booster' ); ?></a></p>
							<?php } ?>
								</div>
								<?php if ( $receiver_tabs ) { ?>
								</div>
								<?php } ?>
							</div></div></section>
								<?php if ( $has_webhook_settings ) { ?>
									<section class="ran-booster-settings-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-webhook-secrets-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
										<header class="ran-booster-provider-section__header">
											<h4 id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title"><?php esc_html_e( 'Webhook secrets', 'ran-booster' ); ?></h4>
											<p class="ran-booster-section__description"><?php esc_html_e( 'Webhook secrets verify repository webhook deliveries.', 'ran-booster' ); ?></p>
										</header>
										<div class="ran-booster-provider-section__body">
											<?php
											$status_summary_renderer->render(
												$webhook_summary['tone'],
												$webhook_summary['heading'],
												$webhook_summary['description'],
												static function () use ( $secrets_url, $add_webhook_url, $storage_unavailable, $webhook_row_count, $credentials_read_only, $credential_authority_held, $file_mods_notice_id, $provider ): void {
													if ( 0 === $webhook_row_count && $credential_authority_held ) {
														if ( $credentials_read_only ) {
															?>
															<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></button>
															<?php
														} else {
															$summary_create_webhook_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $provider['code'] ) );
															?>
															<a href="<?php echo esc_url( $add_webhook_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook" data-nonce="<?php echo esc_attr( $summary_create_webhook_nonce ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></a>
															<?php
														}
													} elseif ( ! $storage_unavailable ) {
														?>
														<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $secrets_url ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
														<?php
													}
												},
												$webhook_summary['status']
											);
									?>
										</div>
									</div></div></section>
								<?php } ?>
							<?php } ?>
							<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $activity_url ); ?>"><?php esc_html_e( 'View Activity', 'ran-booster' ); ?></a></p>
					</section>
				<?php } else { ?>
					<section id="ran-booster-provider-task-panel" class="ran-booster-provider-task-panel" data-ran-booster-provider-task="repositories" aria-labelledby="ran-booster-managed-webhook-repositories-heading">
						<div class="ran-booster-provider-task-panel__heading">
							<div>
								<h4 id="ran-booster-managed-webhook-repositories-heading" class="ran-booster-section__title"><?php esc_html_e( 'Managed repositories', 'ran-booster' ); ?></h4>
								<p class="ran-booster-section__description"><?php echo esc_html( $repository_webhook_description ); ?></p>
							</div>
						</div>
							<?php
							foreach ( is_array( $repository_enrichment_warnings ?? null ) ? $repository_enrichment_warnings : array() as $enrichment_warning ) {
								?>
							<div class="notice notice-warning inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-repository-enrichment-warning="<?php echo esc_attr( $enrichment_warning['step'] ); ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
								<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
									<p><?php echo wp_kses_post( $enrichment_warning['message_html'] ); ?></p>
								</div>
								<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
							</div>
								<?php
							}
							?>
							<?php if ( array() !== $repository_table_rows ) { ?>
								<?php if ( ! $repository_inventory_available ) { ?>
									<p class="description"><?php esc_html_e( 'Repository inventory is unavailable; shown records may be incomplete.', 'ran-booster' ); ?></p>
								<?php } ?>
							<div class="ran-booster-collection">
							<div class="ran-booster-provider-repository-tools ran-booster-collection__toolbar">
								<label class="screen-reader-text" for="ran-booster-provider-repository-search"><?php esc_html_e( 'Filter managed repositories', 'ran-booster' ); ?></label>
								<input id="ran-booster-provider-repository-search" type="search" placeholder="<?php esc_attr_e( 'Filter managed repositories…', 'ran-booster' ); ?>" data-ran-booster-provider-repository-filter>
								<span
									data-ran-booster-provider-repository-count
									aria-live="polite"
								>
									<?php echo esc_html( $repository_row_count_label ); ?>
								</span>
							</div>
								<?php $repository_table_renderer->render( 'ran-booster-managed-webhook-repositories-heading', $repository_table_rows ); ?>
							</div>
						<?php } elseif ( $repository_inventory_available ) { ?>
							<div class="ran-booster-provider-empty-actions">
								<p><?php echo esc_html( $empty_repository_description ); ?></p>
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $install_plugin_url ); ?>"><?php esc_html_e( 'Install a plugin', 'ran-booster' ); ?></a>
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $install_theme_url ); ?>"><?php esc_html_e( 'Install a theme', 'ran-booster' ); ?></a>
							</div>
						<?php } else { ?>
							<p class="description"><?php esc_html_e( 'Managed repository status is temporarily unavailable.', 'ran-booster' ); ?></p>
						<?php } ?>
				</section>
			<?php } ?>
					</div>
				</div>
			</div></div></section>
		<?php } ?>
	<?php } elseif ( 'credentials' === $provider_view ) { ?>
		<?php if ( $has_credential_settings ) { ?>
			<?php
			$render_credential_toolbar = static function () use ( $provider, $provider_list_action_url, $provider_list_state, $credential_scopes ): void {
				?>
			<form class="ran-booster-provider-list-controls" method="get" action="<?php echo esc_url( $provider_list_action_url ); ?>">
				<input type="hidden" name="page" value="ran-booster"><input type="hidden" name="tab" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="view" value="credentials">
				<input type="hidden" name="orderby" value="<?php echo esc_attr( $provider_list_state['orderby'] ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( $provider_list_state['order'] ); ?>"><input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $provider_list_state['per_page'] ); ?>">
				<div>
					<label class="screen-reader-text" for="ran-booster-credential-kind-filter"><?php esc_html_e( 'Filter by credential type', 'ran-booster' ); ?></label>
					<select id="ran-booster-credential-kind-filter" name="kind"><option value=""><?php esc_html_e( 'All credential types', 'ran-booster' ); ?></option>
					<?php
					foreach ( $provider['credential_kinds'] as $kind ) {
						?>
						<option value="<?php echo esc_attr( $kind['code'] ); ?>" <?php selected( $kind['code'], $provider_list_state['kind'] ); ?>><?php echo esc_html( $kind['label'] ); ?></option><?php } ?></select>
					<label class="screen-reader-text" for="ran-booster-credential-scope-filter"><?php esc_html_e( 'Filter by scope', 'ran-booster' ); ?></label>
					<select id="ran-booster-credential-scope-filter" name="scope"><option value=""><?php esc_html_e( 'All scopes', 'ran-booster' ); ?></option>
					<?php
					foreach ( $credential_scopes as $scope_key => $scope_label ) {
						?>
						<option value="<?php echo esc_attr( $scope_key ); ?>" <?php selected( $scope_key, $provider_list_state['scope'] ); ?>><?php echo esc_html( $scope_label ); ?></option><?php } ?></select>
				</div>
				<div><label class="screen-reader-text" for="ran-booster-credential-search"><?php esc_html_e( 'Search credentials', 'ran-booster' ); ?></label><input id="ran-booster-credential-search" type="search" name="s" value="<?php echo esc_attr( $provider_list_state['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search credentials…', 'ran-booster' ); ?>"><button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button></div>
			</form>
				<?php
			};
	?>
			<?php
				$credential_filters_active = '' !== (string) ( $provider_list_state['kind'] ?? '' )
					|| '' !== (string) ( $provider_list_state['scope'] ?? '' )
					|| '' !== (string) ( $provider_list_state['search'] ?? '' );
				$credential_empty_message  = $credential_filters_active
					? __( 'No credentials match the current filters.', 'ran-booster' )
					: __( 'No credentials are saved for this Git provider. An expired credential with automatic removal enabled is deleted automatically; use Add credential to save a replacement.', 'ran-booster' );
				$provider_management_table_renderer->render(
					\RAN\Admin\Component\ProviderManagementTableRenderer::ACCESS,
					$credential_list['rows'],
					$credential_empty_message,
					$render_credential_cell,
					$credential_sort_urls,
					$credential_pagination,
					$credential_result_visibility,
					$render_credential_toolbar
				);
			?>
		<?php } ?>
	<?php } elseif ( 'signing-secrets' === $provider_view ) { ?>
		<?php if ( $has_webhook_settings && ! $credential_authority_held ) { ?>
			<div class="notice notice-info inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-webhook-secrets-restricted data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info">
				<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<p><?php esc_html_e( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' ); ?></p>
				</div>
				<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
			</div>
			<?php
			$status_summary_renderer->render(
				$webhook_summary['tone'],
				$webhook_summary['heading'],
				$webhook_summary['description'],
				static function (): void {
				},
				$webhook_summary['status']
			);
			?>
		<?php } elseif ( $has_webhook_settings ) { ?>
			<div id="ran-booster-delete-webhook-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
			<?php
			$render_secret_toolbar = static function () use ( $provider, $provider_list_action_url, $provider_list_state ): void {
				?>
			<form class="ran-booster-provider-list-controls" method="get" action="<?php echo esc_url( $provider_list_action_url ); ?>"><input type="hidden" name="page" value="ran-booster"><input type="hidden" name="tab" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="view" value="signing-secrets"><input type="hidden" name="orderby" value="<?php echo esc_attr( $provider_list_state['orderby'] ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( $provider_list_state['order'] ); ?>"><input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $provider_list_state['per_page'] ); ?>"><div><label class="screen-reader-text" for="ran-booster-secret-scope-filter"><?php esc_html_e( 'Filter by scope', 'ran-booster' ); ?></label><select id="ran-booster-secret-scope-filter" name="scope"><option value=""><?php esc_html_e( 'All scopes', 'ran-booster' ); ?></option>
				<?php
				foreach ( $provider['webhook_scopes'] as $scope ) {
					?>
				<option value="<?php echo esc_attr( $scope['code'] ); ?>" <?php selected( $scope['code'], $provider_list_state['scope'] ); ?>><?php echo esc_html( $scope['label'] ); ?></option><?php } ?></select><label class="screen-reader-text" for="ran-booster-secret-status-filter"><?php esc_html_e( 'Filter by status', 'ran-booster' ); ?></label><select id="ran-booster-secret-status-filter" name="status"><option value=""><?php esc_html_e( 'All statuses', 'ran-booster' ); ?></option><option value="ready" <?php selected( 'ready', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Ready locally', 'ran-booster' ); ?></option><option value="attention" <?php selected( 'attention', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></option><option value="not_used" <?php selected( 'not_used', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Not used', 'ran-booster' ); ?></option></select></div><div><label class="screen-reader-text" for="ran-booster-secret-search"><?php esc_html_e( 'Search webhook secrets', 'ran-booster' ); ?></label><input id="ran-booster-secret-search" type="search" name="s" value="<?php echo esc_attr( $provider_list_state['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search secrets…', 'ran-booster' ); ?>"><button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button></div></form>
				<?php
			};
	?>
			<?php
			$webhook_filters_active = '' !== (string) ( $provider_list_state['scope'] ?? '' )
				|| '' !== (string) ( $provider_list_state['status'] ?? '' )
				|| '' !== (string) ( $provider_list_state['search'] ?? '' );
			$webhook_empty_message  = $webhook_filters_active
				? __( 'No webhook secrets match the current filters.', 'ran-booster' )
				: __( 'No webhook secrets are saved for this Git provider. Use Add webhook secret to save one.', 'ran-booster' );
			$provider_management_table_renderer->render(
				\RAN\Admin\Component\ProviderManagementTableRenderer::WEBHOOK,
				$webhook_list['rows'],
				$webhook_empty_message,
				$render_webhook_cell,
				$webhook_sort_urls,
				$webhook_pagination,
				null,
				$render_secret_toolbar
			);
			?>
		<?php } elseif ( ! $provider_has_webhook_settings ) { ?>
			<?php
			$provider_docs_url = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
				. '?page=ran-booster&tab=documentation#ran-booster-push-to-deploy';
			?>
			<div class="notice notice-info inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-webhook-settings-unsupported data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info">
				<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<p>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: 1: Git provider name, 2: opening link tag to Push-to-Deploy documentation, 3: closing link tag. */
								esc_html__( '%1$s does not support webhook secrets in Booster. %2$sRead Push-to-Deploy documentation%3$s.', 'ran-booster' ),
								esc_html( (string) $provider['label'] ),
								'<a href="' . esc_url( $provider_docs_url ) . '">',
								'</a>'
							)
						);
						?>
					</p>
				</div>
				<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
			</div>
		<?php } ?>
	<?php } ?>
<?php if ( $provider_is_card ) { ?>
	</div></div>
<?php } ?>
</section>

<?php
if ( ! $is_repository_detail ) {
	require __DIR__ . '/provider/modals.php';
} elseif ( ! empty( $repository_editable_webhook ) ) {
	$webhook_modal_only      = true;
	$pending_webhook_failure = $editor_pending_webhook_failed ?? null;
	require __DIR__ . '/provider/modals.php';
}
?>
</div>
