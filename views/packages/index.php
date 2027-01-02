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
$conflicted_providers            = isset( $conflicted_providers ) && is_array( $conflicted_providers ) ? $conflicted_providers : array();
$package_activity_payload        = isset( $package_activity ) && is_array( $package_activity ) ? $package_activity : array();
$package_activity_unavailable    = true === ( $package_activity_payload['unavailable'] ?? false );
$package_activity                = isset( $package_activity_payload['items'] ) && is_array( $package_activity_payload['items'] )
	? $package_activity_payload['items']
	: array();
$package_branch_check_evidence   = isset( $package_branch_check_evidence ) && is_array( $package_branch_check_evidence )
	? $package_branch_check_evidence
	: array();
$package_extension_rows          = isset( $package_extension_rows ) && is_array( $package_extension_rows )
	? $package_extension_rows
	: array();
$package_extension_actions       = isset( $package_extension_actions ) && is_array( $package_extension_actions )
	? $package_extension_actions
	: array();
$projected_package_rows          = isset( $package_rows ) && is_array( $package_rows )
	? $package_rows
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
$package_list_total              = isset( $package_list_total ) && is_int( $package_list_total )
	? max( count( $packages ), $package_list_total )
	: count( $packages );
$package_provider_options        = isset( $package_provider_options ) && is_array( $package_provider_options )
	? $package_provider_options
	: array();
$extension_action_renderer       = new \RAN\Admin\Component\AdminActionRenderer();
$package_admin_url               = $package_view->get_admin_url();
$bulk_form_id                    = 'ran-booster-' . $package_view->get_type() . '-bulk-form';
$bulk_action_id                  = 'ran-booster-' . $package_view->get_type() . '-bulk-action';
$bulk_select_all_id              = 'ran-booster-' . $package_view->get_type() . '-select-all';
$bulk_type_label                 = strtolower( $package_view->get_plural_label() );
$bulk_type_singular              = strtolower( $package_view->get_singular_label() );
$is_plugin_list                  = 'plugin' === $package_view->get_type();
$active_theme_state              = $is_plugin_list ? null : \RAN\Admin\PackagePagePresenter::active_theme_state();
$install_another_url             = add_query_arg( array( 'page' => $package_view->get_create_page_slug() ) + array_map( 'rawurlencode', $package_return_args ?? array() ), $package_admin_url );
$clear_filters_url               = add_query_arg( 'page', $package_view->get_page_slug(), $package_admin_url );
$has_package_list_filters        = array() !== array_filter(
	$package_list_state,
	static fn ( mixed $value ): bool => is_string( $value ) && '' !== $value
);
$filtered_package_count          = count( $packages );
$package_list_count_label        = $has_package_list_filters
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

$package_show_empty_state = count( $packages ) < 1 && $package_list_total < 1 && empty( $package_list_unavailable );
$unavailable_packages     = isset( $unavailable_packages ) && is_array( $unavailable_packages ) ? $unavailable_packages : array();
$can_manage_unavailable   = current_user_can( 'update_' . $package_view->get_type() . 's' );

$package_actions_html = $package_list_total > 0
	? '<a class="' . esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ) . '" href="' . esc_url( $install_another_url ) . '">' . esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Install another %s', 'ran-booster' ), $package_view->get_type() ) ) . '</a>'
	: '';

ob_start();
require dirname( __DIR__ ) . '/notices.php';
if ( ! empty( $package_list_unavailable ) ) {
	$troubleshooting_url = $package_settings_linked ? $package_admin_url . '?page=ran-booster&tab=troubleshooting' : '';
	echo '<p class="description">' . wp_kses( sprintf( /* translators: 1: opening link tag to Troubleshooting, or empty string; 2: closing link tag, or empty string. */ esc_html__( 'Booster could not safely identify the affected management record. Review %1$sTroubleshooting%2$s before making management changes.', 'ran-booster' ), '' !== $troubleshooting_url ? '<a href="' . esc_url( $troubleshooting_url ) . '">' : '', '' !== $troubleshooting_url ? '</a>' : '' ), array( 'a' => array( 'href' => true ) ) ) . '</p>';
}
$package_intro_html = trim( (string) ob_get_clean() );

