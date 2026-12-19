<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var list<string> $package_advanced_sections
 * @var bool $package_mutation_available
 * @var string $package_source_view
 * @var bool $release_managed
 */

defined( 'WPINC' ) || die;

$package_source_mode      = isset( $package_source_mode ) && 'create' === $package_source_mode ? 'create' : 'edit';
$is_package_edit          = 'edit' === $package_source_mode;
$branch_settings_inactive = $is_package_edit && $release_managed;
$source_repository_found  = isset( $repository_found ) ? true === $repository_found : ! empty( $package_repository_ready );

ob_start();
foreach ( $package_advanced_sections as $package_advanced_section ) {
	if ( is_string( $package_advanced_section ) && '' !== $package_advanced_section ) {
		echo $package_advanced_section; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted bounded add-on renderer.
	}
}
$package_advanced_sections_markup = (string) ob_get_clean();

ob_start();
?>
<fieldset class="ran-booster-package-source-shell" data-ran-booster-source-controls <?php disabled( ! $is_package_edit && ( ! $package_mutation_available || ! $source_repository_found ) ); ?>>
	<?php
	if ( ! $is_package_edit ) {
		require __DIR__ . '/source-choices.php';
	}
	$package_field_form = $is_package_edit ? 'ran-booster-package-edit-form' : '';
	\RAN\Admin\Component\AdminNotice::print_text(
		'warning',
		__( 'Save or revert changes before switching source.', 'ran-booster' ),
		array(
			'id'         => 'ran-booster-source-unsaved-notice',
			'attributes' => array(
				'hidden'                                 => true,
				'data-ran-booster-source-unsaved-notice' => true,
			),
		)
	);
	?>
	<?php if ( $branch_settings_inactive ) { ?>
		<?php
		$return_webhook_slot_marker   = '<!-- ran-booster:return-branch-webhook-readiness -->';
		$return_webhook_slot_position = strpos( $package_advanced_sections_markup, $return_webhook_slot_marker );
		if ( false !== $return_webhook_slot_position ) {
			ob_start();
			$branch_readiness_webhook_rows_only = true;
			require __DIR__ . '/branch-readiness.php';
			unset( $branch_readiness_webhook_rows_only );
			$return_webhook_readiness_html    = (string) ob_get_clean();
			$package_advanced_sections_markup = substr_replace(
				$package_advanced_sections_markup,
				$return_webhook_readiness_html,
				$return_webhook_slot_position,
				strlen( $return_webhook_slot_marker )
			);
		}
		echo $package_advanced_sections_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted bounded add-on renderer with escaped Core readiness markup.
		?>
	<?php } else { ?>
	<div
		id="ran-booster-source-pane-branch"
		class="ran-booster-package-source-pane<?php echo $is_package_edit ? ' ran-booster-branch-pane--direct' : ' ran-booster-settings-fields__branch'; ?>"
		<?php if ( ! $is_package_edit ) { ?>
			role="group" aria-labelledby="ran-booster-source-tab-branch-heading"
		<?php } ?>
		data-ran-booster-source-pane="branch"
		data-ran-booster-branch-fields
	>
		<?php if ( $is_package_edit ) { ?>
			<?php echo $package_advanced_sections_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted bounded add-on renderer. ?>
			<?php require __DIR__ . '/branch-readiness.php'; ?>
		<?php } ?>
		<?php
		$source_settings_package_type  = isset( $package_view ) && is_object( $package_view ) && is_callable( array( $package_view, 'get_type' ) ) && 'theme' === $package_view->get_type()
			? 'theme'
			: 'plugin';
		$branch_field_has_no_js_result = \RAN\Admin\PackageAdminController::has_branch_field_result( ( $is_package_edit ? 'edit:' : 'create:' ) . $source_settings_package_type );
		ob_start();
		?>
		<fieldset class="ran-booster-branch-settings">
			<legend class="screen-reader-text"><?php esc_html_e( 'Branch deployment settings', 'ran-booster' ); ?></legend>
			<div class="ran-booster-settings-fields">
				<?php require __DIR__ . '/fields/branch.php'; ?>
				<?php require __DIR__ . '/fields/subdirectory.php'; ?>
			</div>
		</fieldset>
		<?php
		$branch_settings_fields_html = (string) ob_get_clean();
		if ( $is_package_edit ) {
			$branch_settings_branch_changed       = isset( $saved_branch_value, $branch_value )
				&& is_string( $saved_branch_value )
				&& is_string( $branch_value )
				&& trim( $branch_value ) !== trim( $saved_branch_value );
			$branch_settings_saved_subdirectory   = isset( $saved_subdirectory_value ) && is_string( $saved_subdirectory_value )
				? trim( $saved_subdirectory_value )
				: '';
			$branch_settings_current_subdirectory = isset( $subdirectory_value ) && is_string( $subdirectory_value )
				? trim( $subdirectory_value )
				: $branch_settings_saved_subdirectory;
			$branch_settings_subdirectory_changed = $branch_settings_current_subdirectory !== $branch_settings_saved_subdirectory;
			$branch_settings_open                 = $branch_settings_branch_changed
				|| $branch_settings_subdirectory_changed
				|| $branch_field_has_no_js_result
				|| true === ( $branch_settings_has_error ?? false )
				|| str_contains( $branch_settings_fields_html, 'aria-invalid="true"' );
			?>
			<div data-ran-booster-ui-disclosure="package-branch-settings" data-ran-booster-ui-disclosure-density="compact">
				<details id="ran-booster-branch-settings-disclosure" class="ran-booster-settings-disclosure ran-booster-branch-settings-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure<?php echo $branch_settings_open ? ' open data-ran-booster-force-open' : ''; ?>>
					<summary>
						<span id="ran-booster-branch-settings-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4"><?php esc_html_e( 'Branch deployment settings', 'ran-booster' ); ?></span>
					</summary>
					<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body">
						<?php echo $branch_settings_fields_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core branch and subdirectory field templates escape every value. ?>
					</div>
				</details>
			</div>
			<?php
		} else {
			$branch_advanced_open = ! empty( $has_subdirectory_error )
				|| ! empty( $is_managed_lookup_match )
				|| $branch_field_has_no_js_result
				|| ( isset( $subdirectory_value ) && is_string( $subdirectory_value ) && '' !== trim( $subdirectory_value ) )
				|| str_contains( $branch_settings_fields_html, 'aria-invalid="true"' );
			?>
			<div data-ran-booster-ui-disclosure="package-branch-advanced" data-ran-booster-ui-disclosure-density="compact">
				<details id="ran-booster-branch-advanced-disclosure" class="ran-booster-settings-disclosure ran-booster-branch-settings-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure<?php echo $branch_advanced_open ? ' open data-ran-booster-force-open' : ''; ?>>
					<summary>
						<span id="ran-booster-branch-advanced-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4"><?php esc_html_e( 'Advanced: branch and subdirectory', 'ran-booster' ); ?></span>
					</summary>
					<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body">
						<?php echo $branch_settings_fields_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core branch and subdirectory field templates escape every value. ?>
					</div>
				</details>
			</div>
			<?php
		}
		?>
	</div>
		<?php if ( ! $is_package_edit ) { ?>
			<?php echo $package_advanced_sections_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted bounded add-on renderer. ?>
		<?php } ?>
	<?php } ?>
