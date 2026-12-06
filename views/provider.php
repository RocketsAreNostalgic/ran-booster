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
 * @var array{kind: string, heading: string, descriptions: list<string>, packages: list<array{type: string, identifier: string, installed: bool, edit_url: ?string}>, replacement_options?: list<array{id: string, label: string}>, replacement_error?: string, can_confirm: bool, confirm_label: string, cancel_url: string, form_action: string, nonce_action: ?string, hidden_fields: array<string, string>}|null $provider_confirm_action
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
 * @var string $repository_view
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
 * @var bool $webhook_assistance_provider_capable
 * @var bool $webhook_assistance_site_ready
 * @var bool $webhook_has_hard_failure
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
 * @var list<string>|null $webhook_site_reason_codes
 * @var array<string, string> $credential_scopes
 * @var array<string, string> $credential_sort_urls
 * @var array<string, string> $package_type_labels
 * @var array<string, string> $provider_mutation_fields
 * @var array<string, string> $repository_view_request_urls
 * @var array<string, string> $repository_view_urls
 * @var array<string, string> $task_request_urls
 * @var array<string, string> $task_urls
 * @var array<string, string> $webhook_sort_urls
 * @var array{item_count_label:string,page_label:string,current:int,pages:int,per_page:int,action_url:string,hidden_fields:array<string,scalar>,previous_url:string,next_url:string} $credential_pagination
 * @var array<string, mixed> $provider
 * @var array<string, mixed> $provider_list_state
 * @var array{item_count_label:string,page_label:string,current:int,pages:int,per_page:int,action_url:string,hidden_fields:array<string,scalar>,previous_url:string,next_url:string,page_size:bool} $webhook_pagination
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int} $credential_list
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int} $webhook_list
 * @var array{tone: string, status: string, heading: string, description: string, affected_packages?: list<array{type: string, identifier: string, installed: bool, edit_url: ?string}>, affected_packages_omitted?: int} $credential_summary
 * @var array{tone: string, status: string, heading: string, description: string} $webhook_summary
 * @var array<string, int|bool> $repository_integration_summary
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
$file_mods_notice_id            = 'ran-booster-provider-file-mods-notice';
$provider_trust_notice          = is_string( $provider['trust_notice'] ?? null ) ? $provider['trust_notice'] : '';
$webhook_can_add                = $has_webhook_settings && array() !== $provider['webhook_scopes'];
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
$credential_has_overflow_usage  = static function ( array $profile ): bool {
	$usage = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array();

	return ! empty( $usage['available'] ) && 3 < (int) ( $usage['total'] ?? 0 ) && is_array( $usage['packages'] ?? null ) && array() !== $usage['packages'];
};
$credential_result_visibility   = static function ( array $profile ) use ( $provider, $credential_feedback_for, $credential_has_overflow_usage ): ?bool {
	$has_validation = ! empty( $profile['configured'] ) && ! empty( $provider['capabilities']['credentials'] );
	$has_overflow   = $credential_has_overflow_usage( $profile );
	if ( ! $has_validation && ! $has_overflow ) {
		return null;
	}
	if ( ! $has_validation ) {
		return false;
	}
	$feedback = $credential_feedback_for( $profile );

	return null !== $feedback['message'] || null !== $feedback['error'];
};
$render_credential_package_item = static function ( array $package_usage ) use ( $package_type_labels ): void {
	$type       = is_string( $package_usage['type'] ?? null ) ? $package_usage['type'] : 'plugin';
	$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
	$edit_url   = is_string( $package_usage['edit_url'] ?? null ) ? $package_usage['edit_url'] : null;
	$label      = ( $package_type_labels[ $type ] ?? ucfirst( $type ) ) . ': ' . $identifier;
	if ( null !== $edit_url ) {
		?>
		<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php
		return;
	}
	?>
	<span><?php echo esc_html( $label ); ?><?php echo empty( $package_usage['installed'] ) ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
	<?php
};
$credential_delete_base = isset( $credential_return_url ) && is_string( $credential_return_url ) && '' !== $credential_return_url
	? $credential_return_url
	: $credentials_url;