?>
<section class="ran-booster-page-shell ran-booster-packages" aria-labelledby="ran-booster-packages-heading">
	<?php \RAN\Admin\Component\PageHeader::print( $is_plugin_list ? 'blocks' : 'site-frame', sprintf( /* translators: %s: Managed package type plural label, such as Plugins or Themes. */ __( 'Managed %s', 'ran-booster' ), $package_view->get_plural_label() ), 'ran-booster-packages-heading', __( 'Review package health, deploy saved branches and hand published releases to WordPress.', 'ran-booster' ), actions_html: $package_actions_html, heading_classes: array( 'ran-booster-package-heading' ) ); ?>

<?php if ( '' !== $package_intro_html ) { ?>
<div class="ran-booster-package-intro">
	<?php echo $package_intro_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output buffered from views/notices.php and escaped link markup above. ?>
</div>
<?php } ?>

<?php if ( array() !== $unavailable_packages ) { ?>
	<?php ob_start(); ?>
			<p>
				<?php
				echo esc_html(
					$is_plugin_list
						? __( 'WordPress can’t load these plugins because their files are missing or damaged.', 'ran-booster' )
						: __( 'WordPress can’t load these themes because their files are missing or damaged.', 'ran-booster' )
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
					$unavailable_name       = is_string( $unavailable_record['name'] ?? null ) ? trim( $unavailable_record['name'] ) : '';
					$unavailable_label      = '' !== $unavailable_name ? $unavailable_name : $unavailable_identifier;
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
							'package' => rawurlencode( $unavailable_identifier ),
						) + array_map( 'rawurlencode', $package_return_args ?? array() ),
						$package_admin_url
					);
					?>
					<li class="ran-booster-unavailable-packages__item">
						<div class="ran-booster-unavailable-packages__meta">
							<strong class="ran-booster-unavailable-packages__name"><?php echo '' !== $unavailable_name ? esc_html( $unavailable_name ) : '<code>' . esc_html( $unavailable_identifier ) . '</code>'; ?></strong>
							<?php if ( array() !== $unavailable_parts ) { ?>
								<span class="ran-booster-unavailable-packages__details">
									<?php foreach ( $unavailable_parts as $unavailable_part_index => $unavailable_part ) { ?>
										<?php if ( $unavailable_part_index > 0 ) { ?>
											<span aria-hidden="true"> · </span>
										<?php } ?>
										<span><?php echo esc_html( $unavailable_part ); ?></span>
									<?php } ?>
								</span>
							<?php } ?>
						</div>
						<?php if ( $can_manage_unavailable ) { ?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( true, true ) ); ?>" href="<?php echo esc_url( $unavailable_review_url ); ?>"><?php esc_html_e( 'Review', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $unavailable_label ); ?></span></a>
						<?php } ?>
					</li>
				<?php } ?>
			</ul>
	<?php
	\RAN\Admin\Component\AdminNotice::print(
		'warning',
		(string) ob_get_clean(),
		array(
			'title'      => $is_plugin_list ? __( 'Unavailable managed plugins', 'ran-booster' ) : __( 'Unavailable managed themes', 'ran-booster' ),
			'title_tag'  => 'h3',
			'title_id'   => 'ran-booster-unavailable-packages-heading',
			'classes'    => array( 'ran-booster-unavailable-packages' ),
			'attributes' => array(
				'data-ran-booster-unavailable-packages' => true,
				'role'                                  => 'region',
				'aria-labelledby'                       => 'ran-booster-unavailable-packages-heading',
			),
		)
	);
	?>
<?php } ?>

