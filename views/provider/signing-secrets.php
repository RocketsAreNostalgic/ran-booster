<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Webhook signing secrets table, filters, and restricted/unsupported fallback notices
 * included by views/provider.php.
 *
 * @var bool $credential_authority_held
 * @var bool $credentials_read_only
 * @var string $delete_webhook_interaction_values
 * @var string $file_mods_notice_id
 * @var bool $has_webhook_settings
 * @var array<string, mixed> $provider
 * @var bool $provider_has_webhook_settings
 * @var string $provider_list_action_url
 * @var array<string, mixed> $provider_list_state
 * @var \RAN\Admin\Component\ProviderManagementTableRenderer $provider_management_table_renderer
 * @var callable(array<int|string, mixed>, ?string=): void $render_push_repositories
 * @var callable(string): void $render_repository_locator
 * @var string $secrets_url
 * @var \RAN\Admin\Component\AdminStatusSummaryRenderer $status_summary_renderer
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int} $webhook_list
 * @var array{item_count_label:string,page_label:string,current:int,pages:int,per_page:int,action_url:string,hidden_fields:array<string,scalar>,previous_url:string,next_url:string,page_size:bool} $webhook_pagination
 * @var array<string, string> $webhook_sort_urls
 * @var array{tone: string, status: string, heading: string, description: string} $webhook_summary
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( $has_webhook_settings && ! $credential_authority_held ) {
	\RAN\Admin\Component\AdminNotice::print_text(
		'info',
		__( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' ),
		array(
			'classes'    => array( 'ran-booster-provider__notice' ),
			'attributes' => array( 'data-ran-booster-webhook-secrets-restricted' => true ),
		)
	);
	$status_summary_renderer->render(
		$webhook_summary['tone'],
		$webhook_summary['heading'],
		$webhook_summary['description'],
		static function (): void {
		},
		$webhook_summary['status']
	);
	return;
}

if ( ! $has_webhook_settings ) {
	if ( ! $provider_has_webhook_settings ) {
		$provider_docs_url = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
			. '?page=ran-booster&tab=documentation#ran-booster-push-to-deploy';
		\RAN\Admin\Component\AdminNotice::print(
			'info',
			'<p>' . wp_kses_post(
				sprintf(
					/* translators: 1: Git provider name, 2: opening link tag to Push-to-Deploy documentation, 3: closing link tag. */
					esc_html__( '%1$s does not support webhook secrets in Booster. %2$sRead Push-to-Deploy documentation%3$s.', 'ran-booster' ),
					esc_html( (string) $provider['label'] ),
					'<a href="' . esc_url( $provider_docs_url ) . '">',
					'</a>'
				)
			) . '</p>',
			array(
				'classes'    => array( 'ran-booster-provider__notice' ),
				'attributes' => array( 'data-ran-booster-webhook-settings-unsupported' => true ),
			)
		);
	}
	return;
}

$render_webhook_cell = static function ( array $profile, string $column ) use ( $render_push_repositories, $render_repository_locator, $provider, $secrets_url, $delete_webhook_interaction_values, $credentials_read_only, $credential_authority_held, $file_mods_notice_id ): void {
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
			<?php } else { ?>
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
			<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></button><?php } ?><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' ) ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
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
	<input type="hidden" name="ran_booster[action]" value="delete-webhook-profile"><input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $profile['id'] ); ?>"><input type="hidden" name="ran_booster[confirmed]" value="0" data-ran-booster-confirm-input><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' ) ); ?>" data-confirm="<?php echo esc_attr( $profile['delete_confirmation'] ); ?>" data-confirm-title="<?php echo esc_attr( (string) ( $profile['delete_confirmation_title'] ?? __( 'Delete webhook secret', 'ran-booster' ) ) ); ?>" data-confirm-action="<?php echo esc_attr( (string) ( $profile['delete_confirmation_action'] ?? __( 'Delete', 'ran-booster' ) ) ); ?>" data-confirm-intent="irreversible"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button></form>
	<?php
};

\RAN\Admin\Component\AdminNotice::print(
	'error',
	'<p data-ran-booster-ui-notice-primary></p>',
	array(
		'id'         => 'ran-booster-delete-webhook-profile-error',
		'global'     => true,
		'attributes' => array(
			'data-ran-booster-admin-mutation-error' => true,
			'tabindex'                              => '-1',
			'hidden'                                => true,
		),
	)
);
$render_secret_toolbar  = static function () use ( $provider, $provider_list_action_url, $provider_list_state ): void {
	?>
	<form class="ran-booster-provider-list-controls" method="get" action="<?php echo esc_url( $provider_list_action_url ); ?>"><input type="hidden" name="page" value="ran-booster"><input type="hidden" name="tab" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="view" value="signing-secrets"><input type="hidden" name="orderby" value="<?php echo esc_attr( $provider_list_state['orderby'] ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( $provider_list_state['order'] ); ?>"><input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $provider_list_state['per_page'] ); ?>"><div><label class="screen-reader-text" for="ran-booster-secret-scope-filter"><?php esc_html_e( 'Filter by scope', 'ran-booster' ); ?></label><select id="ran-booster-secret-scope-filter" name="scope"><option value=""><?php esc_html_e( 'All scopes', 'ran-booster' ); ?></option>
		<?php foreach ( $provider['webhook_scopes'] as $scope ) { ?>
		<option value="<?php echo esc_attr( $scope['code'] ); ?>" <?php selected( $scope['code'], $provider_list_state['scope'] ); ?>><?php echo esc_html( $scope['label'] ); ?></option><?php } ?></select><label class="screen-reader-text" for="ran-booster-secret-status-filter"><?php esc_html_e( 'Filter by status', 'ran-booster' ); ?></label><select id="ran-booster-secret-status-filter" name="status"><option value=""><?php esc_html_e( 'All statuses', 'ran-booster' ); ?></option><option value="ready" <?php selected( 'ready', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Ready locally', 'ran-booster' ); ?></option><option value="attention" <?php selected( 'attention', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></option><option value="not_used" <?php selected( 'not_used', $provider_list_state['status'] ); ?>><?php esc_html_e( 'Not used', 'ran-booster' ); ?></option></select></div><div><label class="screen-reader-text" for="ran-booster-secret-search"><?php esc_html_e( 'Search webhook secrets', 'ran-booster' ); ?></label><input id="ran-booster-secret-search" type="search" name="s" value="<?php echo esc_attr( $provider_list_state['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search secrets…', 'ran-booster' ); ?>"><button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button></div></form>
	<?php
};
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
