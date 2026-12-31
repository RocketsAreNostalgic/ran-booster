<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var string $deployment_policy
 * @var bool $package_mutation_available
 * @var string $settings_url
 * @var array{can_run?: bool, in_progress?: bool, needs_attention?: bool, disabled_reason?: string, settled_reason?: string, activity_url?: string}|null $reinstall_eligibility
 */

defined( 'WPINC' ) || die;

$provider_unavailable       = isset( $provider_unavailable ) && true === $provider_unavailable;
$repository_changed_blocked = true === ( $branch_repository_changed_blocked ?? false );
$working_copy_blocked       = true === ( $package_working_copy ?? false );
$reinstall_in_progress      = is_array( $reinstall_eligibility ?? null ) && true === ( $reinstall_eligibility['in_progress'] ?? false );
$reinstall_needs_attention  = is_array( $reinstall_eligibility ?? null ) && true === ( $reinstall_eligibility['needs_attention'] ?? false );
$reinstall_attempt_blocked  = $reinstall_in_progress || $reinstall_needs_attention;
$repository_changed_notice  = $repository_changed_blocked && isset( $branch_repository_changed_notice_id ) && is_string( $branch_repository_changed_notice_id )
	? trim( $branch_repository_changed_notice_id )
	: '';
$working_copy_notice        = $working_copy_blocked && isset( $working_copy_reason_id ) && is_string( $working_copy_reason_id )
	? trim( $working_copy_reason_id )
	: '';
$reinstall_capable          = $package_mutation_available && ! $repository_changed_blocked && ! $working_copy_blocked && ! $reinstall_attempt_blocked;
$reinstall_available        = $reinstall_capable
	&& \RAN\Deployment\DeploymentPolicy::DISABLED->value !== $deployment_policy;
$reinstall_reason           = match ( true ) {
	$repository_changed_blocked => __( 'The repository changed identity.', 'ran-booster' ),
	$reinstall_in_progress      => __( 'A reinstall is already in progress.', 'ran-booster' ),
	$working_copy_blocked       => \RAN\Admin\PackagePagePresenter::working_copy_disabled_reason(),
	$provider_unavailable       => __( 'Restore the Git provider before reinstalling.', 'ran-booster' ),
	$reinstall_needs_attention  => __( 'Review the prior deployment in Activity before reinstalling.', 'ran-booster' ),
	default                     => __( 'Set Updates to Manual or Automatic before reinstalling.', 'ran-booster' ),
};
$reinstall_describedby = match ( true ) {
	'' !== $repository_changed_notice => $repository_changed_notice,
	$reinstall_in_progress            => 'ran-booster-reinstall-reason',
	'' !== $working_copy_notice       => $working_copy_notice,
	default                           => 'ran-booster-reinstall-reason',
};
$reinstall_branch          = isset( $saved_branch_value ) && is_string( $saved_branch_value ) && '' !== trim( $saved_branch_value )
	? trim( $saved_branch_value )
	: ( isset( $package ) && $package instanceof \RAN\Package && '' !== trim( (string) $package->get_branch() )
		? trim( (string) $package->get_branch() )
		: '' );
$reinstall_deployed_commit = isset( $package_deployed_commit ) && is_string( $package_deployed_commit ) && '' !== trim( $package_deployed_commit )
	? trim( $package_deployed_commit )
	: null;
$reinstall_confirm_title   = '' !== $reinstall_branch
	? sprintf(
		/* translators: %s: repository branch name. */
		__( 'Reinstall from %s?', 'ran-booster' ),
		$reinstall_branch
	)
	: __( 'Reinstall from the default branch?', 'ran-booster' );
$reinstall_confirm_context = \RAN\Admin\PackagePagePresenter::reinstall_confirm_context( $reinstall_branch, $reinstall_deployed_commit );

?>
<span class="ran-booster-reason-tooltip"<?php echo $reinstall_available ? '' : ' data-ran-booster-reason-tooltip'; ?>>
<button
	type="submit"
	name="ran_booster[reinstall_after_save]"
	value="1"
	form="ran-booster-package-edit-form"
	class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' button-update-package' ); ?>"
	aria-disabled="<?php echo $reinstall_available ? 'false' : 'true'; ?>"
	<?php if ( ! $reinstall_available ) { ?>
	disabled
	title="<?php echo esc_attr( $reinstall_reason ); ?>"
	aria-describedby="<?php echo esc_attr( $reinstall_describedby ); ?>"
	<?php } ?>
	<?php if ( $repository_changed_blocked ) { ?>
	data-ran-booster-repository-changed="1"
	<?php } ?>
	<?php if ( $working_copy_blocked ) { ?>
	data-ran-booster-working-copy="1"
	<?php } ?>
	data-ran-booster-update-button
	data-ran-booster-settings-reinstall
	data-ran-booster-reinstall-capable="<?php echo esc_attr( $reinstall_capable ? '1' : '0' ); ?>"
	data-ran-booster-enhanced-mutation
	data-ran-booster-error-target="#ran-booster-package-mutation-error"
	data-ran-booster-package-mutation
	data-idle-label="<?php esc_attr_e( 'Reinstall', 'ran-booster' ); ?>"
	data-update-can-run="<?php echo esc_attr( $reinstall_available ? '1' : '0' ); ?>"
	data-reinstall-confirm-title="<?php echo esc_attr( $reinstall_confirm_title ); ?>"
	data-reinstall-confirm-context="<?php echo esc_attr( $reinstall_confirm_context ); ?>"
	data-reinstall-confirm-action="<?php esc_attr_e( 'Reinstall', 'ran-booster' ); ?>"
	data-reinstall-confirm-message="<?php esc_attr_e( 'Reinstalling replaces the files with the latest commit and overwrites local changes.', 'ran-booster' ); ?>"
	hx-post="<?php echo esc_url( wp_make_link_relative( $settings_url ) ); ?>"
	hx-target="#wpbody-content"
	hx-select="#wpbody-content"
	hx-swap="outerHTML show:none"
	hx-sync="this:drop"
	hx-include="#ran-booster-package-edit-form, [form=&quot;ran-booster-package-edit-form&quot;]"
><span data-ran-booster-update-label><?php esc_html_e( 'Reinstall', 'ran-booster' ); ?></span></button>
<span id="ran-booster-reinstall-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden><?php echo esc_html( $reinstall_reason ); ?></span>
</span>
