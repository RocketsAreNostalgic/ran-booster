<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * PackagePagePresenter projection passed through Dashboard::render().
 *
 * @var list<array<string, mixed>> $package_providers
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var list<\RAN\Plugin|\RAN\Theme> $packages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$package_providers_by_code       = array_column( $package_providers, null, 'code' );
$provider_restore_args           = isset( $provider_restore_args ) && is_array( $provider_restore_args ) ? $provider_restore_args : array();
$package_activity_payload        = isset( $package_activity ) && is_array( $package_activity ) ? $package_activity : array();
$package_activity_unavailable    = true === ( $package_activity_payload['unavailable'] ?? false );
$package_activity                = isset( $package_activity_payload['items'] ) && is_array( $package_activity_payload['items'] )
	? $package_activity_payload['items']
	: array();
$package_extension_rows          = isset( $package_extension_rows ) && is_array( $package_extension_rows )
	? $package_extension_rows
	: array();
$package_extension_actions       = isset( $package_extension_actions ) && is_array( $package_extension_actions )
	? $package_extension_actions
	: array();
$package_list_state              = isset( $package_list_state ) && is_array( $package_list_state )
	? array_merge(
		array(
			'search'    => '',
			'provider'  => '',
			'source'    => '',
			'policy'    => '',
			'attention' => '',
		),
		$package_list_state
	)
	: array(
		'search'    => '',
		'provider'  => '',
		'source'    => '',
		'policy'    => '',
		'attention' => '',
	);
$package_attention_enabled       = true === ( $package_attention_enabled ?? false );
$package_paused                  = isset( $package_paused ) && is_array( $package_paused ) ? $package_paused : array();
$package_awaiting_first_push_ids = isset( $package_awaiting_first_push ) && is_array( $package_awaiting_first_push ) ? $package_awaiting_first_push : array();
$package_working_copies          = isset( $package_working_copies ) && is_array( $package_working_copies ) ? $package_working_copies : array();
$package_settings_linked         = current_user_can( 'manage_options' );
$status_link_tags                = static fn ( string $url ): array => $package_settings_linked ? array( '<a href="' . esc_url( $url ) . '">', '</a>' ) : array( '', '' );
$package_list_total              = isset( $package_list_total ) && is_int( $package_list_total )
	? max( count( $packages ), $package_list_total )
	: count( $packages );
$package_provider_options        = isset( $package_provider_options ) && is_array( $package_provider_options )
	? $package_provider_options
	: array();
$extension_action_renderer       = new \RAN\Admin\Component\AdminActionRenderer();
$package_admin_url               = $package_view->get_admin_url();
$activity_detail_base_url        = add_query_arg(
	array(
		'page'  => 'ran-booster',
		'tab'   => 'troubleshooting',
		'panel' => 'activity',
	),
	$package_admin_url
);
// Activity filters by package through `activity_package`, a JSON triple of provider, type and identity; the older subject keys are ignored with a notice.
$package_activity_url     = static fn ( string $provider, string $type, string $identifier ): string => $activity_detail_base_url . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( $provider, $type, $identifier ) ) );
$activity_state_labels    = array(
	'queued'          => __( 'Queued', 'ran-booster' ),
	'running'         => __( 'Running', 'ran-booster' ),
	'succeeded'       => __( 'Succeeded', 'ran-booster' ),
	'failed'          => __( 'Failed', 'ran-booster' ),
	'skipped'         => __( 'Skipped', 'ran-booster' ),
	'needs_attention' => __( 'Needs attention', 'ran-booster' ),
);
$activity_badge_variants  = array(
	'queued'          => 'pending',
	'running'         => 'pending',
	'succeeded'       => 'ok',
	'failed'          => 'error',
	'skipped'         => 'neutral',
	'needs_attention' => 'error',
);
$bulk_form_id             = 'ran-booster-' . $package_view->get_type() . '-bulk-form';
$bulk_action_id           = 'ran-booster-' . $package_view->get_type() . '-bulk-action';
$bulk_select_all_id       = 'ran-booster-' . $package_view->get_type() . '-select-all';
$bulk_type_label          = strtolower( $package_view->get_plural_label() );
$bulk_type_singular       = strtolower( $package_view->get_singular_label() );
$is_plugin_list           = 'plugin' === $package_view->get_type();
$install_another_url      = add_query_arg( array( 'page' => $package_view->get_create_page_slug() ) + array_map( 'rawurlencode', $package_return_args ?? array() ), $package_admin_url );
$clear_filters_url        = add_query_arg( 'page', $package_view->get_page_slug(), $package_admin_url );
$has_package_list_filters = array() !== array_filter(
	$package_list_state,
	static fn ( mixed $value ): bool => is_string( $value ) && '' !== $value
);
$filtered_package_count   = count( $packages );
$package_list_count_label = $has_package_list_filters
	? sprintf(
		/* translators: 1: filtered item count, 2: total item count. */
		_n( '%1$d of %2$d item', '%1$d of %2$d items', $package_list_total, 'ran-booster' ),
		$filtered_package_count,
		$package_list_total
	)
	: sprintf(
		/* translators: %d: item count. */
		_n( '%d item', '%d items', $package_list_total, 'ran-booster' ),
		$package_list_total
	);
$policy_labels = array(
	\RAN\Deployment\DeploymentPolicy::DISABLED->value  => __( 'Disabled', 'ran-booster' ),
	\RAN\Deployment\DeploymentPolicy::MANUAL->value    => __( 'Manual', 'ran-booster' ),
	\RAN\Deployment\DeploymentPolicy::AUTOMATIC->value => __( 'Automatic', 'ran-booster' ),
);

$package_show_empty_state = count( $packages ) < 1 && $package_list_total < 1 && empty( $package_list_unavailable );
$unavailable_packages     = isset( $unavailable_packages ) && is_array( $unavailable_packages ) ? $unavailable_packages : array();
$can_manage_unavailable   = current_user_can( 'update_' . $package_view->get_type() . 's' );

?><header class="ran-booster-action-row ran-booster-provider-management__header ran-booster-package-heading-row">
	<h2 class="wp-heading-inline ran-booster-package-heading ran-booster-page-heading__title"><?php echo esc_html( sprintf( /* translators: %s: Managed package type plural label, such as Plugins or Themes. */ __( 'Managed %s', 'ran-booster' ), $package_view->get_plural_label() ) ); ?></h2>
	<?php if ( $package_list_total > 0 ) { ?>
		<a class="page-title-action" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
	<?php } ?>