<?php \RAN\Admin\Component\AdminCard::open( $package_view->get_type() . 's', id: 'ran-booster-' . $package_view->get_type() . '-collection', classes: array( 'ran-booster-package-collection' ) ); ?>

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
				<option value="disabled" <?php selected( 'disabled', $package_list_state['policy'] ); ?>><?php echo esc_html( _x( 'Disabled', 'updates policy', 'ran-booster' ) ); ?></option>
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
			data-ran-booster-enhanced-mutation
			data-ran-booster-error-target="#ran-booster-package-mutation-error"
			hx-post=""
			hx-target="#wpbody-content"
			hx-select="#wpbody-content"
			hx-swap="outerHTML show:none"
			hx-sync="this:drop"
			data-ran-booster-bulk-form
			data-package-type-label="<?php echo esc_attr( $bulk_type_label ); ?>"
			data-package-type-singular="<?php echo esc_attr( $bulk_type_singular ); ?>"
			data-reinstall-confirm-title="<?php esc_attr_e( 'Reinstall selected branches?', 'ran-booster' ); ?>"
			data-reinstall-confirm-action="<?php esc_attr_e( 'Reinstall', 'ran-booster' ); ?>"
			data-reinstall-confirm-singular="<?php esc_attr_e( 'Reinstall the selected branch and overwrite local changes?', 'ran-booster' ); ?>"
			data-reinstall-confirm-plural="<?php /* translators: {count}: Number of selected branch packages. */ esc_attr_e( 'Reinstall {count} selected branches and overwrite local changes?', 'ran-booster' ); ?>"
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
					<option value="activate-plugins"><?php esc_html_e( 'Activate in WordPress', 'ran-booster' ); ?></option>
					<option value="deactivate-plugins"><?php esc_html_e( 'Deactivate in WordPress', 'ran-booster' ); ?></option>
				<?php } ?>
			</select>
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) . ' action' ); ?>" data-ran-booster-bulk-apply data-ran-booster-busy-label="<?php echo esc_attr( __( 'Applying…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Applying the bulk action. This can take a few seconds.', 'ran-booster' ) ); ?>" disabled><?php esc_html_e( 'Apply', 'ran-booster' ); ?></button>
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
		<p><?php echo esc_html( sprintf( /* translators: %s is plugins or themes. */ __( 'No %s are managed by Booster yet.', 'ran-booster' ), strtolower( $package_view->get_plural_label() ) ) ); ?></p>
		<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $install_another_url ); ?>"><?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Add your first %s', 'ran-booster' ), $package_view->get_type() ) ); ?></a>
	</div>
