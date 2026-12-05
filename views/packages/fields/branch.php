<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var string $branch_value
 */

defined( 'WPINC' ) || die;

$package_field_grid         = isset( $package_field_layout ) && 'grid' === $package_field_layout;
$branch_read_only           = isset( $branch_read_only ) && true === $branch_read_only;
$package_field_form         = isset( $package_field_form ) && is_string( $package_field_form )
	? $package_field_form
	: '';
$show_branch_change_preview = isset( $show_branch_operations )
	&& true === $show_branch_operations
	&& ! $branch_read_only
	&& isset( $saved_branch_value )
	&& is_string( $saved_branch_value )
	&& '' !== $saved_branch_value;
$branch_deployed_commit     = $show_branch_change_preview && isset( $package_deployed_commit ) && is_string( $package_deployed_commit ) && '' !== $package_deployed_commit
	? $package_deployed_commit
	: null;
$branch_policy_disabled     = isset( $deployment_policy ) && \RAN\Deployment\DeploymentPolicy::DISABLED->value === $deployment_policy;
$branch_paused              = isset( $package_paused ) && true === $package_paused;
$branch_working_copy        = isset( $package_working_copy ) && true === $package_working_copy;
$branch_blocked_reason      = match ( true ) {
	$branch_policy_disabled => 'disabled',
	$branch_paused          => 'paused',
	$branch_working_copy    => 'working_copy',
	default                 => null,
};
$branch_preview_visible = $show_branch_change_preview && trim( $branch_value ) !== $saved_branch_value;
$branch_preview_summary = $branch_preview_visible
	? \RAN\Admin\PackagePagePresenter::branch_change_preview_summary( $branch_value, $saved_branch_value, $branch_deployed_commit, $branch_blocked_reason )
	: '';
$branch_warnings_hidden = null !== $branch_blocked_reason;

?>
<?php if ( $package_field_grid ) { ?>
	<div class="ran-booster-settings-field">
		<label for="ran-booster-repository-branch"><?php esc_html_e( 'Repository branch', 'ran-booster' ); ?></label>
<?php } else { ?>
	<tr>
		<th scope="row"><label for="ran-booster-repository-branch"><?php esc_html_e( 'Repository branch', 'ran-booster' ); ?></label></th>
		<td>
<?php } ?>
		<input id="ran-booster-repository-branch" name="ran_booster[branch]" type="text" class="regular-text ran-booster-branch-input" placeholder="<?php esc_attr_e( 'main, development etc.', 'ran-booster' ); ?>" value="<?php echo esc_attr( $branch_value ); ?>"<?php echo '' !== $package_field_form ? ' form="' . esc_attr( $package_field_form ) . '"' : ''; ?> <?php disabled( $branch_read_only ); ?>>
		<p class="description"><?php esc_html_e( 'Leave empty to use the repository\'s default branch.', 'ran-booster' ); ?></p>
		<?php if ( $show_branch_change_preview ) { ?>
			<div id="ran-booster-branch-change-preview" class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info ran-booster-branch-change-preview" role="status" aria-live="polite" data-ran-booster-branch-change-preview data-ran-booster-saved-branch="<?php echo esc_attr( $saved_branch_value ); ?>" data-ran-booster-deployed-commit="<?php echo esc_attr( $branch_deployed_commit ?? '' ); ?>" data-ran-booster-branch-paused="<?php echo $branch_paused ? '1' : '0'; ?>" data-ran-booster-branch-working-copy="<?php echo $branch_working_copy ? '1' : '0'; ?>" data-ran-booster-branch-policy-disabled="<?php echo $branch_policy_disabled ? '1' : '0'; ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"<?php echo $branch_preview_visible ? '' : ' hidden'; ?>>
				<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<p data-ran-booster-branch-change-summary><?php echo esc_html( $branch_preview_summary ); ?></p>
					<p data-ran-booster-branch-change-warning<?php echo $branch_warnings_hidden ? ' hidden' : ''; ?>><?php esc_html_e( "Booster can't tell whether this is newer than what's installed until it downloads the branch.", 'ran-booster' ); ?></p>
					<p data-ran-booster-branch-change-warning<?php echo $branch_warnings_hidden ? ' hidden' : ''; ?>><?php esc_html_e( 'Installs immediately. Changing branches replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', 'ran-booster' ); ?></p>
				</div>
				<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
			</div>
		<?php } ?>
<?php if ( $package_field_grid ) { ?>
	</div>
<?php } else { ?>
		</td>
	</tr>
<?php } ?>