</header>

<div class="ran-booster-package-intro">
	<p class="ran-booster-page-heading__description">
		<?php esc_html_e( 'Review package health, deploy saved branches and hand published releases to WordPress. Manual deployments run only when an administrator requests one.', 'ran-booster' ); ?>
	</p>

	<?php require dirname( __DIR__ ) . '/notices.php'; ?>
	<?php if ( ! empty( $package_list_unavailable ) ) { ?>
		<p class="description"><?php esc_html_e( 'Booster could not safely identify the affected management record. Review Troubleshooting before making management changes.', 'ran-booster' ); ?>
			<a href="
			<?php
			echo esc_url(
				add_query_arg(
					array(
						'page' => 'ran-booster',
						'tab'  => 'troubleshooting',
					),
					$package_admin_url
				)
			);
			?>
						"><?php esc_html_e( 'Open Troubleshooting', 'ran-booster' ); ?></a>
		</p>
	<?php } ?>
</div>

<?php if ( array() !== $unavailable_packages ) { ?>
	<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning ran-booster-unavailable-packages" data-ran-booster-unavailable-packages data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" role="region" aria-labelledby="ran-booster-unavailable-packages-heading">
		<h3 id="ran-booster-unavailable-packages-heading" class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">
			<?php echo esc_html( $is_plugin_list ? __( 'Unavailable managed plugins', 'ran-booster' ) : __( 'Unavailable managed themes', 'ran-booster' ) ); ?>
		</h3>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p>
				<?php
				echo esc_html(
					$is_plugin_list
						? __( 'These managed plugins are missing or too damaged for WordPress to load. Review each plugin to stop managing it.', 'ran-booster' )
						: __( 'These managed themes are missing or too damaged for WordPress to load. Review each theme to stop managing it.', 'ran-booster' )
				);
				?>
			</p>
			<ul class="ran-booster-unavailable-packages__list">
				<?php foreach ( $unavailable_packages as $unavailable_record ) { ?>
					<?php
					if ( ! is_array( $unavailable_record ) || ! is_string( $unavailable_record['identifier'] ?? null ) || '' === $unavailable_record['identifier'] ) {
						continue;
					}
					$unavailable_identifier = $unavailable_record['identifier'];
					$unavailable_slug       = \RAN\UpdaterSupport\V1\PackageDirectory::installed_slug( $package_view->get_type(), $unavailable_identifier );
					$unavailable_slug       = '' !== $unavailable_slug ? $unavailable_slug : $unavailable_identifier;
					$unavailable_provider   = is_string( $unavailable_record['provider'] ?? null ) ? $unavailable_record['provider'] : '';
					$unavailable_repository = is_string( $unavailable_record['repository'] ?? null ) ? $unavailable_record['repository'] : '';
					$unavailable_source     = is_string( $unavailable_record['source'] ?? null ) ? $unavailable_record['source'] : '';
					$unavailable_parts      = array();
					if ( '' !== $unavailable_provider ) {
						$unavailable_provider_row = $package_providers_by_code[ $unavailable_provider ] ?? null;
						$unavailable_parts[]      = is_array( $unavailable_provider_row ) && is_string( $unavailable_provider_row['label'] ?? null )
							? $unavailable_provider_row['label']
							: $unavailable_provider;
					}
					if ( '' !== $unavailable_repository ) {
						$unavailable_parts[] = $unavailable_repository;
					}
					if ( \RAN\PackageSource::RELEASE_ASSET->value === $unavailable_source ) {
						$unavailable_parts[] = __( 'Releases', 'ran-booster' );
					} elseif ( \RAN\PackageSource::BRANCH->value === $unavailable_source ) {
						$unavailable_parts[] = __( 'Branch', 'ran-booster' );
					}
					$unavailable_review_url = add_query_arg(
						array(
							'page'    => $package_view->get_page_slug(),
							'package' => $unavailable_identifier,
						) + array_map( 'rawurlencode', $package_return_args ?? array() ),
						$package_admin_url
					);
					?>
					<li class="ran-booster-unavailable-packages__item">
						<div class="ran-booster-unavailable-packages__meta">
							<strong class="ran-booster-unavailable-packages__slug"><code><?php echo esc_html( $unavailable_slug ); ?></code></strong>
							<?php if ( $unavailable_identifier !== $unavailable_slug ) { ?>
								<span class="ran-booster-unavailable-packages__identifier"><code><?php echo esc_html( $unavailable_identifier ); ?></code></span>
							<?php } ?>
							<?php if ( array() !== $unavailable_parts ) { ?>
								<span class="ran-booster-unavailable-packages__details"><?php echo esc_html( implode( ' · ', $unavailable_parts ) ); ?></span>
							<?php } ?>
						</div>
						<?php if ( $can_manage_unavailable ) { ?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $unavailable_review_url ); ?>"><?php esc_html_e( 'Review & stop managing', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $unavailable_slug ); ?></span></a>
						<?php } ?>
					</li>
				<?php } ?>
			</ul>
		</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
	</div>
<?php } ?>

<div id="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-collection" class="ran-booster-card ran-booster-package-collection" data-ran-booster-card="<?php echo esc_attr( $package_view->get_type() . 's' ); ?>"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">