<?php } else { ?>
<div class="ran-booster-data-table-wrap ran-booster-package-table-wrap" role="region" tabindex="0" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: Managed package type plural label, such as Plugins or Themes. */ __( 'Managed %s', 'ran-booster' ), $package_view->get_plural_label() ) ); ?>">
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
			$package_identifier        = (string) $package->get_identifier();
			$provider_code             = (string) ( $package->get_provider_code() ?? '' );
			$row                       = isset( $projected_package_rows[ $package_identifier ] ) && is_array( $projected_package_rows[ $package_identifier ] )
				? $projected_package_rows[ $package_identifier ]
				: \RAN\Admin\PackageStatusProjection::list_row(
					$package,
					$package_view,
					$package_providers_by_code[ $provider_code ] ?? null,
					$provider_restore_args,
					isset( $package_activity[ $package_identifier ] ) && is_array( $package_activity[ $package_identifier ] ) ? $package_activity[ $package_identifier ] : array(),
					isset( $package_extension_rows[ $package_identifier ] ) && is_array( $package_extension_rows[ $package_identifier ] ) ? $package_extension_rows[ $package_identifier ] : array(),
					isset( $package_extension_actions[ $package_identifier ] ) && is_array( $package_extension_actions[ $package_identifier ] ) ? $package_extension_actions[ $package_identifier ] : array(),
					in_array( $package->get_identifier(), $package_paused, true ),
					in_array( $package_identifier, $package_awaiting_first_push_ids, true ),
					in_array( $package->get_identifier(), $package_working_copies, true ),
					isset( $package_branch_check_evidence[ $package_identifier ] ) && is_array( $package_branch_check_evidence[ $package_identifier ] ) ? $package_branch_check_evidence[ $package_identifier ] : null,
					$active_theme_state,
					isset( $package_return_args ) && is_array( $package_return_args ) ? $package_return_args : array(),
					$package_settings_linked,
					in_array( $provider_code, $conflicted_providers, true )
				);
			$word_press_package_active = true === ( $row['wordpress_active'] ?? false );
			$release_managed           = true === ( $row['release_managed'] ?? false );
			$prominent_status          = is_array( $row['prominent_status'] ?? null ) ? $row['prominent_status'] : null;
			$prominent_status_activity = true === ( $row['prominent_status_activity'] ?? false );
			$check_summary             = is_array( $row['check_summary'] ?? null ) ? $row['check_summary'] : null;
			$latest_check              = is_array( $check_summary['latest'] ?? null ) ? $check_summary['latest'] : null;
			$observed_check            = is_array( $check_summary['observation'] ?? null ) ? $check_summary['observation'] : null;
			$earlier_check             = is_array( $check_summary['earlier'] ?? null ) ? $check_summary['earlier'] : null;
			$branch_check              = is_array( $row['branch_check'] ?? null ) ? $row['branch_check'] : null;
			$past_release              = is_array( $row['past_release'] ?? null ) ? $row['past_release'] : null;
			$automation_state_label    = (string) $row['automation_label'];
			$automation_state_intent   = (string) $row['automation_intent'];
			$reinstall_reason_id       = 'ran-booster-reinstall-reason-' . $package_row_number;
			$idle_update_label         = __( 'Reinstall', 'ran-booster' );
			$row_provider_extension    = isset( $provider_extensions )
				&& is_array( $provider_extensions )
				&& '' !== $provider_code
				&& ( $provider_extensions[ $provider_code ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
				? $provider_extensions[ $provider_code ]
				: null;
			$row_source_icon           = $release_managed
				? ( 'prerelease' === ( $row['release_channel'] ?? null ) ? 'beaker' : 'tag' )
				: 'git-branch';
			$row_attempt_id            = ! $release_managed ? (string) $row['latest_activity_id'] : '';
			$row_attempt_ref           = ! $release_managed ? (string) $row['latest_activity_reference'] : '';
			$row_attempt_state         = ! $release_managed ? (string) $row['latest_activity_state'] : '';
			$row_can_poll              = ! $release_managed
				&& in_array( $row_attempt_state, array( 'queued', 'running' ), true )
				&& 1 === preg_match( '/^[1-9][0-9]*$/', $row_attempt_id )
				&& 1 === preg_match( '/^[a-f0-9]{32}$/', $row_attempt_ref )
				&& $package_settings_linked
				&& $can_manage_unavailable;
			?>
		<tr
			class="ran-booster-package-row ran-booster-package-row--primary<?php echo $word_press_package_active ? ' ran-booster-package-row--wordpress-active' : ''; ?>"
			data-package-source="<?php echo esc_attr( $package->get_source()->value ); ?>"
			<?php if ( ! $release_managed ) { ?>
				data-ran-booster-package-progress
				data-attempt-id="<?php echo esc_attr( $row_attempt_id ); ?>"
				data-attempt-reference="<?php echo esc_attr( $row_attempt_ref ); ?>"
				data-attempt-state="<?php echo esc_attr( $row_attempt_state ); ?>"
			<?php } ?>
		>
			<th scope="row" rowspan="2" class="check-column hide-if-no-js">
				<?php $package_checkbox_id = 'ran-booster-select-' . $package_view->get_type() . '-' . $package_row_number; ?>
				<input id="<?php echo esc_attr( $package_checkbox_id ); ?>" type="checkbox" name="ran_booster[identifiers][]" value="<?php echo htmlspecialchars( $package_identifier, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>" form="<?php echo esc_attr( $bulk_form_id ); ?>" data-ran-booster-package-checkbox data-ran-booster-branch-reinstall-eligible="<?php echo esc_attr( ( ! $release_managed && ! $row['reinstall_needs_attention'] && ! $row['working_copy'] ) ? '1' : '0' ); ?>">
				<input type="hidden" name="ran_booster[adoption_tokens][<?php echo esc_attr( hash( 'sha256', $package_identifier ) ); ?>]" value="<?php echo esc_attr( \RAN\AdoptionIdentity::of( $package ) ?? '' ); ?>" form="<?php echo esc_attr( $bulk_form_id ); ?>">
				<label class="screen-reader-text" for="<?php echo esc_attr( $package_checkbox_id ); ?>"><?php echo esc_html( sprintf( /* translators: %s is a package name. */ __( 'Select %s', 'ran-booster' ), $package->get_display_name() ) ); ?></label>
			</th>
			<td class="column-primary ran-booster-package-row__identity">
				<h3 class="ran-booster-package-row__title">
					<span class="ran-booster-package-row__name"><?php echo esc_html( $package->get_display_name() ); ?></span>
					<span class="ran-booster-package-row__repo"><?php \RAN\Admin\Component\AdminIcon::print_provider( $row_provider_extension, 'ran-booster-icon--muted', 14, true ); ?><span><?php echo esc_html( (string) $package->get_repository() ); ?></span></span>
				</h3>
				<div class="ran-booster-package-row__states">
					<p class="ran-booster-package-row__state ran-booster-package-row__wordpress-state">
						<span class="ran-booster-package-row__state-label"><?php esc_html_e( 'WordPress', 'ran-booster' ); ?></span>
						<?php \RAN\Admin\Component\StatusBadge::print_intent( (string) $row['wordpress_label'], (string) $row['wordpress_intent'] ); ?>
					</p>
					<p class="ran-booster-package-row__state ran-booster-package-row__update-state">
						<span class="ran-booster-package-row__state-label"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></span>
						<?php \RAN\Admin\Component\StatusBadge::print_intent( $automation_state_label, $automation_state_intent ); ?>
						<?php if ( true === $row['awaiting_first_push'] ) { ?>
							<?php if ( is_string( $row['push_setup_url'] ) ) { ?>
								<a class="ran-booster-package-row__push-state ran-booster-inline-label ran-booster-inline-label--tight" href="<?php echo esc_url( $row['push_setup_url'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 14 ); ?><span><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></span><span class="screen-reader-text">: <?php echo esc_html( $package->get_display_name() ); ?></span></a>
							<?php } else { ?>
								<span class="ran-booster-package-row__push-state ran-booster-inline-label ran-booster-inline-label--tight"><?php \RAN\Admin\Component\AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 14 ); ?><span><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></span></span>
							<?php } ?>
						<?php } ?>
						<?php if ( true === $row['paused'] ) { ?>
							<?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Paused', 'ran-booster' ), 'warning' ); ?>
						<?php } ?>
						<?php if ( true === $row['working_copy'] ) { ?>
							<?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Working copy', 'ran-booster' ), 'warning' ); ?>
						<?php } ?>
					</p>
				</div>
			</td>
			<td class="ran-booster-package-row__summary">
				<?php if ( is_array( $prominent_status ) ) { ?>
					<?php
					$prominent_badge_attrs = $prominent_status_activity
						? array(
							'data-ran-booster-activity-badge' => '',
							'data-ran-booster-progress-slot'  => 'badge-' . $package_row_number,
						)
						: array();
					echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $prominent_status['label'], \RAN\Admin\Component\StatusBadge::intent_for( (string) $prominent_status['tone'] ), $prominent_badge_attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value.
					?>
				<?php } elseif ( ! $release_managed ) { ?>
					<?php
					\RAN\Admin\Component\StatusBadge::print_intent(
						'',
						'none',
						array(
							'data-ran-booster-activity-badge' => '',
							'data-ran-booster-progress-slot' => 'badge-' . $package_row_number,
							'hidden' => '1',
						)
					);
					?>
				<?php } ?>
				<p class="ran-booster-package-row__management">
					<span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php \RAN\Admin\Component\AdminIcon::print( $row_source_icon, 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( (string) $row['management_line'] ); ?></span></span>
					<?php
					if ( '' !== (string) $row['subdirectory_pill'] ) {
						echo ' ';
						\RAN\Admin\Component\StatusBadge::print_intent( (string) $row['subdirectory_pill'], 'none' );
					}
					?>
				</p>
				<p class="ran-booster-package-row__status-line"><?php echo true === $row['status_line_html'] ? wp_kses_post( (string) $row['status_line'] ) : esc_html( (string) $row['status_line'] ); ?></p>
				<?php if ( $release_managed && is_array( $row['release_not_immutable_warning'] ?? null ) ) { ?>
					<?php
					$immutability_warning_url   = (string) ( $row['release_not_immutable_warning']['docs_url'] ?? '' );
					$immutability_warning_label = (string) ( $row['release_not_immutable_warning']['docs_label'] ?? '' );
					$immutability_warning_ext   = false !== ( $row['release_not_immutable_warning']['docs_external'] ?? true );
					$immutability_warning_link  = '' !== $immutability_warning_url && '' !== $immutability_warning_label && ( $immutability_warning_ext || $package_settings_linked );
					$immutability_warning_a     = ! $immutability_warning_link
						? ''
						: ( $immutability_warning_ext
							? ' <a href="' . esc_url( $immutability_warning_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $immutability_warning_label ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup() . '</a>'
							: ' <a href="' . esc_url( $immutability_warning_url ) . '">' . esc_html( $immutability_warning_label ) . '</a>' );
					?>
					<p class="ran-booster-package-row__status-line" data-ran-booster-release-not-immutable-warning><?php echo esc_html( (string) $row['release_not_immutable_warning']['message'] ) . $immutability_warning_a; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $immutability_warning_a escapes URL, label, and ExternalLinkMarker markup above. ?></p>
				<?php } ?>
				<?php if ( ! $release_managed && '' !== (string) $row['paused_status_line'] ) { ?>
					<p class="ran-booster-package-row__status-line" data-ran-booster-paused-status hidden><?php echo wp_kses_post( (string) $row['paused_status_line'] ); ?></p>
				<?php } ?>
			</td>
			<td class="ran-booster-package-row__actions">
				<div class="ran-booster-package-row__action-group">
					<?php if ( $release_managed ) { ?>
						<?php $extension_action_renderer->render( is_array( $row['extension_actions'] ) ? $row['extension_actions'] : array(), true ); ?>
					<?php } else { ?>
						<form action="" method="POST" class="ran-booster-package-row__update-form" data-ran-booster-package-mutation data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-package-mutation-error" hx-post="" hx-target="#wpbody-content" hx-select="#wpbody-content" hx-swap="outerHTML show:none" hx-sync="this:drop">
							<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'update' ), $package_identifier ) ); ?>
							<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'update' ) ); ?>">
							<input type="hidden" name="ran_booster[repository]" value="<?php echo esc_attr( (string) $package->get_repository() ); ?>">
							<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo htmlspecialchars( $package_identifier, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
							<?php require __DIR__ . '/expected-package.php'; ?>
							<span id="ran-booster-update-control-<?php echo esc_attr( (string) $package_row_number ); ?>" class="ran-booster-reason-tooltip"<?php echo true === $row['reinstall_disabled'] ? ' data-ran-booster-reason-tooltip' : ''; ?>>
								<button id="ran-booster-update-button-<?php echo esc_attr( (string) $package_row_number ); ?>" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() . ' button-update-package' . ( true === $row['reinstall_in_progress'] ? ' ran-booster-update-is-active' : '' ) ); ?>" <?php disabled( true === $row['reinstall_disabled'] ); ?> aria-disabled="<?php echo true === $row['reinstall_disabled'] ? 'true' : 'false'; ?>"<?php echo true === $row['reinstall_disabled'] ? ' title="' . esc_attr( (string) $row['reinstall_reason'] ) . '" aria-describedby="' . esc_attr( $reinstall_reason_id ) . '"' : ''; ?> data-ran-booster-update-button data-idle-label="<?php echo esc_attr( $idle_update_label ); ?>" data-update-can-run="<?php echo esc_attr( true === $row['reinstall_can_run'] ? '1' : '0' ); ?>" data-reinstall-confirm-title="<?php echo esc_attr( (string) $row['reinstall_confirm_title'] ); ?>" data-reinstall-confirm-context="<?php echo esc_attr( (string) $row['reinstall_confirm_context'] ); ?>" data-reinstall-confirm-action="<?php esc_attr_e( 'Reinstall', 'ran-booster' ); ?>" data-reinstall-confirm-message="<?php esc_attr_e( 'Reinstalling replaces the files with the latest commit and overwrites local changes.', 'ran-booster' ); ?>"<?php echo true === $row['reinstall_in_progress'] ? ' aria-busy="true" data-ran-booster-settled-reason="' . esc_attr( (string) $row['reinstall_settled_reason'] ) . '"' : ''; ?>>
									<span id="ran-booster-update-label-<?php echo esc_attr( (string) $package_row_number ); ?>" data-ran-booster-update-label><?php echo esc_html( 'queued' === $row_attempt_state ? __( 'Reinstall queued', 'ran-booster' ) : ( 'running' === $row_attempt_state ? __( 'Reinstall in progress…', 'ran-booster' ) : __( 'Reinstall', 'ran-booster' ) ) ); ?></span>
								</button>
								<span id="<?php echo esc_attr( $reinstall_reason_id ); ?>" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden><?php echo esc_html( (string) $row['reinstall_reason'] ); ?></span>
							</span>
							<span id="ran-booster-update-message-<?php echo esc_attr( (string) $package_row_number ); ?>" class="screen-reader-text" aria-live="polite" data-ran-booster-update-message></span>
						</form>
						<?php if ( $row_can_poll ) { ?>
							<?php
							$progress_poll_fields = array(
								'action'       => \RAN\Admin\PackageUpdateProgressController::AJAX_ACTION,
								'nonce'        => wp_create_nonce( \RAN\Admin\PackageUpdateProgressController::NONCE_ACTION ),
								'package_type' => $package_view->get_type(),
								'row_number'   => (string) $package_row_number,
								'attempts[' . $row_attempt_id . ']' => $row_attempt_ref,
							);
							foreach ( \RAN\Admin\PackagePagePresenter::expected_package_fields( $package ) as $poll_expected_field => $poll_expected_value ) {
								$progress_poll_fields[ 'ran_booster[' . $poll_expected_field . ']' ] = $poll_expected_value;
							}
							$progress_poll_vals = (string) wp_json_encode( $progress_poll_fields );
							?>
							<span hidden data-ran-booster-poll="package-progress" data-ran-booster-poll-remaining="200" hx-post="<?php echo esc_url( wp_make_link_relative( \RAN\Admin\AdminRoutes::admin_url( 'admin-ajax.php' ) ) ); ?>" hx-trigger="every 3s, ran-booster:poll-refresh" hx-swap="none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $progress_poll_vals ); ?>"></span>
						<?php } ?>
					<?php } ?>
					<a href="<?php echo esc_url( (string) $row['edit_url'] ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>"><?php esc_html_e( 'Edit settings', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $package->get_display_name() ); ?></span></a>
					<?php if ( ! $release_managed ) { ?>
						<?php $extension_action_renderer->render( is_array( $row['extension_actions'] ) ? $row['extension_actions'] : array() ); ?>
					<?php } ?>
				</div>
			</td>
		</tr>
		<tr class="ran-booster-package-row ran-booster-package-row--details<?php echo $word_press_package_active ? ' ran-booster-package-row--wordpress-active' : ''; ?>">
			<td colspan="3" class="ran-booster-package-row__details">
				<?php ob_start(); ?>
					<dl class="ran-booster-repository-detail__facts">
						<div>
							<dt><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( (string) $row['provider_label'] ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Version', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( '' !== (string) $row['installed_version'] ? (string) $row['installed_version'] : __( 'Not available', 'ran-booster' ) ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Access', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( (string) $row['access_label'] ); ?></dd>
						</div>

						<?php if ( $release_managed && null !== $check_summary ) { ?>
							<div>
								<dt><?php esc_html_e( 'Last recorded check', 'ran-booster' ); ?></dt>
								<dd>
									<?php if ( ! $check_summary['available'] ) { ?>
										<?php esc_html_e( 'Temporarily unavailable', 'ran-booster' ); ?>
									<?php } elseif ( null !== $latest_check ) { ?>
										<?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $latest_check['sort_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $latest_check['status'] ?? '' ), (string) ( $latest_check['reason'] ?? '' ), (string) ( $latest_check['message'] ?? '' ) ) ); ?>
									<?php } elseif ( null !== $earlier_check ) { ?>
										<?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $earlier_check['sort_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $earlier_check['status'] ?? '' ), (string) ( $earlier_check['reason'] ?? '' ), (string) ( $earlier_check['message'] ?? '' ) ) ); ?>
										(<?php esc_html_e( 'before the latest settings change', 'ran-booster' ); ?>)
									<?php } else { ?>
										<?php esc_html_e( 'No check recorded', 'ran-booster' ); ?>
									<?php } ?>
									<a href="<?php echo esc_url( (string) $row['activity_url'] ); ?>"><?php esc_html_e( 'View activity', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $package->get_display_name() ); ?></span></a>
								</dd>
							</div>
							<?php if ( null !== $observed_check && ( $observed_check['id'] ?? null ) !== ( $latest_check['id'] ?? null ) ) { ?>
								<div><dt><?php esc_html_e( 'Last established result', 'ran-booster' ); ?></dt><dd><?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $observed_check['sort_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $observed_check['status'] ?? '' ), (string) ( $observed_check['reason'] ?? '' ), (string) ( $observed_check['message'] ?? '' ) ) ); ?></dd></div>
							<?php } ?>
							<?php if ( null !== $past_release ) { ?>
								<div>
									<dt><?php esc_html_e( 'Last observed newer release', 'ran-booster' ); ?></dt>
									<dd>
										<?php
										/* translators: 1: release version, 2: date and time the release was observed. */
										printf( esc_html__( '%1$s, seen %2$s. Not an available update.', 'ran-booster' ), esc_html( (string) $past_release['version'] ), \RAN\Admin\PackageStatusProjection::site_time_html( (string) $past_release['at'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value.
										?>
									</dd>
								</div>
							<?php } ?>
						<?php } ?>
						<?php if ( ! $release_managed ) { ?>
							<div>
								<dt><?php esc_html_e( 'Last recorded check', 'ran-booster' ); ?></dt>
								<dd>
									<?php if ( null !== $branch_check ) { ?>
										<?php if ( '' !== (string) $branch_check['checked_at'] ) { ?>
											<time datetime="<?php echo esc_attr( (string) ( $branch_check['checked_at_datetime'] ?? '' ) ); ?>"><?php echo esc_html( (string) $branch_check['checked_at'] ); ?></time> — <?php echo esc_html( (string) $branch_check['message'] ); ?>
										<?php } else { ?>
											<?php echo esc_html( (string) $branch_check['message'] ); ?>
										<?php } ?>
									<?php } elseif ( null !== $check_summary && ! $check_summary['available'] ) { ?>
										<?php esc_html_e( 'Temporarily unavailable', 'ran-booster' ); ?>
									<?php } elseif ( null !== $latest_check ) { ?>
										<?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $latest_check['sort_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $latest_check['status'] ?? '' ), (string) ( $latest_check['reason'] ?? '' ), (string) ( $latest_check['message'] ?? '' ) ) ); ?>
									<?php } elseif ( null !== $earlier_check ) { ?>
										<?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $earlier_check['sort_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?> — <?php echo esc_html( \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) ( $earlier_check['status'] ?? '' ), (string) ( $earlier_check['reason'] ?? '' ), (string) ( $earlier_check['message'] ?? '' ) ) ); ?>
										(<?php esc_html_e( 'before the latest settings change', 'ran-booster' ); ?>)
									<?php } else { ?>
										<?php esc_html_e( 'No check recorded', 'ran-booster' ); ?>
									<?php } ?>
									<a href="<?php echo esc_url( (string) $row['activity_url'] ); ?>"><?php esc_html_e( 'View activity', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $package->get_display_name() ); ?></span></a>
								</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Last activity', 'ran-booster' ); ?></dt>
								<dd class="ran-booster-package-row__activity-summary">
									<?php if ( $package_activity_unavailable ) { ?>
										<?php esc_html_e( 'Temporarily unavailable', 'ran-booster' ); ?>
									<?php } elseif ( is_array( $row['latest_activity'] ) ) { ?>
										<?php
										\RAN\Admin\Component\StatusBadge::print_intent(
											(string) $row['latest_activity_label'],
											(string) $row['latest_activity_intent'],
											array(
												'data-ran-booster-activity-state' => '',
												'data-ran-booster-progress-slot' => 'state-' . $package_row_number,
												'class' => 'ran-booster-deployment-state ran-booster-deployment-state--' . (string) $row['latest_activity_state'],
											)
										);
										?>
										<?php if ( '' !== (string) $row['latest_activity_at'] ) { ?>
											<span><?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) $row['latest_activity_at'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></span>
										<?php } ?>
										<a href="<?php echo esc_url( (string) $row['latest_activity_detail_url'] ); ?>"><?php esc_html_e( 'View details', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $package->get_display_name() ); ?></span></a>
									<?php } else { ?>
										<?php esc_html_e( 'No activity recorded', 'ran-booster' ); ?>
									<?php } ?>
								</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Last succeeded', 'ran-booster' ); ?></dt>
								<dd><?php echo '' !== (string) $row['last_successful_at'] ? \RAN\Admin\PackageStatusProjection::site_time_html( (string) $row['last_successful_at'] ) : esc_html__( 'Not recorded', 'ran-booster' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd>
							</div>
						<?php } ?>
					</dl>
				<?php
				\RAN\Admin\Component\AdminDisclosure::print(
					'package-details',
					(string) $row['details_label'],
					(string) ob_get_clean(),
					/* translators: 1: disclosure summary label, 2: package display name. */
					array( 'summary_aria_label' => sprintf( _x( '%1$s: %2$s', 'package details disclosure', 'ran-booster' ), (string) $row['details_label'], $package->get_display_name() ) )
				);
				?>
			</td>
		</tr>
		<?php } ?>
	</tbody>
</table>
</div>
<?php } ?>
<?php \RAN\Admin\Component\AdminCard::close(); ?>
</section>