</fieldset>
<?php
unset( $package_field_form );
$package_advanced_body = (string) ob_get_clean();
if ( ! $is_package_edit ) {
	?>
	<section id="ran-booster-advanced-source-settings" class="ran-booster-settings-section ran-booster-package-source-section ran-booster-card" data-ran-booster-card="package-create" aria-labelledby="ran-booster-package-source-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<header class="ran-booster-settings-section__header">
			<h3 id="ran-booster-package-source-heading" class="ran-booster-section__title"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></h3>
		</header>
		<div class="ran-booster-settings-section__body">
			<?php echo $package_advanced_body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core and bounded registered add-ons rendered this body. ?>
		</div>
	</div></div></section>
	<?php
	return;
}

$update_source_projection    = isset( $package_source ) && is_array( $package_source['advanced_summary_projection'] ?? null )
	? $package_source['advanced_summary_projection']
	: null;
$update_source_heading_label = is_array( $update_source_projection ) && is_string( $update_source_projection['heading'] ?? null ) && '' !== trim( $update_source_projection['heading'] )
	? trim( $update_source_projection['heading'] )
	: ( $release_managed ? __( 'Releases', 'ran-booster' ) : __( 'Branch', 'ran-booster' ) );
$update_source_badges        = array();
if ( is_array( $update_source_projection ) && is_array( $update_source_projection['badges'] ?? null ) ) {
	foreach ( $update_source_projection['badges'] as $update_source_badge ) {
		if ( is_array( $update_source_badge )
			&& is_string( $update_source_badge['label'] ?? null )
			&& '' !== trim( $update_source_badge['label'] ) ) {
			$update_source_badges[] = array(
				'label' => trim( $update_source_badge['label'] ),
			);
		}
	}
} elseif ( null === $update_source_projection
	&& $release_managed
	&& is_string( $update_source_track_label ?? null )
	&& '' !== trim( $update_source_track_label ) ) {
	$update_source_badges[] = array(
		'label' => trim( $update_source_track_label ),
	);
}
$update_source_status_label     = is_array( $update_source_projection ) && array_key_exists( 'status', $update_source_projection ) && is_string( $update_source_projection['status'] )
	? trim( $update_source_projection['status'] )
	: __( 'Active', 'ran-booster' );
$update_source_summary_detail   = isset( $update_source_summary_detail ) && is_string( $update_source_summary_detail )
	? trim( $update_source_summary_detail )
	: '';
