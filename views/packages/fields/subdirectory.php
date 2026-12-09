<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var string $subdirectory_value
 */

defined( 'WPINC' ) || die;

$package_field_grid = isset( $package_field_layout ) && 'grid' === $package_field_layout;
$branch_read_only   = isset( $branch_read_only ) && true === $branch_read_only;
$package_field_form = isset( $package_field_form ) && is_string( $package_field_form )
	? $package_field_form
	: '';
$is_package_edit    = isset( $package_source_mode ) && 'edit' === $package_source_mode;
$subdirectory_error = $is_package_edit
	? null
	: ( ! empty( $install_subdirectory_error_taken )
		? ( isset( $install_subdirectory_error ) && is_string( $install_subdirectory_error ) ? $install_subdirectory_error : null )
		: $package_view->take_install_subdirectory_error() );
$has_error          = is_string( $subdirectory_error ) && '' !== $subdirectory_error;
$described_by       = $has_error
	? 'ran-booster-repository-subdirectory-error ran-booster-repository-subdirectory-help'
	: 'ran-booster-repository-subdirectory-help';

?>
<?php if ( $package_field_grid ) { ?>
	<div class="ran-booster-settings-field">
		<label for="ran-booster-repository-subdirectory"><?php esc_html_e( 'Repository subdirectory', 'ran-booster' ); ?></label>
<?php } else { ?>
	<tr>
		<th scope="row"><label for="ran-booster-repository-subdirectory"><?php esc_html_e( 'Repository subdirectory', 'ran-booster' ); ?></label></th>
		<td>
<?php } ?>
		<input id="ran-booster-repository-subdirectory" name="ran_booster[subdirectory]" type="text" class="regular-text ran-booster-subdirectory-input" placeholder="<?php echo esc_attr( 'theme' === $package_view->get_type() ? 'example/theme' : 'example/plugin' ); ?>" value="<?php echo esc_attr( $subdirectory_value ); ?>" aria-describedby="<?php echo esc_attr( $described_by ); ?>"<?php echo $has_error ? ' aria-invalid="true" autofocus' : ''; ?><?php echo '' !== $package_field_form ? ' form="' . esc_attr( $package_field_form ) . '"' : ''; ?> <?php disabled( $branch_read_only ); ?>>
		<?php if ( $has_error ) { ?>
			<p id="ran-booster-repository-subdirectory-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="subdirectory"><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $subdirectory_error ); ?></span></p>
		<?php } ?>
		<p class="description" id="ran-booster-repository-subdirectory-help"><?php esc_html_e( 'Leave blank for the repository root.', 'ran-booster' ); ?></p>
<?php if ( $package_field_grid ) { ?>
	</div>
<?php } else { ?>
		</td>
	</tr>
<?php } ?>