<?php if ( $package_list_total > 0 ) { ?>
	<div class="ran-booster-package-collection__toolbar">
	<div class="ran-booster-package-list-controls">
		<form class="ran-booster-package-list-filters" method="get" action="<?php echo esc_url( $package_admin_url ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( $package_view->get_page_slug() ); ?>">
			<?php if ( '' !== $package_list_state['search'] ) { ?>
				<input type="hidden" name="s" value="<?php echo esc_attr( $package_list_state['search'] ); ?>">
			<?php } ?>
			<label class="screen-reader-text" for="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-provider-filter"><?php esc_html_e( 'Filter by Git provider', 'ran-booster' ); ?></label>
			<select id="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-provider-filter" name="provider">
				<option value=""><?php esc_html_e( 'All Git providers', 'ran-booster' ); ?></option>
				<?php foreach ( $package_provider_options as $provider_option ) { ?>
					<option value="<?php echo esc_attr( $provider_option['code'] ); ?>" <?php selected( $provider_option['code'], $package_list_state['provider'] ); ?>><?php echo esc_html( $provider_option['label'] ); ?></option>
				<?php } ?>
			</select>
			<label class="screen-reader-text" for="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-source-filter"><?php esc_html_e( 'Filter by update source', 'ran-booster' ); ?></label>
			<select id="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-source-filter" name="source">
				<option value=""><?php esc_html_e( 'All update sources', 'ran-booster' ); ?></option>
				<option value="branch" <?php selected( 'branch', $package_list_state['source'] ); ?>><?php esc_html_e( 'Branch', 'ran-booster' ); ?></option>
				<option value="release_asset" <?php selected( 'release_asset', $package_list_state['source'] ); ?>><?php esc_html_e( 'Releases', 'ran-booster' ); ?></option>
			</select>
			<label class="screen-reader-text" for="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-policy-filter"><?php esc_html_e( 'Filter by updates', 'ran-booster' ); ?></label>
			<select id="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-policy-filter" name="policy">
				<option value=""><?php esc_html_e( 'All updates', 'ran-booster' ); ?></option>
				<option value="automatic" <?php selected( 'automatic', $package_list_state['policy'] ); ?>><?php esc_html_e( 'Automatic', 'ran-booster' ); ?></option>
				<option value="manual" <?php selected( 'manual', $package_list_state['policy'] ); ?>><?php esc_html_e( 'Manual', 'ran-booster' ); ?></option>
				<option value="disabled" <?php selected( 'disabled', $package_list_state['policy'] ); ?>><?php esc_html_e( 'Disabled', 'ran-booster' ); ?></option>
			</select>
			<label class="screen-reader-text" for="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-attention-filter"><?php esc_html_e( 'Filter by status', 'ran-booster' ); ?></label>
			<select id="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-attention-filter" name="attention">
				<option value=""><?php esc_html_e( 'All statuses', 'ran-booster' ); ?></option>
				<option value="failed" <?php selected( 'failed', $package_list_state['attention'] ); ?><?php disabled( ! $package_attention_enabled ); ?>><?php esc_html_e( 'Update failed', 'ran-booster' ); ?></option>
				<option value="paused" <?php selected( 'paused', $package_list_state['attention'] ); ?>><?php esc_html_e( 'Paused', 'ran-booster' ); ?></option>
			</select>
			<button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Filter', 'ran-booster' ); ?></button>
			<?php if ( $has_package_list_filters ) { ?>
				<a class="ran-booster-package-list-filters__clear" href="<?php echo esc_url( $clear_filters_url ); ?>"><?php esc_html_e( 'Clear filters', 'ran-booster' ); ?></a>
			<?php } ?>
		</form>

		<form class="ran-booster-package-list-search search-form" method="get" action="<?php echo esc_url( $package_admin_url ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( $package_view->get_page_slug() ); ?>">
			<?php foreach ( array( 'provider', 'source', 'policy', 'attention' ) as $filter_key ) { ?>
				<?php if ( '' !== $package_list_state[ $filter_key ] ) { ?>
					<input type="hidden" name="<?php echo esc_attr( $filter_key ); ?>" value="<?php echo esc_attr( $package_list_state[ $filter_key ] ); ?>">
				<?php } ?>
			<?php } ?>
			<p class="search-box">
				<?php $package_search_label = sprintf( /* translators: %s is plugins or themes. */ __( 'Search managed %s', 'ran-booster' ), strtolower( $package_view->get_plural_label() ) ); ?>
				<label class="screen-reader-text" for="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-search"><?php echo esc_html( $package_search_label ); ?></label>
				<input id="ran-booster-<?php echo esc_attr( $package_view->get_type() ); ?>-search" class="wp-filter-search" type="search" name="s" value="<?php echo esc_attr( $package_list_state['search'] ); ?>" placeholder="<?php echo esc_attr( $package_search_label ); ?>">
				<button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button>
			</p>
		</form>
	</div>
<?php } ?>

<?php if ( $package_list_total > 0 ) { ?>
	<div class="tablenav top ran-booster-package-toolbar">
		<?php if ( count( $packages ) > 0 ) { ?>
		<form
			id="<?php echo esc_attr( $bulk_form_id ); ?>"
			class="alignleft actions bulkactions ran-booster-bulk-actions hide-if-no-js"
			action=""
			method="POST"
			data-ran-booster-package-mutation
			data-ran-booster-bulk-form
			data-package-type-label="<?php echo esc_attr( $bulk_type_label ); ?>"
			data-package-type-singular="<?php echo esc_attr( $bulk_type_singular ); ?>"
			data-reinstall-confirm-singular="<?php esc_attr_e( 'Reinstall the selected branch and overwrite local changes?', 'ran-booster' ); ?>"
			data-reinstall-confirm-plural="<?php esc_attr_e( 'Reinstall {count} selected branches and overwrite local changes?', 'ran-booster' ); ?>"
		>
			<?php \RAN\Admin\Component\NonceField::print( $package_view->get_action( 'bulk' ) ); ?>
			<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'bulk' ) ); ?>">
			<label class="screen-reader-text" for="<?php echo esc_attr( $bulk_action_id ); ?>"><?php esc_html_e( 'Select bulk action', 'ran-booster' ); ?></label>
			<select id="<?php echo esc_attr( $bulk_action_id ); ?>" name="ran_booster[bulk_action]" required>
				<option value=""><?php esc_html_e( 'Bulk actions', 'ran-booster' ); ?></option>
				<option value="queue-update"><?php esc_html_e( 'Reinstall selected branches', 'ran-booster' ); ?></option>
				<option value="policy-manual"><?php esc_html_e( 'Set updates: Manual', 'ran-booster' ); ?></option>
				<option value="policy-disabled"><?php esc_html_e( 'Set updates: Disabled', 'ran-booster' ); ?></option>
				<option value="policy-automatic"><?php esc_html_e( 'Set updates: Automatic', 'ran-booster' ); ?></option>
				<?php if ( $is_plugin_list ) { ?>
					<option value="activate-plugins"><?php esc_html_e( 'Enable in WordPress', 'ran-booster' ); ?></option>
					<option value="deactivate-plugins"><?php esc_html_e( 'Disable in WordPress', 'ran-booster' ); ?></option>
				<?php } ?>
			</select>
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', true ) . ' action' ); ?>" data-ran-booster-bulk-apply data-ran-booster-busy-label="<?php echo esc_attr( __( 'Applying…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Applying the bulk action. This can take a few seconds.', 'ran-booster' ) ); ?>" disabled><?php esc_html_e( 'Apply', 'ran-booster' ); ?></button>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			<span class="ran-booster-bulk-actions__status" aria-live="polite" data-ran-booster-selection-status><?php echo esc_html( sprintf( /* translators: %s is plugins or themes. */ __( '0 %s selected', 'ran-booster' ), $bulk_type_label ) ); ?></span>
		</form>
		<?php } ?>
		<div class="tablenav-pages one-page">
			<span class="displaying-num"><?php echo esc_html( $package_list_count_label ); ?></span>
		</div>
		<br class="clear">
	</div>
	</div>