$update_source_update_available = isset( $update_source_update_available ) && true === $update_source_update_available;
$update_source_footer_html      = '';
$update_source_show_branch_foot = true === ( $show_branch_operations ?? false )
	|| ( ! $release_managed && isset( $deployment_policy, $settings_url ) );
$update_source_current          = isset( $package_current_source ) && is_string( $package_current_source )
	? $package_current_source
	: ( $release_managed ? 'release_asset' : 'branch' );
$update_source_type             = isset( $package_view ) && is_object( $package_view ) && is_callable( array( $package_view, 'get_type' ) )
	? (string) $package_view->get_type()
	: 'plugin';
$update_source_identifier       = isset( $identifier_value ) && is_string( $identifier_value )
	? $identifier_value
	: ( isset( $package ) && $package instanceof \RAN\Package ? (string) $package->get_identifier() : '' );
$update_source_revision         = isset( $package ) && $package instanceof \RAN\Package
	? $package->get_source_revision()
	: 0;
$working_copy_blocked           = true === ( $package_working_copy ?? false );
$working_copy_reason_id         = $working_copy_blocked ? 'ran-booster-working-copy-reason' : '';

ob_start();
if ( $update_source_show_branch_foot ) {
	?>
	<div class="ran-booster-update-source__footer-start">
		<?php require __DIR__ . '/reinstall.php'; ?>
	</div>
	<?php
} elseif ( $release_managed ) {
	/**
	 * Lets Core or an add-on render source-specific commit actions in the Update source footer (#1428).
	 *
	 * @param string $package_current_source Current package update source.
	 * @param string $package_source_view    Update source selected for this view.
	 * @param string $type                   Package type.
	 * @param string $identifier             Installed package identifier.
	 * @param int    $source_revision        Package source revision.
	 */
	do_action( 'ran_booster_admin_update_source_actions', $update_source_current, $package_source_view, $update_source_type, $update_source_identifier, $update_source_revision );
}
$update_source_footer_html = trim( (string) ob_get_clean() );
?>
<div id="ran-booster-advanced-source-settings" class="ran-booster-update-source-card" data-ran-booster-ui-disclosure="package-update-source" data-ran-booster-ui-disclosure-density="prominent">
	<details id="ran-booster-advanced-source-settings-disclosure" class="ran-booster-disclosure ran-booster-update-source__disclosure" data-ran-booster-ui-disclosure-fallback open>
		<summary>
			<span class="ran-booster-disclosure-card__heading" data-ran-booster-ui-disclosure-heading="h3">
				<span id="ran-booster-update-source-heading" class="ran-booster-disclosure-card__title"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></span>
				<?php if ( '' !== $update_source_summary_detail ) { ?>
					<span class="ran-booster-disclosure-card__description ran-booster-update-source__summary-detail" data-ran-booster-update-source-summary-detail><?php echo wp_kses_post( $update_source_summary_detail ); ?></span>
				<?php } ?>
			</span>
			<span class="ran-booster-advanced-source-summary" data-ran-booster-advanced-source-summary data-ran-booster-ui-disclosure-meta>
				<span class="ran-booster-advanced-source-summary__heading"><?php echo esc_html( $update_source_heading_label ); ?></span>
				<?php foreach ( $update_source_badges as $update_source_badge ) { ?>
					<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $update_source_badge['label'], 'none' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
				<?php } ?>
				<?php if ( '' !== $update_source_status_label ) { ?>
					<?php echo \RAN\Admin\Component\StatusBadge::for_intent( $update_source_status_label, 'stable' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
				<?php } ?>
				<?php if ( $update_source_update_available ) { ?>
					<?php \RAN\Admin\Component\StatusBadge::print_tone( __( 'Update available', 'ran-booster' ), 'pending' ); ?>
				<?php } ?>
			</span>
		</summary>
		<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-section__body ran-booster-disclosure__body<?php echo '' !== $update_source_footer_html ? ' ran-booster-settings-section__body--footed' : ''; ?>">
			<?php if ( $working_copy_blocked ) { ?>
				<p id="<?php echo esc_attr( $working_copy_reason_id ); ?>" class="description ran-booster-working-copy-reason" data-ran-booster-working-copy-reason><?php echo esc_html( \RAN\Admin\PackagePagePresenter::working_copy_disabled_reason() ); ?></p>
			<?php } ?>
			<?php echo $package_advanced_body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core and bounded registered add-ons rendered this body. ?>
			<?php if ( '' !== $update_source_footer_html ) { ?>
				<div class="ran-booster-card-footer ran-booster-update-source__footer" role="group" aria-label="<?php esc_attr_e( 'Update source actions', 'ran-booster' ); ?>" data-ran-booster-update-source-footer>
					<?php echo $update_source_footer_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core and bounded add-on footer actions escaped by their renderers. ?>
				</div>
			<?php } ?>
		</div>
	</details>
</div>
<?php if ( ! $release_managed ) { ?>
<div hidden data-ran-booster-branch-switch-dialog-host></div>
<?php } ?>