$render_credential_cell = static function ( array $profile, string $column ) use ( $package_type_labels, $provider, $credentials_url, $credential_delete_base, $provider_mutation_fields, $credential_feedback_for, $credentials_read_only, $file_mods_notice_id, $credential_has_overflow_usage, $render_credential_package_item ): void {
	if ( 'name' === $column ) {
		?>
		<strong><?php echo esc_html( $profile['label'] ); ?></strong>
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
		?>
		<span class="ran-booster-credential-usage__count"><?php echo esc_html( $profile['usage_label'] ); ?></span>
		<ul class="ran-booster-credential-usage__list">
			<?php foreach ( array_slice( $usage_packages, 0, 3 ) as $package_usage ) { ?>
				<?php if ( is_array( $package_usage ) ) { ?>
					<li><?php $render_credential_package_item( $package_usage ); ?></li>
				<?php } ?>
			<?php } ?>
		</ul>
		<?php if ( $credential_has_overflow_usage( $profile ) ) { ?>
			<?php
			/* translators: %d: total number of packages using this credential. */
			$show_all_label = sprintf( __( 'Show all %d', 'ran-booster' ), $usage_total );
			?>
			<button
				type="button"
				class="button-link ran-booster-credential-usage__toggle"
				data-ran-booster-credential-usage-toggle
				data-show-label="<?php echo esc_attr( $show_all_label ); ?>"
				data-hide-label="<?php esc_attr_e( 'Hide list', 'ran-booster' ); ?>"
				aria-expanded="false"
				aria-controls="<?php echo esc_attr( 'ran-booster-credential-usage-all-' . (string) $profile['id'] ); ?>"
			><?php echo esc_html( $show_all_label ); ?></button>
		<?php } ?>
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
		if ( $credential_has_overflow_usage( $profile ) ) {
			$usage          = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array();
			$usage_packages = is_array( $usage['packages'] ?? null ) ? $usage['packages'] : array();
			$usage_total    = (int) ( $usage['total'] ?? 0 );
			$usage_omitted  = max( 0, $usage_total - count( $usage_packages ) );
			?>
			<div id="<?php echo esc_attr( 'ran-booster-credential-usage-all-' . (string) $profile['id'] ); ?>" class="ran-booster-credential-usage__panel" data-ran-booster-credential-usage-panel hidden>
				<?php /* translators: 1: credential name, 2: total number of packages using this credential. */ ?>
				<p class="ran-booster-credential-usage__panel-heading"><strong><?php echo esc_html( sprintf( __( 'Packages using %1$s (%2$d)', 'ran-booster' ), (string) $profile['label'], $usage_total ) ); ?></strong></p>
				<ul class="ran-booster-credential-usage__full-list">
					<?php foreach ( $usage_packages as $package_usage ) { ?>
						<?php if ( is_array( $package_usage ) ) { ?>
							<li><?php $render_credential_package_item( $package_usage ); ?></li>
						<?php } ?>
					<?php } ?>
					<?php if ( 0 < $usage_omitted ) { ?>
						<?php /* translators: %d is the number of additional packages not listed. */ ?>
						<li><?php echo esc_html( sprintf( _n( '%d more package', '%d more packages', $usage_omitted, 'ran-booster' ), $usage_omitted ) ); ?></li>
					<?php } ?>
				</ul>
			</div>
			<?php
		}
		return;
	}

	$usage             = $profile['usage'];
	$usage_template_id = 'ran-booster-delete-credential-usage-' . (string) $profile['profile_index'];
	if ( $profile['configured'] && $provider['capabilities']['credentials'] ) {
		?>
		<form method="post" action="" class="ran-booster-inline-form" data-ran-booster-enhanced-mutation data-ran-booster-credential-validation data-ran-booster-error-target="#ran-booster-credential-validation-error-<?php echo esc_attr( $profile['id'] ); ?>" hx-post="" hx-target="#ran-booster-credential-validation-error-<?php echo esc_attr( $profile['id'] ); ?>" hx-swap="outerHTML" hx-sync="this:drop">
		<?php
		foreach ( $provider_mutation_fields as $name => $value ) {
			?>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>"><?php } ?><input type="hidden" name="ran_booster[action]" value="validate-access-profile"><input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $profile['id'] ); ?>"><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"><?php esc_html_e( 'Validate', 'ran-booster' ); ?></button></form>
		<?php
	}
	if ( ! $profile['editable'] ) {
		?>
		<span class="description"><?php esc_html_e( 'Managed by deployment configuration', 'ran-booster' ); ?></span>
		<?php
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
	?>
	<a href="<?php echo esc_url( add_query_arg( 'replace_credential', $profile['id'], $credentials_url ) . '#ran-booster-credential-editor' ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="access" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-kind="<?php echo esc_attr( $profile['kind'] ); ?>" data-configuration="<?php echo esc_attr( $profile['configuration_json'] ); ?>" data-expires-on="<?php echo esc_attr( $profile['expiry']['manual_expires_on'] ?? '' ); ?>" data-provider-expires-on="<?php echo esc_attr( $profile['provider_expires_on'] ); ?>" data-self-destruct="<?php echo ! empty( $profile['self_destruct'] ) ? '1' : '0'; ?>" data-destroy-on="<?php echo esc_attr( $profile['destroy_on'] ?? '' ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></a>
	<?php if ( $usage['available'] ) { ?>
		<a href="<?php echo esc_url( $delete_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid', false, true ) . ' ran-booster-open-delete-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="<?php echo esc_attr( (string) $usage['total'] ); ?>" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo ! empty( $profile['public_lookup_default'] ) ? '1' : '0'; ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></a>
	<?php } else { ?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) . ' ran-booster-open-delete-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo ! empty( $profile['public_lookup_default'] ) ? '1' : '0'; ?>" aria-haspopup="dialog" aria-controls="ran-booster-delete-access-modal" <?php disabled( true ); ?>><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
	<?php } ?>
	<template id="<?php echo esc_attr( $usage_template_id ); ?>">
		<ul class="ran-booster-delete-credential-package-list">
			<?php foreach ( $usage['packages'] as $package_usage ) { ?>
				<li class="ran-booster-delete-credential-package-list__item">
					<?php if ( null !== $package_usage['edit_url'] ) { ?>
						<a class="ran-booster-delete-credential-package-link" href="<?php echo esc_url( $package_usage['edit_url'] ); ?>"><?php echo esc_html( $package_type_labels[ $package_usage['type'] ] . ': ' . $package_usage['identifier'] ); ?></a>
					<?php } else { ?>
						<span class="ran-booster-delete-credential-package-link ran-booster-delete-credential-package-link--unavailable"><?php echo esc_html( $package_type_labels[ $package_usage['type'] ] . ': ' . $package_usage['identifier'] ); ?><?php echo empty( $package_usage['installed'] ) ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
					<?php } ?>
				</li>
			<?php } ?>
		</ul>
	</template>
	<?php
};
/*
 * Branch repositories a webhook secret may sign for: a link to the
 * repository's Push-to-Deploy card, or plain text when no live repository
 * page can open it.
 *
 * @param list<array{repository: string, url: ?string}> $repositories
 */
$render_push_repositories = static function ( array $repositories ): void {
	?>
	<ul>
		<?php foreach ( $repositories as $push_repository ) { ?>
			<li>
				<?php if ( null === $push_repository['url'] ) { ?>
					<?php echo esc_html( $push_repository['repository'] ); ?>
				<?php } else { ?>
					<a href="<?php echo esc_url( $push_repository['url'] ); ?>"><?php echo esc_html( $push_repository['repository'] ); ?></a>
				<?php } ?>
			</li>
		<?php } ?>
	</ul>
	<?php
};
$render_webhook_cell      = static function ( array $profile, string $column ) use ( $render_push_repositories, $provider, $delete_webhook_interaction_values, $provider_mutation_fields, $credentials_read_only, $file_mods_notice_id ): void {
	if ( 'name' === $column ) {
		?>
		<strong><?php echo esc_html( $profile['label'] ); ?></strong>
		<?php
		return;
	}

	if ( 'scope' === $column ) {
		echo esc_html( $profile['scope_label'] . ' · ' . $profile['target'] );

		return;
	}

	if ( 'usage' === $column ) {
		echo esc_html( $profile['usage_label'] );
		$push_repositories = is_array( $profile['push_repositories'] ?? null ) ? $profile['push_repositories'] : array();
		if ( array() !== $push_repositories ) {
			?>
			<details class="ran-booster-disclosure ran-booster-webhook-secret-repositories">
				<?php /* translators: %d: number of Branch repositories whose pushes the secret may sign. */ ?>
				<summary><?php echo esc_html( sprintf( _n( '%d Branch repository', '%d Branch repositories', count( $push_repositories ), 'ran-booster' ), count( $push_repositories ) ) ); ?></summary>
				<div class="ran-booster-disclosure__body"><?php $render_push_repositories( $push_repositories ); ?></div>
			</details>
			<?php
		}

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

	if ( $credentials_read_only ) {
		if ( empty( $profile['retired'] ) ) {
			?>
			<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></button><?php } ?><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
		<?php
		return;
	}

	if ( empty( $profile['retired'] ) ) {
		?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-scope="<?php echo esc_attr( $profile['scope'] ); ?>" data-target="<?php echo esc_attr( $profile['target'] ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></button><?php } ?><form method="post" action="" class="ran-booster-inline-form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $delete_webhook_interaction_values ); ?>">
	<?php
	foreach ( $provider_mutation_fields as $name => $value ) {
		?>
		<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>"><?php } ?><input type="hidden" name="ran_booster[action]" value="delete-webhook-profile"><input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $profile['id'] ); ?>"><input type="hidden" name="ran_booster[confirmed]" value="0" data-ran-booster-confirm-input><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-confirm="<?php echo esc_attr( $profile['delete_confirmation'] ); ?>" data-confirm-title="<?php echo esc_attr( (string) ( $profile['delete_confirmation_title'] ?? __( 'Delete webhook secret', 'ran-booster' ) ) ); ?>" data-confirm-action="<?php echo esc_attr( (string) ( $profile['delete_confirmation_action'] ?? __( 'Delete', 'ran-booster' ) ) ); ?>" data-confirm-intent="irreversible"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button></form>
	<?php
};
$is_repository_detail   = 'overview' === $provider_view && 'repositories' === $provider_task && '' !== $requested_repository_id;
$provider_is_card       = in_array( $provider_view, \RAN\Admin\AdminRoutes::PROVIDER_MANAGEMENT_VIEWS, true );
$shows_file_mods_notice = $credentials_read_only && ! $is_repository_detail && (
	( 'overview' === $provider_view && ( $has_credential_settings || $has_webhook_settings ) )
	|| ( 'credentials' === $provider_view && $has_credential_settings )
	|| ( 'signing-secrets' === $provider_view && $has_webhook_settings )
);
/*
 * One shared "delivery not ready" notice, printed at the top of every
 * repository integrations sub-panel while the site cannot receive webhook
 * deliveries. Severity: a local, private or non-HTTPS callback URL is an
 * environment condition, so it is info (blue); only a hard failure (database,
 * encrypted credential storage or the managed package inventory unavailable)
 * is a genuine error, so it is warning.
 */
$render_webhook_delivery_notice = static function () use ( $webhook_assistance_provider_capable, $webhook_assistance_site_ready, $webhook_has_hard_failure, $webhook_site_reasons ): void {
	if ( ! $webhook_assistance_provider_capable || $webhook_assistance_site_ready ) {
		return;
	}
	$intent = $webhook_has_hard_failure ? 'warning' : 'info';
	?>
	<div class="notice notice-<?php echo esc_attr( $intent ); ?> inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $intent ); ?>" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $intent ); ?>">
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><strong><?php esc_html_e( 'Push-to-Deploy is not ready.', 'ran-booster' ); ?></strong> <?php echo wp_kses_post( implode( ' ', $webhook_site_reasons ) ); ?></p>
		</div>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( $intent ); ?>
	</div>
	<?php
};

?>

<div id="ran-booster-provider-profile-region" data-ran-booster-admin-mutation-region="provider-profiles">
<?php settings_errors(); ?>
<?php if ( isset( $webhook_rotation_notice ) ) { ?>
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
			<?php if ( 'signing-secrets' === $provider_view && $webhook_can_add && $webhook_at_capacity ) { ?>
				<p id="ran-booster-webhook-capacity-note" class="ran-booster-page-heading__description"><?php echo esc_html( $webhook_capacity_note ); ?></p>
			<?php } ?>
		</div>
		<?php if ( 'credentials' === $provider_view && $has_credential_settings ) { ?>
			<?php if ( $credentials_read_only ) { ?>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></button>
			<?php } else { ?>
				<a href="<?php echo esc_url( $add_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="access"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></a>
			<?php } ?>
		<?php } elseif ( 'signing-secrets' === $provider_view && $webhook_can_add ) { ?>
			<?php if ( $credentials_read_only || $webhook_at_capacity ) { ?>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( trim( ( $credentials_read_only ? $file_mods_notice_id : '' ) . ( $webhook_at_capacity ? ' ran-booster-webhook-capacity-note' : '' ) ) ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></button>
			<?php } else { ?>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></button>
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
		<div class="notice notice-error inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-storage-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><strong><?php esc_html_e( 'Saved credentials are unavailable.', 'ran-booster' ); ?></strong> <a href="<?php echo esc_url( ( function_exists( 'is_network_admin' ) && is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-settings#ran-booster-storage' ); ?>"><?php esc_html_e( 'Review Secure credential storage in Settings', 'ran-booster' ); ?></a></p>
		</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
	<?php } ?>

	<?php if ( $shows_file_mods_notice ) { ?>
		<div id="<?php echo esc_attr( $file_mods_notice_id ); ?>" class="notice notice-info inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-file-mods-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><?php esc_html_e( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' ); ?></p>
		</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
	<?php } ?>

	<?php
	$active_confirm_action = null;
	if ( $is_repository_detail && is_object( $webhook_management ) && method_exists( $webhook_management, 'confirm_remove_action' ) ) {
		$confirm_repository_label = is_array( $selected_repository_row ) && is_string( $selected_repository_row['repository'] ?? null )
			? $selected_repository_row['repository']
			: '';
		$confirm_fallback_url     = is_string( $repository_view_urls['branch'] ?? null ) ? $repository_view_urls['branch'] : $provider_return_url;
		$active_confirm_action    = $webhook_management->confirm_remove_action( $provider['code'], $requested_repository_id, $confirm_repository_label, $confirm_fallback_url );
	} elseif ( isset( $provider_confirm_action ) && is_array( $provider_confirm_action ) ) {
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
			$selected_repo_norm    = strtolower( trim( $selected_repo_locator, " \t\n\r\0\x0B/" ) );
			$selected_repo_owner   = str_contains( $selected_repo_norm, '/' ) ? strtolower( (string) strtok( $selected_repo_norm, '/' ) ) : '';
			$selected_repo_id      = is_string( $selected_repository_row['repository_id'] ?? null ) ? $selected_repository_row['repository_id'] : '';
			$webhook_scope_labels  = array();
			$has_repository_scope  = false;
			foreach ( is_array( $provider['webhook_scopes'] ?? null ) ? $provider['webhook_scopes'] : array() as $scope_meta ) {
				if ( is_array( $scope_meta ) && is_string( $scope_meta['code'] ?? null ) ) {
					$webhook_scope_labels[ $scope_meta['code'] ] = is_string( $scope_meta['label'] ?? null ) ? $scope_meta['label'] : $scope_meta['code'];
					if ( 'repository' === $scope_meta['code'] ) {
						$has_repository_scope = true;
					}
				}
			}
			$applicable_webhook_profiles = array();
			$editable_repository_profile = null;
			$provider_webhook_profiles   = isset( $webhook_profiles ) && is_array( $webhook_profiles ) ? $webhook_profiles : array();
			foreach ( $provider_webhook_profiles as $candidate_profile ) {
				if ( ! is_array( $candidate_profile ) || empty( $candidate_profile['configured'] ) || ! empty( $candidate_profile['retired'] ) ) {
					continue;
				}
				$candidate_id     = is_string( $candidate_profile['id'] ?? null ) ? $candidate_profile['id'] : '';
				$candidate_label  = is_string( $candidate_profile['label'] ?? null ) ? $candidate_profile['label'] : '';
				$candidate_scope  = is_string( $candidate_profile['scope'] ?? null ) ? $candidate_profile['scope'] : '';
				$candidate_target = strtolower( trim( is_string( $candidate_profile['target'] ?? null ) ? $candidate_profile['target'] : '', " \t\n\r\0\x0B/" ) );
				$candidate_auth   = is_string( $candidate_profile['authority_id'] ?? null ) ? $candidate_profile['authority_id'] : '';
				if ( '' === $candidate_id || '' === $candidate_label ) {
					continue;
				}
				$is_repo_match   = 'repository' === $candidate_scope && (
					( '' !== $selected_repo_id && '' !== $candidate_auth && hash_equals( $selected_repo_id, $candidate_auth ) )
					|| ( '' !== $selected_repo_norm && $candidate_target === $selected_repo_norm )
				);
				$is_owner_match  = 'owner' === $candidate_scope && '' !== $selected_repo_owner && $candidate_target === $selected_repo_owner;
				$is_global_match = ! in_array( $candidate_scope, array( 'repository', 'owner' ), true ) && '' === $candidate_target;
				if ( ! $is_repo_match && ! $is_owner_match && ! $is_global_match ) {
					continue;
				}
				$applicable_webhook_profiles[] = array(
					'id'            => $candidate_id,
					'label'         => $candidate_label,
					'scope'         => $candidate_scope,
					'scope_label'   => $webhook_scope_labels[ $candidate_scope ] ?? ucfirst( $candidate_scope ),
					'is_repository' => $is_repo_match,
					'rank'          => $is_repo_match ? 0 : ( $is_owner_match ? 1 : 2 ),
				);
				if ( $is_repo_match && null === $editable_repository_profile && ! empty( $candidate_profile['editable'] ) ) {
					$editable_repository_profile = array(
						'id'    => $candidate_id,
						'label' => $candidate_label,
					);
				}
			}
			usort(
				$applicable_webhook_profiles,
				static fn ( array $left, array $right ): int => $left['rank'] <=> $right['rank']
			);
			$manual_profiles     = array_map(
				static fn ( array $item ): array => array(
					'id'            => $item['id'],
					'label'         => $item['label'],
					'scope'         => $item['scope'],
					'scope_label'   => $item['scope_label'],
					'is_repository' => $item['is_repository'],
				),
				$applicable_webhook_profiles
			);
			$manual_webhooks_url = null;
			if ( null !== $webhook_management && method_exists( $webhook_management, 'repository_webhooks_url' ) ) {
				$manual_webhooks_url = $webhook_management->repository_webhooks_url( $provider['code'], $selected_repo_locator );
			}
			if ( null === $manual_webhooks_url ) {
				$provider_webhook_action = is_array( $selected_repository_row['actions']['core:provider-webhooks'] ?? null )
					? $selected_repository_row['actions']['core:provider-webhooks']
					: null;
				if ( is_array( $provider_webhook_action ) && true === ( $provider_webhook_action['external'] ?? false ) && is_string( $provider_webhook_action['url'] ?? null ) && '' !== $provider_webhook_action['url'] ) {
					$manual_webhooks_url = $provider_webhook_action['url'];
				}
			}
			$manual_save_disabled_reason = '';
			if ( $credentials_read_only ) {
				$manual_save_disabled_reason = __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' );
			} elseif ( $storage_unavailable ) {
				$manual_save_disabled_reason = __( 'Saved credentials are unavailable.', 'ran-booster' );
			} elseif ( null === $editable_repository_profile && $webhook_at_capacity ) {
				$manual_save_disabled_reason = $webhook_capacity_note;
			}
			$can_save_manual_secret = $has_webhook_settings && $has_repository_scope && '' === $manual_save_disabled_reason;
			$manual_setup_html      = '';
			if ( ! empty( $provider['capabilities']['webhooks'] ) ) {
				$manual_interaction_values = wp_json_encode(
					array(
						'ran_booster_interaction[operation]' => 'core:save-webhook-profile',
						'ran_booster_interaction[target]' => \RAN\Admin\ProviderProfileAdminController::TARGET_KEY,
					)
				);
				$manual_setup              = array(
					'provider_code'         => $provider['code'],
					'provider_label'        => $provider['label'],
					'repository'            => $selected_repo_locator,
					'webhooks_url'          => $manual_webhooks_url,
					'payload_url'           => $webhook_endpoint,
					'event'                 => is_array( $webhook_setup ) && is_string( $webhook_setup['event'] ?? null ) ? $webhook_setup['event'] : '',
					'profiles'              => $manual_profiles,
					'selected_profile_id'   => isset( $manual_profiles[0] ) ? $manual_profiles[0]['id'] : '',
					'repository_profile'    => $editable_repository_profile,
					'can_save_secret'       => $can_save_manual_secret,
					'save_disabled_reason'  => $manual_save_disabled_reason,
					'storage_setup_on_save' => isset( $storage_setup_on_save ) && true === $storage_setup_on_save,
					'interaction_values'    => is_string( $manual_interaction_values ) ? $manual_interaction_values : '{}',
					'field_prefix'          => 'ran-booster-manual-webhook',
				);
				ob_start();
				require __DIR__ . '/provider/manual-setup.php';
				$manual_setup_html = (string) ob_get_clean();
			}
			$summary_secret_label = $storage_unavailable
				? __( 'Unavailable', 'ran-booster' )
				: ( isset( $manual_profiles[0] )
					? $manual_profiles[0]['label'] . ' (' . $manual_profiles[0]['scope_label'] . ')'
					: '' );
			$repository_detail_renderer->render(
				$selected_repository_row,
				$provider['label'],
				$activity_url,
				$webhook_assistance_site_ready,
				$webhook_assistance_site_ready ? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::receiver_ready_message() : implode( ' ', $webhook_site_reasons ),
				null !== $webhook_management && $webhook_management->has_management_capability( $provider['code'] )
					? static function () use ( $webhook_management, $provider, $requested_repository_id, $provider_return_url, $repository_view_urls, $has_branch_consumer, $selected_repository_row, $manual_setup_html ): bool|string {
						$return_url = is_string( $repository_view_urls['branch'] ?? null ) ? $repository_view_urls['branch'] : $provider_return_url;
						return $webhook_management->render_repository_webhook_setup(
							$provider['code'],
							$requested_repository_id,
							$return_url,
							$has_branch_consumer,
							(string) ( $selected_repository_row['repository'] ?? '' ),
							$selected_repository_row,
							$manual_setup_html
						) ?? true;
					}
					: null,
				array(
					'webhook_secret_label' => $summary_secret_label,
					'manual_setup_html'    => $manual_setup_html,
					'webhooks_url'         => $manual_webhooks_url,
				)
			);
			?>
		<?php } else { ?>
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
					static function () use ( $credential_row_count, $credentials_url, $add_credential_url, $has_credential_settings, $storage_unavailable, $credentials_read_only, $file_mods_notice_id ): void {
						if ( 0 === $credential_row_count && $has_credential_settings ) {
							if ( $credentials_read_only ) {
								?>
								<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></button>
								<?php
							} else {
								?>
								<a href="<?php echo esc_url( $add_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="access"><?php esc_html_e( 'Add credential', 'ran-booster' ); ?></a>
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

		<?php if ( $has_webhook_settings ) { ?>
			<section class="ran-booster-provider-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-webhook-secrets-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<header class="ran-booster-provider-section__header">
					<h3 id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title"><?php esc_html_e( 'Webhook secrets', 'ran-booster' ); ?></h3>
					<p class="ran-booster-section__description"><?php esc_html_e( 'Webhook secrets verify repository webhook deliveries.', 'ran-booster' ); ?></p>
				</header>
				<div class="ran-booster-provider-section__body">
					<?php
					$status_summary_renderer->render(
						$webhook_summary['tone'],
						$webhook_summary['heading'],
						$webhook_summary['description'],
						static function () use ( $secrets_url, $storage_unavailable, $webhook_row_count, $credentials_read_only, $file_mods_notice_id ): void {
							if ( 0 === $webhook_row_count ) {
								if ( $credentials_read_only ) {
									?>
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></button>
									<?php
								} else {
									?>
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></button>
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
								'status'           => __( 'Status', 'ran-booster' ),
								'repositories'     => __( 'Repositories', 'ran-booster' ),
								'webhook-receiver' => __( 'Webhook receiver', 'ran-booster' ),
							) as $task => $label ) {
								?>
								<li><a class="ran-wp-ui-box-sizing ran-wp-ui-reset-a ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-link is-unstyled ran-booster-provider-task-tab ran-section-navigation__link<?php echo $provider_task === $task ? ' current' : ''; ?>" href="<?php echo esc_url( $task_urls[ $task ] ); ?>" hx-get="<?php echo esc_url( $task_request_urls[ $task ] ); ?>" data-ran-booster-provider-task="<?php echo esc_attr( $task ); ?>" aria-controls="ran-booster-provider-task-panel" <?php echo $provider_task === $task ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a></li>
							<?php } ?>
							</ul>
							<p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress role="status" aria-live="polite" hidden>
								<span class="spinner is-active" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Loading Git provider details…', 'ran-booster' ); ?></span>
							</p>
						</nav>
						<div class="notice notice-error inline ran-booster-provider-task-error ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-task-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
							<p><?php esc_html_e( 'Booster could not load that Git provider view. The current view is unchanged; choose the task again to retry.', 'ran-booster' ); ?></p>
						</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>

						<?php if ( 'status' === $provider_task ) { ?>
							<section id="ran-booster-provider-task-panel" class="ran-booster-provider-task-panel" data-ran-booster-provider-task="status" aria-labelledby="ran-booster-provider-status-heading">
							<div class="ran-booster-provider-task-panel__heading">
								<div>
									<h4 id="ran-booster-provider-status-heading" class="ran-booster-section__title"><?php esc_html_e( 'Status', 'ran-booster' ); ?></h4>
								</div>
							</div>
							<?php
							$release_package_count            = (int) $repository_integration_summary['release_packages'];
							$workflow_review_count            = (int) $repository_integration_summary['release_workflows_needing_review'];
							$branch_repo_count                = is_int( $branch_repository_count ?? null ) ? $branch_repository_count : 0;
							$verified_branch_repo_count       = is_int( $verified_branch_repository_count ?? null ) ? $verified_branch_repository_count : 0;
							$automatic_packages               = is_array( $automatic_branch_packages ?? null ) ? $automatic_branch_packages : array();
							$automatic_packages_omitted_count = is_int( $automatic_branch_packages_omitted ?? null ) ? $automatic_branch_packages_omitted : 0;
							$site_reason_code_list            = is_array( $webhook_site_reason_codes ?? null ) ? $webhook_site_reason_codes : array();
							$secrets_over_limit               = true === ( $webhook_over_limit ?? false );
							?>
							<?php $render_webhook_delivery_notice(); ?>
							<?php if ( ! $repository_inventory_available ) { ?>
								<p><?php esc_html_e( 'Repository inventory is unavailable; shown records may be incomplete.', 'ran-booster' ); ?></p>
							<?php } ?>
							<?php if ( ! empty( $provider['capabilities']['webhooks'] ) ) { ?>
								<?php
								$push_readiness = \RAN\Admin\WebhookManagement\WebhookReadiness::push_readiness_summary(
									$webhook_assistance_provider_capable,
									$webhook_assistance_site_ready,
									$site_reason_code_list,
									$storage_unavailable,
									$ready_webhook_profile_count,
									$secrets_over_limit,
									$branch_repo_count,
									$verified_branch_repo_count
								);
								?>
								<div data-ran-booster-ui-disclosure="provider-push-readiness" data-ran-booster-ui-disclosure-density="compact">
									<details data-ran-booster-ui-disclosure-fallback class="ran-booster-provider-disclosure ran-booster-disclosure ran-booster-push-readiness-disclosure"<?php echo $push_readiness['open'] ? ' open' : ''; ?>>
										<summary>
											<span data-ran-booster-ui-disclosure-heading="h5"><?php echo esc_html( $push_readiness['summary'] ); ?></span>
											<span data-ran-booster-ui-disclosure-meta><?php \RAN\Admin\Component\StatusBadge::print_intent( $push_readiness['badge'], $push_readiness['badge_intent'] ); ?></span>
										</summary>
										<div data-ran-booster-ui-disclosure-content class="ran-booster-provider-disclosure__body ran-booster-disclosure__body">
											<dl class="ran-booster-repository-integration-status ran-booster-summary-grid">
												<div><dt><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></dt><dd>
												<?php
												if ( ! $webhook_assistance_provider_capable ) {
													esc_html_e( 'Readiness not assessed', 'ran-booster' );
												} elseif ( $webhook_assistance_site_ready ) {
													echo esc_html( \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::receiver_ready_message() );
												} else {
													$primary_reason_code    = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::primary_site_reason( $site_reason_code_list );
													$primary_reason_message = null !== $primary_reason_code
														? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::site_reason_message( $primary_reason_code, false )
														: null;
													echo esc_html( $primary_reason_message ?? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::receiver_unavailable_message() );
												}
												?>
												</dd></div>
												<?php if ( ! $storage_unavailable ) { ?>
													<div><dt><?php esc_html_e( 'Webhook secrets', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $secrets_over_limit ? __( 'Deliveries refused: over the secret limit', 'ran-booster' ) : sprintf( /* translators: %d is the number of locally ready signing profiles. */ _n( '%d ready locally', '%d ready locally', $ready_webhook_profile_count, 'ran-booster' ), $ready_webhook_profile_count ) ); ?></dd></div>
												<?php } ?>
												<div><dt><?php esc_html_e( 'Branch repositories', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $push_readiness['verified_label'] ); ?></dd></div>
												<div><dt><?php esc_html_e( 'Packages set to Automatic', 'ran-booster' ); ?></dt><dd>
												<?php if ( array() === $automatic_packages ) { ?>
													<?php esc_html_e( 'None', 'ran-booster' ); ?>
												<?php } else { ?>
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
												<?php } ?>
												</dd></div>
											</dl>
										</div>
									</details>
								</div>
							<?php } ?>
							<?php if ( 0 < $release_package_count || 0 < $workflow_review_count ) { ?>
							<dl class="ran-booster-repository-integration-status ran-booster-summary-grid">
								<?php if ( 0 < $release_package_count ) { ?>
									<div><dt><?php esc_html_e( 'Release packages recorded', 'ran-booster' ); ?></dt><dd>
									<?php
										$release_count_label = sprintf( /* translators: %d is the number of recorded release packages. */ _n( '%d package', '%d packages', $release_package_count, 'ran-booster' ), $release_package_count );
										echo esc_html(
											! $repository_inventory_available || ! empty( $repository_integration_summary['release_totals_incomplete'] )
											? sprintf( /* translators: %s is the lower-bound package count. */ __( 'At least %s; exact totals unavailable.', 'ran-booster' ), $release_count_label )
											: $release_count_label
										);
									?>
										</dd></div>
								<?php } ?>
								<?php if ( 0 < $workflow_review_count ) { ?>
									<div><dt><?php esc_html_e( 'Release workflow observations', 'ran-booster' ); ?></dt><dd><?php echo esc_html( sprintf( /* translators: %d is the number of observations needing review. */ _n( '%d observation shown needs review; coverage may be incomplete.', '%d observations shown need review; coverage may be incomplete.', $workflow_review_count, 'ran-booster' ), $workflow_review_count ) ); ?></dd></div>
								<?php } ?>
							</dl>
							<?php } ?>
							<?php if ( ! empty( $repository_integration_summary['release_workflows_inventory_incomplete'] ) ) { ?>
								<p><?php esc_html_e( 'Release workflow observations are incomplete because some package details are omitted.', 'ran-booster' ); ?></p>
							<?php } ?>
							<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $activity_url ); ?>"><?php esc_html_e( 'View Activity', 'ran-booster' ); ?></a></p>
					</section>
				<?php } elseif ( 'webhook-receiver' === $provider_task ) { ?>
					<section id="ran-booster-provider-task-panel" class="ran-booster-provider-task-panel" data-ran-booster-provider-task="webhook-receiver" aria-labelledby="ran-booster-webhook-instructions-heading">
							<?php if ( empty( $provider['capabilities']['webhooks'] ) ) { ?>
								<h4 id="ran-booster-webhook-instructions-heading" class="ran-booster-section__title"><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></h4>
								<p><?php esc_html_e( 'Webhook receiver guidance is unavailable for this provider.', 'ran-booster' ); ?></p>
							<?php } else { ?>
							<div class="ran-booster-provider-task-panel__heading">
								<div>
									<h4 id="ran-booster-webhook-instructions-heading" class="ran-booster-section__title"><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></h4>
									<p class="ran-booster-section__description"><?php esc_html_e( 'This Git provider uses one shared receiver on this site. Set up and validate each repository from Repositories.', 'ran-booster' ); ?></p>
								</div>
							</div>
								<?php $render_webhook_delivery_notice(); ?>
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
								unset( $receiver_form['repository'], $receiver_form['repository_view'], $receiver_form['panel'] );
								?>
							<section class="ran-booster-settings-section ran-booster-card ran-booster-provider-receiver" data-ran-booster-card="provider" data-ran-booster-receiver-setup><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
								<?php if ( $receiver_tabs ) { ?>
								<div class="ran-booster-provider-receiver__tabs" data-ran-booster-receiver-tabs data-ran-booster-receiver-tabs-label="<?php esc_attr_e( 'Webhook setup', 'ran-booster' ); ?>">
								<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated" data-ran-booster-receiver-panel-label="<?php esc_attr_e( 'Automated setup', 'ran-booster' ); ?>">
									<p class="ran-booster-section__description"><?php esc_html_e( 'Booster can set up a Push-to-Deploy webhook for you. Choose a repository below to get started.', 'ran-booster' ); ?></p>
									<form class="ran-booster-provider-receiver__form" method="get" action="<?php echo esc_url( (string) strtok( $overview_url, '?' ) ); ?>">
										<?php foreach ( $receiver_form as $receiver_field => $receiver_value ) { ?>
											<?php if ( is_scalar( $receiver_value ) ) { ?>
												<input type="hidden" name="<?php echo esc_attr( (string) $receiver_field ); ?>" value="<?php echo esc_attr( (string) $receiver_value ); ?>">
											<?php } ?>
										<?php } ?>
										<input type="hidden" name="panel" value="repositories">
										<input type="hidden" name="repository_view" value="branch">
										<div class="ran-booster-provider-receiver__field">
											<label for="ran-booster-receiver-repository"><?php esc_html_e( 'Repository', 'ran-booster' ); ?></label>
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
							<?php } ?>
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
				$provider_management_table_renderer->render(
					\RAN\Admin\Component\ProviderManagementTableRenderer::ACCESS,
					$credential_list['rows'],
					__( 'No credentials match the current filters.', 'ran-booster' ),
					$render_credential_cell,
					$credential_sort_urls,
					$credential_pagination,
					$credential_result_visibility,
					$render_credential_toolbar
				);
			?>
		<?php } ?>
	<?php } elseif ( 'signing-secrets' === $provider_view ) { ?>
		<?php if ( $has_webhook_settings ) { ?>
			<div id="ran-booster-delete-webhook-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
			<?php
			$render_secret_toolbar = static function () use ( $provider, $provider_list_action_url, $provider_list_state ): void {
				?>
			<form class="ran-booster-provider-list-controls" method="get" action="<?php echo esc_url( $provider_list_action_url ); ?>"><input type="hidden" name="page" value="ran-booster"><input type="hidden" name="tab" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="view" value="signing-secrets"><input type="hidden" name="orderby" value="<?php echo esc_attr( $provider_list_state['orderby'] ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( $provider_list_state['order'] ); ?>"><input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $provider_list_state['per_page'] ); ?>"><div><label class="screen-reader-text" for="ran-booster-secret-scope-filter"><?php esc_html_e( 'Filter by scope', 'ran-booster' ); ?></label><select id="ran-booster-secret-scope-filter" name="scope"><option value=""><?php esc_html_e( 'All scopes', 'ran-booster' ); ?></option>
				<?php
				foreach ( $provider['webhook_scopes'] as $scope ) {
					?>
				<option value="<?php echo esc_attr( $scope['code'] ); ?>" <?php selected( $scope['code'], $provider_list_state['scope'] ); ?>><?php echo esc_html( $scope['label'] ); ?></option><?php } ?></select><label class="screen-reader-text" for="ran-booster-secret-status-filter"><?php esc_html_e( 'Filter by status', 'ran-booster' ); ?></label><select id="ran-booster-secret-status-filter" name="status"><option value=""><?php esc_html_e( 'All statuses', 'ran-booster' ); ?></option><option value="ready" <?php selected( 'ready', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Ready locally', 'ran-booster' ); ?></option><option value="attention" <?php selected( 'attention', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></option></select></div><div><label class="screen-reader-text" for="ran-booster-secret-search"><?php esc_html_e( 'Search webhook secrets', 'ran-booster' ); ?></label><input id="ran-booster-secret-search" type="search" name="s" value="<?php echo esc_attr( $provider_list_state['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search secrets…', 'ran-booster' ); ?>"><button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button></div></form>
				<?php
			};
	?>
			<?php
			$provider_management_table_renderer->render(
				\RAN\Admin\Component\ProviderManagementTableRenderer::WEBHOOK,
				$webhook_list['rows'],
				__( 'No webhook secrets match the current filters.', 'ran-booster' ),
				$render_webhook_cell,
				$webhook_sort_urls,
				$webhook_pagination,
				null,
				$render_secret_toolbar
			);
			?>
		<?php } ?>
	<?php } ?>
<?php if ( $provider_is_card ) { ?>
	</div></div>
<?php } ?>
</section>

<?php
if ( ! $is_repository_detail ) {
	require __DIR__ . '/provider/modals.php';
}
?>
</div>