<?php } ?>

<?php if ( $package_show_empty_state ) { ?>
	<div class="ran-booster-package-empty-state">
		<h3><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Add your first %s', 'ran-booster' ), $package_view->get_type() ) ); ?></h3>
		<p><?php echo esc_html( sprintf( /* translators: %s is plugins or themes. */ __( 'No %s are managed by RAN Booster yet.', 'ran-booster' ), strtolower( $package_view->get_plural_label() ) ) ); ?></p>
		<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Add your first %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
	</div>
<?php } else { ?>
<div class="ran-booster-data-table-wrap ran-booster-package-table-wrap">
<table class="wp-list-table widefat plugins ran-booster-package-table" data-package-type="<?php echo esc_attr( $package_view->get_type() ); ?>">
	<caption class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: Managed package type plural label, such as Plugins or Themes. */ __( 'Managed %s', 'ran-booster' ), $package_view->get_plural_label() ) ); ?></caption>
	<thead>
	<tr>
		<th scope="col" class="manage-column column-cb check-column hide-if-no-js">
			<?php if ( count( $packages ) > 0 ) { ?>
				<input id="<?php echo esc_attr( $bulk_select_all_id ); ?>" type="checkbox" data-ran-booster-select-all>
				<label class="screen-reader-text" for="<?php echo esc_attr( $bulk_select_all_id ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugins or themes. */ __( 'Select all %s', 'ran-booster' ), $bulk_type_label ) ); ?></label>
			<?php } else { ?>
				<span class="screen-reader-text"><?php esc_html_e( 'Selection', 'ran-booster' ); ?></span>
			<?php } ?>
		</th>
		<th scope="col" class="manage-column column-primary ran-booster-package-table__package-header"><?php echo esc_html( $package_view->get_singular_label() ); ?></th>
		<th scope="col" class="manage-column ran-booster-package-table__deploy-info-header"><?php esc_html_e( 'Management', 'ran-booster' ); ?></th>
		<th scope="col" class="manage-column ran-booster-package-table__actions-header"><?php esc_html_e( 'Actions', 'ran-booster' ); ?></th>
	</tr>
	</thead>

	<tbody id="the-list">
		<?php if ( count( $packages ) < 1 ) { ?>
			<tr>
				<?php if ( ! empty( $package_list_unavailable ) ) { ?>
					<td colspan="4"><?php esc_html_e( 'Package settings could not be loaded. Review the notice above.', 'ran-booster' ); ?></td>
				<?php } elseif ( $package_list_total > 0 ) { ?>
					<td class="hide-if-no-js"></td>
					<td colspan="3">
						<?php echo esc_html( sprintf( /* translators: %s is plugins or themes. */ __( 'No managed %s match the current filters.', 'ran-booster' ), strtolower( $package_view->get_plural_label() ) ) ); ?>
					</td>
				<?php } ?>
			</tr>
		<?php } ?>
		<?php $package_row_number = 0; ?>
		<?php foreach ( $packages as $package ) { ?>
			<?php
			++$package_row_number;
			$provider_code                  = (string) ( $package->get_provider_code() ?? '' );
			$package_provider               = $package_providers_by_code[ $provider_code ] ?? null;
			$provider_unavailable           = null === $package_provider;
			$deployment_policy              = $package->get_deployment_policy();
			$policy_disabled                = \RAN\Deployment\DeploymentPolicy::DISABLED === $deployment_policy;
			$package_identifier             = (string) $package->get_identifier();
			$release_managed                = \RAN\PackageSource::RELEASE_ASSET === $package->get_source();
			$package_extension_row          = isset( $package_extension_rows[ $package_identifier ] ) && is_array( $package_extension_rows[ $package_identifier ] )
				? $package_extension_rows[ $package_identifier ]
				: array();
			$package_is_paused              = in_array( $package->get_identifier(), $package_paused, true );
			$package_is_awaiting_first_push = in_array( $package_identifier, $package_awaiting_first_push_ids, true );
			$package_push_setup_url         = $package_is_awaiting_first_push
				? \RAN\Admin\PackagePagePresenter::push_to_deploy_url(
					$package_admin_url,
					$provider_code,
					(string) ( $package->get_provider_repository_id() ?? '' ),
					! $provider_unavailable
				)
				: null;
			$package_actions                = isset( $package_extension_actions[ $package_identifier ] ) && is_array( $package_extension_actions[ $package_identifier ] )
				? $package_extension_actions[ $package_identifier ]
				: array();
			$word_press_plugin_active       = $is_plugin_list && is_plugin_active( $package_identifier );
			$package_activity_summary       = isset( $package_activity[ $package_identifier ] ) && is_array( $package_activity[ $package_identifier ] )
				? $package_activity[ $package_identifier ]
				: array();
			$check_summary                  = is_array( $package_activity_summary['check'] ?? null ) ? $package_activity_summary['check'] : null;
			$latest_check                   = is_array( $check_summary['latest'] ?? null ) ? $check_summary['latest'] : null;
			$observed_check                 = is_array( $check_summary['observation'] ?? null ) ? $check_summary['observation'] : null;
			$earlier_check                  = is_array( $check_summary['earlier'] ?? null ) ? $check_summary['earlier'] : null;
			$latest_attempt                 = $package_activity_summary['latest'] ?? null;
			$last_successful_attempt        = $package_activity_summary['last_successful'] ?? null;
			$latest_activity                = $latest_attempt instanceof \RAN\Deployment\DeploymentAttempt ? $latest_attempt->safe_data() : null;
			$last_successful_activity       = $last_successful_attempt instanceof \RAN\Deployment\DeploymentAttempt ? $last_successful_attempt->safe_data() : null;
			$latest_activity_state          = is_array( $latest_activity ) && is_string( $latest_activity['state'] ?? null )
				? \RAN\Admin\DeploymentOutcomeMessage::display_state( $latest_activity['state'], is_string( $latest_activity['outcome_code'] ?? null ) ? $latest_activity['outcome_code'] : null )
				: '';
			$latest_activity_id             = is_array( $latest_activity ) && is_int( $latest_activity['id'] ?? null )
				? $latest_activity['id']
				: 0;
			$latest_activity_reference      = is_array( $latest_activity ) && is_string( $latest_activity['correlation_id'] ?? null )
				? $latest_activity['correlation_id']
				: '';
			$last_successful_at             = is_array( $last_successful_activity ) && is_string( $last_successful_activity['finished_at'] ?? null )
				? $last_successful_activity['finished_at']
				: '';
			$installed_version              = $package->get_version();
			$credential_profiles            = is_array( $package_provider['credential_profiles'] ?? null ) ? $package_provider['credential_profiles'] : array();
			$credentials_by_id              = array_column( $credential_profiles, null, 'id' );
			$stored_credential_id           = $package->get_credential_id();
			$effective_credential_id        = '' !== $stored_credential_id
				? $stored_credential_id
				: (string) ( $package_provider['default_credential_id'] ?? '' );
			$configured_credential          = $credentials_by_id[ $effective_credential_id ] ?? null;
			$credential_available           = ! $package->get_private() || is_array( $configured_credential );
			$provider_can_deploy            = ! $provider_unavailable && true === $package_provider['deploy'];
			$deployment_available           = $provider_can_deploy && $credential_available;
			$update_can_run                 = $deployment_available && ! $policy_disabled;
			$update_in_progress             = ! $release_managed && in_array( $latest_activity_state, array( 'queued', 'running' ), true );
			$update_needs_attention         = ! $release_managed
				&& $latest_attempt instanceof \RAN\Deployment\DeploymentAttempt
				&& $latest_attempt->requires_operator_resolution();
			$idle_update_label              = __( 'Reinstall', 'ran-booster' );
			$reinstall_disabled             = ! $update_can_run || $update_in_progress || $update_needs_attention;
			// The reason the button gives if it is disabled with no reinstall in progress.
			$settled_reason = match ( true ) {
				$provider_unavailable   => __( 'Restore the Git provider before reinstalling.', 'ran-booster' ),
				! $provider_can_deploy  => __( 'This Git provider cannot deploy packages.', 'ran-booster' ),
				! $credential_available => __( 'Restore the repository credential before reinstalling.', 'ran-booster' ),
				$policy_disabled        => __( 'Set Updates to Manual or Automatic before reinstalling.', 'ran-booster' ),
				default                 => __( 'Review the prior deployment in Activity before reinstalling.', 'ran-booster' ),
			};
			$reinstall_reason = match ( true ) {
				$release_managed || ! $reinstall_disabled => '',
				$update_in_progress                       => __( 'A reinstall is already in progress.', 'ran-booster' ),
				default                                   => $settled_reason,
			};
			$provider_label = ! $provider_unavailable ? (string) $package_provider['label'] : $provider_code;
			$source_label   = $release_managed
				? __( 'Releases', 'ran-booster' )
				: sprintf(
					/* translators: %s is the repository branch name. */
					__( 'Branch: %s', 'ran-booster' ),
					$package->get_branch()
				);
			$access_label = __( 'Public repository', 'ran-booster' );
			if ( $package->get_private() ) {
				if ( $provider_unavailable ) {
					$access_label = __( 'Private; Git provider unavailable', 'ran-booster' );
				} elseif ( is_array( $configured_credential ) ) {
					$access_label = sprintf(
						/* translators: %s is the saved credential label. */
						__( 'Private via %s', 'ran-booster' ),
						(string) $configured_credential['label']
					);
				} else {
					$access_label = __( 'Private; credential missing', 'ran-booster' );
				}
			}
			$prominent_status          = null;
			$prominent_status_activity = false;
			if ( $provider_unavailable ) {
				$prominent_status = array(
					'label' => __( 'Git provider unavailable', 'ran-booster' ),
					'tone'  => 'error',
				);
			} elseif ( ! $provider_can_deploy ) {
				$prominent_status = array(
					'label' => __( 'Integration unavailable', 'ran-booster' ),
					'tone'  => 'error',
				);
			} elseif ( ! $credential_available ) {
				$prominent_status = array(
					'label' => __( 'Credential unavailable', 'ran-booster' ),
					'tone'  => 'error',
				);
			} elseif ( ! $release_managed
				&& ! $policy_disabled
				&& ( in_array( $latest_activity_state, array( 'queued', 'running', 'failed' ), true ) || $update_needs_attention )
			) {
				$prominent_status          = array(
					'label' => $activity_state_labels[ $latest_activity_state ] ?? $latest_activity_state,
					'tone'  => $activity_badge_variants[ $latest_activity_state ] ?? 'error',
				);
				$prominent_status_activity = true;
			} else {
				foreach ( $package_extension_row['badges'] ?? array() as $extension_badge ) {
					if ( is_array( $extension_badge )
						&& is_string( $extension_badge['label'] ?? null )
						&& is_string( $extension_badge['tone'] ?? null )
					) {
						$prominent_status = $extension_badge;
						break;
					}
				}
			}
			$edit_url               = add_query_arg(
				array(
					'page'    => $package_view->get_page_slug(),
					'package' => $package->get_identifier(),
				) + array_map( 'rawurlencode', $package_return_args ?? array() ),
				$package_admin_url
			);
			$automation_state_label = match ( $deployment_policy ) {
				\RAN\Deployment\DeploymentPolicy::AUTOMATIC => __( 'Automatic', 'ran-booster' ),
				\RAN\Deployment\DeploymentPolicy::DISABLED => __( 'Disabled', 'ran-booster' ),
				default => __( 'Manual', 'ran-booster' ),
			};
			$automation_state_intent = match ( $deployment_policy ) {
				\RAN\Deployment\DeploymentPolicy::AUTOMATIC => 'stable',
				\RAN\Deployment\DeploymentPolicy::DISABLED => 'none',
				default => 'informational',
			};
			$management_line = $release_managed
				? __( 'Releases', 'ran-booster' )
				: sprintf(
					/* translators: %s is the repository branch name. */
					__( 'Branch · %s', 'ran-booster' ),
					'' !== $package->get_branch() ? $package->get_branch() : __( 'repository default', 'ran-booster' )
				);
			$status_line_html = false;
			// The one paused sentence; the status line uses it, and a polled run the pause refused shows it in place of the status line.
			$paused_status_line = $package_is_paused
				? sprintf(
					/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'Updates are paused by a %1$ssite setting%2$s.', 'ran-booster' ),
					$package_settings_linked ? '<a href="' . esc_url( admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-' . ( $release_managed ? 'prerelease_sources' : 'branch_sources' ) ) ) . '">' : '',
					$package_settings_linked ? '</a>' : ''
				)
				: '';
			if ( $provider_unavailable ) {
				// The link goes to where the provider is restored: the GitHub provider page while its selection needs a decision, otherwise Extensions, which lists a first-party provider that is not installed or not active. It uses the presenter's admin base, which is the network admin on multisite.
				[ $link_open, $link_close ] = $status_link_tags( add_query_arg( $provider_restore_args[ $provider_code ] ?? array( 'page' => 'ran-booster-extensions' ), $package_admin_url ) );
				$status_line                = sprintf(
					/* translators: 1: opening link tag to where the provider is restored, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'The saved Git provider is unavailable. %1$sRestore it%2$s before deploying this package.', 'ran-booster' ),
					$link_open,
					$link_close
				);
				$status_line_html = true;
			} elseif ( ! $credential_available ) {
				[ $link_open, $link_close ] = $status_link_tags(
					add_query_arg(
						array(
							'page' => 'ran-booster',
							'tab'  => $provider_code,
							'view' => 'credentials',
						),
						$package_admin_url
					)
				);
				$status_line                = sprintf(
					/* translators: 1: opening link tag to the provider's credentials, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'The saved repository %1$scredential%2$s is unavailable; this private repository cannot be updated.', 'ran-booster' ),
					$link_open,
					$link_close
				);
				$status_line_html = true;
			} elseif ( $package_is_paused
				&& ! ( $prominent_status_activity && ( $update_needs_attention || 'failed' === $latest_activity_state ) )
				&& ! in_array( 'error', array_column( array_filter( (array) ( $package_extension_row['badges'] ?? array() ), 'is_array' ), 'tone' ), true )
			) {
				// A failed or review-needed deployment, or a release failure, keeps its own guidance.
				$status_line      = $paused_status_line;
				$status_line_html = true;
			} elseif ( '' !== ( $package_extension_row['status'] ?? '' ) ) {
				$status_line = (string) $package_extension_row['status'];
				// A release failure sentence is linked whole to the package page's open Advanced settings, where its explanation sits; informational status stays plain.
				if ( in_array( 'error', array_column( array_filter( (array) ( $package_extension_row['badges'] ?? array() ), 'is_array' ), 'tone' ), true ) && $package_settings_linked ) {
					$status_line      = '<a href="' . esc_url( add_query_arg( 'ran_booster_open_advanced', '1', $edit_url ) . '#ran-booster-advanced-source-settings' ) . '">' . esc_html( $status_line ) . '</a>';
					$status_line_html = true;
				}
			} elseif ( $policy_disabled ) {
				$status_line = __( 'Booster will not overwrite this package or respond to repository pushes.', 'ran-booster' );
			} elseif ( $release_managed ) {
				$status_line = \RAN\Deployment\DeploymentPolicy::AUTOMATIC === $deployment_policy
					? __( 'WordPress controls when validated published releases are installed.', 'ran-booster' )
					: __( 'Installed package is current. Release checks run only when requested.', 'ran-booster' );
			} elseif ( $update_needs_attention ) {
				[ $link_open, $link_close ] = $status_link_tags(
					$latest_activity_id > 0 && '' !== $latest_activity_reference
						? $activity_detail_base_url . '&attempt=' . rawurlencode( (string) $latest_activity_id ) . '&reference=' . rawurlencode( $latest_activity_reference )
						: $package_activity_url( $provider_code, $package_view->get_type(), $package_identifier )
				);
				$status_line                = sprintf(
					/* translators: 1: opening link tag to the deployment's Activity record, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'A prior branch deployment is awaiting operator review. It is not running. Open %1$sdeployment activity%2$s and record the review before retrying.', 'ran-booster' ),
					$link_open,
					$link_close
				);
				$status_line_html = true;
			} elseif ( 'failed' === $latest_activity_state ) {
				[ $link_open, $link_close ] = $status_link_tags( $package_activity_url( $provider_code, $package_view->get_type(), $package_identifier ) );
				$status_line                = sprintf(
					/* translators: 1: opening link tag to this package's Activity, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'The latest branch deployment failed. Open %1$sdeployment activity%2$s for details before retrying.', 'ran-booster' ),
					$link_open,
					$link_close
				);
				$status_line_html = true;
			} elseif ( \RAN\Deployment\DeploymentPolicy::AUTOMATIC === $deployment_policy ) {
				$status_line = __( 'Signed repository pushes deploy automatically. Review setup if pushes are not arriving.', 'ran-booster' );
			} else {
				$status_line = __( 'Ready.', 'ran-booster' );
			}
			$details_label = $release_managed
				? __( 'Release details', 'ran-booster' )
				: ( $policy_disabled ? __( 'Package details', 'ran-booster' ) : __( 'Deployment activity', 'ran-booster' ) );
			?>
		<tr
			class="ran-booster-package-row ran-booster-package-row--primary<?php echo $word_press_plugin_active ? ' ran-booster-package-row--wordpress-active' : ''; ?>"
			data-package-source="<?php echo esc_attr( $package->get_source()->value ); ?>"
			<?php if ( ! $release_managed ) { ?>
				data-ran-booster-package-progress
				data-attempt-id="<?php echo esc_attr( (string) $latest_activity_id ); ?>"
				data-attempt-reference="<?php echo esc_attr( $latest_activity_reference ); ?>"
				data-attempt-state="<?php echo esc_attr( $latest_activity_state ); ?>"
			<?php } ?>
		>
			<th scope="row" rowspan="2" class="check-column hide-if-no-js">
				<?php $package_checkbox_id = 'ran-booster-select-' . $package_view->get_type() . '-' . $package_row_number; ?>
				<input id="<?php echo esc_attr( $package_checkbox_id ); ?>" type="checkbox" name="ran_booster[identifiers][]" value="<?php echo esc_attr( $package_identifier ); ?>" form="<?php echo esc_attr( $bulk_form_id ); ?>" data-ran-booster-package-checkbox data-ran-booster-branch-reinstall-eligible="<?php echo esc_attr( ( ! $release_managed && ! $update_needs_attention ) ? '1' : '0' ); ?>">
				<input type="hidden" name="ran_booster[adoption_tokens][<?php echo esc_attr( hash( 'sha256', $package_identifier ) ); ?>]" value="<?php echo esc_attr( \RAN\AdoptionIdentity::of( $package ) ?? '' ); ?>" form="<?php echo esc_attr( $bulk_form_id ); ?>">
				<label class="screen-reader-text" for="<?php echo esc_attr( $package_checkbox_id ); ?>"><?php echo esc_html( sprintf( /* translators: %s is a package name. */ __( 'Select %s', 'ran-booster' ), $package->name ) ); ?></label>
			</th>
			<td class="column-primary ran-booster-package-row__identity">
				<h3 class="ran-booster-package-row__title">
					<span class="ran-booster-package-row__name"><?php echo esc_html( $package->name ); ?></span>
					<span class="ran-booster-package-row__repo"><?php echo esc_html( (string) $package->repository ); ?></span>
				</h3>
				<div class="ran-booster-package-row__states">
					<?php if ( $is_plugin_list ) { ?>
						<p class="ran-booster-package-row__state ran-booster-package-row__wordpress-state">
							<span class="ran-booster-package-row__state-label"><?php esc_html_e( 'WordPress', 'ran-booster' ); ?></span>
							<?php \RAN\Admin\Component\StatusBadge::print_intent( $word_press_plugin_active ? __( 'Enabled', 'ran-booster' ) : __( 'Disabled', 'ran-booster' ), $word_press_plugin_active ? 'stable' : 'none' ); ?>
						</p>
					<?php } ?>
					<p class="ran-booster-package-row__state ran-booster-package-row__update-state">
						<span class="ran-booster-package-row__state-label"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></span>
						<?php \RAN\Admin\Component\StatusBadge::print_intent( $automation_state_label, $automation_state_intent ); ?>
						<?php if ( $package_is_awaiting_first_push ) { ?>
							<?php if ( null !== $package_push_setup_url ) { ?>
								<a class="ran-booster-package-row__push-state" href="<?php echo esc_url( $package_push_setup_url ); ?>"><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></a>
							<?php } else { ?>
								<span class="ran-booster-package-row__push-state"><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></span>
							<?php } ?>
						<?php } ?>
						<?php if ( $package_is_paused ) { ?>
							<?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Paused', 'ran-booster' ), 'warning' ); ?>
						<?php } ?>
						<?php if ( in_array( $package->get_identifier(), $package_working_copies, true ) ) { ?>
							<?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Working copy', 'ran-booster' ), 'warning' ); ?>
						<?php } ?>
					</p>
				</div>
			</td>
			<td class="ran-booster-package-row__summary">
				<?php if ( is_array( $prominent_status ) ) { ?>
					<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $prominent_status['label'], \RAN\Admin\Component\StatusBadge::intent_for( (string) $prominent_status['tone'] ), $prominent_status_activity ? array( 'data-ran-booster-activity-badge' => '' ) : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
				<?php } elseif ( ! $release_managed ) { ?>
					<?php
					\RAN\Admin\Component\StatusBadge::print_intent(
						'',
						'none',
						array(
							'data-ran-booster-activity-badge' => '',
							'hidden' => '1',
						)
					);
					?>
				<?php } ?>
				<p class="ran-booster-package-row__management"><?php echo esc_html( $management_line ); ?></p>
				<p class="ran-booster-package-row__status-line"><?php echo $status_line_html ? wp_kses_post( $status_line ) : esc_html( $status_line ); ?></p>
				<?php if ( ! $release_managed && '' !== $paused_status_line ) { ?>
					<p class="ran-booster-package-row__status-line" data-ran-booster-paused-status hidden><?php echo wp_kses_post( $paused_status_line ); ?></p>
				<?php } ?>
			</td>
			<td class="ran-booster-package-row__actions">
				<div class="ran-booster-package-row__action-group">
					<?php if ( $release_managed ) { ?>
						<?php $extension_action_renderer->render( $package_actions, true ); ?>
					<?php } else { ?>
						<form action="" method="POST" class="ran-booster-package-row__update-form" data-ran-booster-package-mutation>
							<?php \RAN\Admin\Component\NonceField::print( $package_view->get_action( 'update' ) ); ?>
							<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'update' ) ); ?>">
							<input type="hidden" name="ran_booster[repository]" value="<?php echo esc_attr( (string) $package->repository ); ?>">
							<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo esc_attr( (string) $package->get_identifier() ); ?>">
							<?php require __DIR__ . '/expected-package.php'; ?>
							<?php $reinstall_reason_id = 'ran-booster-reinstall-reason-' . $package_row_number; ?>
							<span class="ran-booster-reason-tooltip"<?php echo $reinstall_disabled && '' !== $reinstall_reason ? ' data-ran-booster-reason-tooltip' : ''; ?>>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' button-update-package' . ( $update_in_progress ? ' ran-booster-update-is-active' : '' ) ); ?>" <?php disabled( $reinstall_disabled ); ?> aria-disabled="<?php echo $reinstall_disabled ? 'true' : 'false'; ?>"<?php echo $reinstall_disabled && '' !== $reinstall_reason ? ' title="' . esc_attr( $reinstall_reason ) . '" aria-describedby="' . esc_attr( $reinstall_reason_id ) . '"' : ''; ?> data-ran-booster-update-button data-idle-label="<?php echo esc_attr( $idle_update_label ); ?>" data-update-can-run="<?php echo esc_attr( $update_can_run ? '1' : '0' ); ?>" data-reinstall-confirm-message="<?php esc_attr_e( 'Reinstall from the saved branch and overwrite local changes?', 'ran-booster' ); ?>"<?php echo $update_in_progress ? ' aria-busy="true" data-ran-booster-settled-reason="' . esc_attr( $settled_reason ) . '"' : ''; ?>>
									<span data-ran-booster-update-label><?php esc_html_e( 'Reinstall', 'ran-booster' ); ?></span>
								</button>
								<span id="<?php echo esc_attr( $reinstall_reason_id ); ?>" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden><?php echo esc_html( $reinstall_reason ); ?></span>
							</span>
							<span class="screen-reader-text" aria-live="polite" data-ran-booster-update-message></span>
						</form>
					<?php } ?>
					<a href="<?php echo esc_url( $edit_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>"><?php esc_html_e( 'Edit settings', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $package->name ); ?></span></a>
					<?php if ( ! $release_managed ) { ?>
						<?php $extension_action_renderer->render( $package_actions ); ?>
					<?php } ?>
				</div>
			</td>
		</tr>
		<tr class="ran-booster-package-row ran-booster-package-row--details<?php echo $word_press_plugin_active ? ' ran-booster-package-row--wordpress-active' : ''; ?>">
			<td colspan="3" class="ran-booster-package-row__details">
				<div data-ran-booster-ui-disclosure="package-details" data-ran-booster-ui-disclosure-density="compact">
				<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure">
					<summary><?php echo esc_html( $details_label ); ?></summary>
					<div data-ran-booster-ui-disclosure-content class="ran-booster-disclosure__body">
					<dl class="ran-booster-package-row__details-grid<?php echo $release_managed ? '' : ' ran-booster-package-row__details-grid--branch'; ?>">
						<div>
							<dt><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( $provider_label ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Version', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( '' !== $installed_version ? $installed_version : __( 'Not available', 'ran-booster' ) ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Access', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( $access_label ); ?></dd>
						</div>

						<?php if ( null !== $check_summary ) { ?>
							<div>
								<dt><?php esc_html_e( 'Last recorded check', 'ran-booster' ); ?></dt>
								<dd>
									<?php if ( ! $check_summary['available'] ) { ?>
										<?php esc_html_e( 'Temporarily unavailable', 'ran-booster' ); ?>
									<?php } elseif ( null !== $latest_check ) { ?>
										<?php echo esc_html( (string) ( $latest_check['sort_at'] ?? '' ) ); ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $latest_check['status'] ?? '' ), (string) ( $latest_check['reason'] ?? '' ), (string) ( $latest_check['message'] ?? '' ) ) ); ?>
									<?php } elseif ( null !== $earlier_check ) { ?>
										<?php echo esc_html( (string) ( $earlier_check['sort_at'] ?? '' ) ); ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $earlier_check['status'] ?? '' ), (string) ( $earlier_check['reason'] ?? '' ), (string) ( $earlier_check['message'] ?? '' ) ) ); ?>
										(<?php esc_html_e( 'before the latest settings change', 'ran-booster' ); ?>)
									<?php } else { ?>
										<?php esc_html_e( 'No check recorded', 'ran-booster' ); ?>
									<?php } ?>
									<a href="
									<?php
									echo esc_url( $package_activity_url( $provider_code, $package_view->get_type(), $package_identifier ) );
									?>
												"><?php esc_html_e( 'View activity', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $package->name ); ?></span></a>
								</dd>
							</div>
							<?php if ( null !== $observed_check && ( $observed_check['id'] ?? null ) !== ( $latest_check['id'] ?? null ) ) { ?>
								<div><dt><?php esc_html_e( 'Last established result', 'ran-booster' ); ?></dt><dd><?php echo esc_html( (string) ( $observed_check['sort_at'] ?? '' ) . ' — ' . \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $observed_check['status'] ?? '' ), (string) ( $observed_check['reason'] ?? '' ), (string) ( $observed_check['message'] ?? '' ) ) ); ?></dd></div>
							<?php } ?>
							<?php
							$past_source  = $observed_check ?? ( is_array( $check_summary['earlier_observation'] ?? null ) ? $check_summary['earlier_observation'] : null );
							$past_release = $policy_disabled && $release_managed && null !== $past_source ? \RAN\Admin\PastReleaseObservation::from_record( $past_source, $installed_version ) : null;
							?>
							<?php if ( null !== $past_release ) { ?>
								<div>
									<dt><?php esc_html_e( 'Last observed newer release', 'ran-booster' ); ?></dt>
									<dd>
										<?php
										/* translators: 1: release version, 2: date and time the release was observed. */
										echo esc_html( sprintf( __( '%1$s, seen %2$s. Not an available update.', 'ran-booster' ), $past_release['version'], $past_release['at'] ) );
										?>
									</dd>
								</div>
							<?php } ?>
						<?php } ?>
						<?php if ( ! $release_managed ) { ?>
							<div>
								<dt><?php esc_html_e( 'Last activity', 'ran-booster' ); ?></dt>
								<dd class="ran-booster-package-row__activity-summary">
									<?php if ( $package_activity_unavailable ) { ?>
										<?php esc_html_e( 'Temporarily unavailable', 'ran-booster' ); ?>
									<?php } elseif ( is_array( $latest_activity ) ) { ?>
										<?php $active_detail_url = $activity_detail_base_url . '&attempt=' . rawurlencode( (string) $latest_activity['id'] ) . '&reference=' . rawurlencode( (string) $latest_activity['correlation_id'] ); ?>
										<?php
										\RAN\Admin\Component\StatusBadge::print_intent(
											(string) ( $activity_state_labels[ $latest_activity_state ] ?? $latest_activity_state ),
											\RAN\Admin\Component\StatusBadge::intent_for( $activity_badge_variants[ $latest_activity_state ] ?? 'neutral' ),
											array(
												'data-ran-booster-activity-state' => '',
												'class' => 'ran-booster-deployment-state ran-booster-deployment-state--' . $latest_activity_state,
											)
										);
										?>
										<a href="<?php echo esc_url( $active_detail_url ); ?>"><?php esc_html_e( 'View details', 'ran-booster' ); ?></a>
									<?php } else { ?>
										<?php esc_html_e( 'No activity recorded', 'ran-booster' ); ?>
									<?php } ?>
								</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Last succeeded', 'ran-booster' ); ?></dt>
								<dd><?php echo esc_html( '' !== $last_successful_at ? $last_successful_at : __( 'Not recorded', 'ran-booster' ) ); ?></dd>
							</div>
						<?php } ?>
					</dl>
					</div>
				</details></div>
			</td>
		</tr>
		<?php } ?>
	</tbody>
</table>
</div>
<?php } ?>
</div></div></div>
