<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by views/troubleshooting.php.
 *
 * @var array<string, mixed> $deployment_activity
 * @var array{target: 'runner'|'reconcile'|'resolve', attempt_id: ?int, feedback: string, message: string}|null $deployment_action_error
 * @var string $troubleshooting_base
 */

use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentAttempt;

if ( ! defined( 'WPINC' ) ) {
	die;
}

$attempt                = $deployment_activity['detail'] ?? null;
$detail_record          = is_array( $deployment_activity['detail_record'] ?? null ) ? $deployment_activity['detail_record'] : null;
$unavailable            = true === ( $deployment_activity['unavailable'] ?? false );
$later_verified_attempt = $deployment_activity['later_verified_attempt'] ?? null;
$back_url               = $troubleshooting_base . '&panel=activity';

if ( $attempt instanceof DeploymentAttempt ) {
	$item          = $attempt->safe_data();
	$item['state'] = DeploymentOutcome::display_state( $item['state'], $item['outcome_code'] );
} elseif ( null !== $detail_record ) {
	$item = $detail_record;
} else {
	$item = array();
}

$package_type           = is_string( $item['package_type'] ?? null ) ? $item['package_type'] : '';
$package_slug           = is_string( $item['package_slug'] ?? null ) ? $item['package_slug'] : '';
$settings_urls          = is_array( $deployment_activity['package_settings_urls'] ?? null )
	? $deployment_activity['package_settings_urls']
	: array();
$package_settings_url   = is_string( $settings_urls[ $package_type ][ $package_slug ] ?? null )
	? $settings_urls[ $package_type ][ $package_slug ]
	: '';
$package_settings_label = 'theme' === $package_type
	? __( 'Open theme settings', 'ran-booster' )
	: __( 'Open plugin settings', 'ran-booster' );
?>
<section class="ran-booster-activity ran-booster-activity--detail">
	<p>
		<a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back to Activity', 'ran-booster' ); ?></a>
		<?php if ( '' !== $package_settings_url ) { ?>
			<span aria-hidden="true"> | </span>
			<a href="<?php echo esc_url( $package_settings_url ); ?>"><?php echo esc_html( $package_settings_label ); ?></a>
		<?php } ?>
	</p>
	<h3><?php esc_html_e( 'Deployment activity details', 'ran-booster' ); ?></h3>
	<?php if ( $unavailable ) { ?>
		<?php \RAN\Admin\Component\AdminNotice::print_text( 'error', __( 'Deployment activity is temporarily unavailable.', 'ran-booster' ) ); ?>
	<?php } elseif ( ! $attempt instanceof DeploymentAttempt && null === $detail_record ) { ?>
		<?php \RAN\Admin\Component\AdminNotice::print_text( 'warning', __( 'That deployment record was not found.', 'ran-booster' ) ); ?>
		<?php
	} else {
		$origin_labels = array(
			'manual'  => __( 'Manual administrator action', 'ran-booster' ),
			'webhook' => __( 'Repository webhook', 'ran-booster' ),
		);
		$outcome_label = in_array( $item['state'], array( 'failed', 'needs_attention' ), true )
			? __( 'Failure reason', 'ran-booster' )
			: __( 'Outcome', 'ran-booster' );
		?>
		<p><strong><?php echo esc_html( $outcome_label ); ?>:</strong> <?php echo null === $item['outcome_code'] ? esc_html__( 'This operation has not reached a recorded outcome.', 'ran-booster' ) : wp_kses_post( DeploymentOutcomeMessage::for_code_html( (string) $item['outcome_code'], $deployment_activity['outcome_facts'] ?? null, is_string( $deployment_activity['source_label'] ?? null ) ? $deployment_activity['source_label'] : '' ) ); ?></p>
		<?php if ( 'needs_attention' === $item['state'] || 'deployment_maintenance_active' === $item['outcome_code'] ) { ?>
			<p><a href="<?php echo esc_url( ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster&tab=documentation#ran-booster-deployment-recovery' ); ?>"><?php esc_html_e( 'Recovery steps', 'ran-booster' ); ?></a></p>
		<?php } ?>
		<?php if ( 'restoration_uncertain' === ( $item['outcome_code'] ?? null ) ) { ?>
			<section aria-labelledby="ran-booster-historical-uncertainty-heading">
				<?php
				if ( $later_verified_attempt instanceof DeploymentAttempt ) {
					$later_verified_data = $later_verified_attempt->safe_data();
					/* translators: 1: later verified deployment date, 2: later deployment ID. */
					$uncertainty_lead = sprintf( esc_html__( 'Booster verified a later deployment on %1$s (activity #%2$d), so the package has since reached a known state.', 'ran-booster' ), \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $later_verified_data['finished_at'] ?? $later_verified_data['created_at'] ?? '' ) ), (int) $later_verified_attempt->get_id() );
				} else {
					$uncertainty_lead = esc_html__( 'Check that the package is present, has the expected version and activation state, and that the site is not in maintenance mode.', 'ran-booster' );
				}
				\RAN\Admin\Component\AdminNotice::print(
					'warning',
					'<p>' . $uncertainty_lead . '</p><p>' . esc_html__( 'Checking the box only clears the retry block. It does not change the package or prove what happened before.', 'ran-booster' ) . '</p>',
					array(
						'title'     => __( 'Before you retry', 'ran-booster' ),
						'title_tag' => 'h4',
						'title_id'  => 'ran-booster-historical-uncertainty-heading',
					)
				);
				?>
			</section>
		<?php } ?>
		<dl class="ran-booster-activity__details">
			<?php if ( is_array( $deployment_activity['cause'] ?? null ) && is_string( $deployment_activity['cause']['code'] ?? null ) ) { ?>
				<div><dt><?php esc_html_e( 'Cause', 'ran-booster' ); ?></dt><dd><?php echo 'outcome' === ( $deployment_activity['cause']['kind'] ?? null ) ? wp_kses_post( DeploymentOutcomeMessage::for_code_html( $deployment_activity['cause']['code'] ) ) : '<code>' . esc_html( $deployment_activity['cause']['code'] ) . '</code>'; ?></dd></div>
			<?php } ?>
			<?php if ( is_string( $deployment_activity['source_reference'] ?? null ) ) { ?>
				<div><dt><?php echo esc_html( (string) ( $deployment_activity['failure_reference_label'] ?? '' ) ); ?></dt><dd><?php echo esc_html( (string) $deployment_activity['source_label'] ); ?>: <code><?php echo esc_html( $deployment_activity['source_reference'] ); ?></code></dd></div>
			<?php } ?>
			<div><dt><?php esc_html_e( 'Reference', 'ran-booster' ); ?></dt><dd>
			<?php
			$copy_value = (string) $item['correlation_id'];
			$copy_label = __( 'Copy reference', 'ran-booster' );
			include dirname( __DIR__ ) . '/copy-displayed-value.php';
			?>
			</dd></div>
			<?php if ( 'webhook' === $item['source'] && is_string( $item['delivery_id'] ?? null ) && '' !== $item['delivery_id'] ) { ?>
				<div><dt><?php esc_html_e( 'Git provider request ID', 'ran-booster' ); ?></dt><dd>
				<?php
				$copy_value = $item['delivery_id'];
				$copy_label = __( 'Copy Git provider request ID', 'ran-booster' );
				include dirname( __DIR__ ) . '/copy-displayed-value.php';
				?>
				</dd></div>
			<?php } ?>
			<div><dt><?php esc_html_e( 'State', 'ran-booster' ); ?></dt><dd><?php echo esc_html( (string) $item['state'] ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Origin', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $origin_labels[ $item['source'] ] ?? (string) $item['source'] ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Package', 'ran-booster' ); ?></dt><dd>
			<?php
			if ( '' !== $package_settings_url ) {
				?>
				<a href="<?php echo esc_url( $package_settings_url ); ?>"><?php echo esc_html( (string) $item['package_slug'] ); ?></a>
				<?php
			} else {
				?>
				<?php echo esc_html( (string) $item['package_slug'] ); ?><?php } ?> (<?php echo esc_html( (string) $item['package_type'] ); ?>)</dd></div>
			<div><dt><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( (string) $item['provider'] ); ?></code></dd></div>
			<div><dt><?php esc_html_e( 'Requested reference', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( (string) $item['requested_ref'] ); ?></code></dd></div>
			<div><dt><?php esc_html_e( 'Resolved reference', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( (string) ( $item['resolved_ref'] ?? __( 'Not resolved', 'ran-booster' ) ) ); ?></code></dd></div>
			<div><dt><?php esc_html_e( 'Mutation began', 'ran-booster' ); ?></dt><dd><?php echo is_string( $item['mutation_started_at'] ?? null ) && '' !== $item['mutation_started_at'] ? \RAN\Admin\PackageStatusProjection::site_time_html( $item['mutation_started_at'] ) : esc_html__( 'No', 'ran-booster' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd></div>
			<div><dt><?php esc_html_e( 'Finished', 'ran-booster' ); ?></dt><dd><?php echo is_string( $item['finished_at'] ?? null ) && '' !== $item['finished_at'] ? \RAN\Admin\PackageStatusProjection::site_time_html( $item['finished_at'] ) : esc_html__( 'Not finished', 'ran-booster' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd></div>
			<?php if ( null !== $item['resolved_at'] && null !== $item['resolved_by'] ) { ?>
				<div><dt><?php esc_html_e( 'Operator review', 'ran-booster' ); ?></dt><dd><?php printf( /* translators: 1: review date and time, 2: WordPress user ID. */ esc_html__( 'Resolved %1$s by user #%2$d', 'ran-booster' ), \RAN\Admin\PackageStatusProjection::site_time_html( (string) $item['resolved_at'] ), (int) $item['resolved_by'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd></div>
			<?php } ?>
		</dl>
		<?php if ( $attempt instanceof DeploymentAttempt && $attempt->requires_operator_resolution() ) { ?>
			<?php
			if ( is_array( $deployment_action_error ?? null ) && 'resolve' === ( $deployment_action_error['target'] ?? null ) ) {
				\RAN\Admin\Component\AdminNotice::print_text(
					'error',
					(string) $deployment_action_error['message'],
					array(
						'id'         => 'ran-booster-resolve-attention-error',
						'attributes' => array(
							'data-feedback-key' => (string) $deployment_action_error['feedback'],
							'role'              => 'alert',
							'tabindex'          => '-1',
						),
					)
				);
			}
			?>
			<form method="post" action="<?php echo esc_url( $package_settings_url ); ?>" data-ran-booster-submit-busy>
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-resolve-needs-attention' ); ?>
				<input type="hidden" name="ran_booster[action]" value="resolve-needs-attention">
				<input type="hidden" name="ran_booster[attempt_id]" value="<?php echo esc_attr( (string) $item['id'] ); ?>">
				<input type="hidden" name="ran_booster[correlation_id]" value="<?php echo esc_attr( (string) $item['correlation_id'] ); ?>">
				<p><label><input type="checkbox" name="ran_booster[confirm_reviewed]" value="1" required> <?php esc_html_e( 'I have checked the package\'s current state and want to allow another deployment.', 'ran-booster' ); ?></label></p>
				<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Allowing retry…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Allowing retry for this package. This can take a few seconds.', 'ran-booster' ); ?>">
					<?php
					if ( '' === $package_settings_url ) {
						esc_html_e( 'Allow retry', 'ran-booster' );
					} elseif ( 'theme' === $package_type ) {
						esc_html_e( 'Allow retry and return to theme settings', 'ran-booster' );
					} else {
						esc_html_e( 'Allow retry and return to plugin settings', 'ran-booster' );
					}
					?>
				</button>
				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			</form>
		<?php } elseif ( null === $attempt && 'needs_attention' === ( $item['state'] ?? null ) ) { ?>
			<section aria-labelledby="ran-booster-activity-incident-guidance-heading">
				<?php
				$is_multisite     = is_multisite();
				$incident_actions = '';
				if ( 'plugin' === $package_type && current_user_can( $is_multisite ? 'manage_network_plugins' : 'activate_plugins' ) ) {
					$wp_plugins_url    = $is_multisite ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
					$incident_actions .= '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $wp_plugins_url ) . '">' . esc_html__( 'Open WordPress Plugins', 'ran-booster' ) . '</a>';
				} elseif ( 'theme' === $package_type && current_user_can( $is_multisite ? 'manage_network_themes' : 'switch_themes' ) ) {
					$wp_themes_url     = $is_multisite ? network_admin_url( 'themes.php' ) : admin_url( 'themes.php' );
					$incident_actions .= '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $wp_themes_url ) . '">' . esc_html__( 'Open WordPress Themes', 'ran-booster' ) . '</a>';
				}
				if ( '' !== $package_settings_url ) {
					$incident_actions .= '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $package_settings_url ) . '">' . esc_html( $package_settings_label ) . '</a>';
				}
				$incident_next_step = match ( $package_type ) {
					'plugin' => esc_html__( 'Check the installed plugin state on WordPress\'s Plugins screen or review its plugin settings.', 'ran-booster' ),
					'theme'  => esc_html__( 'Check the installed theme state on WordPress\'s Themes screen or review its theme settings.', 'ran-booster' ),
					default  => esc_html__( 'Check the installed package state on WordPress\'s Plugins or Themes screen, or review its package settings.', 'ran-booster' ),
				};
				\RAN\Admin\Component\AdminNotice::print(
					'info',
					'<p>' . esc_html__( 'This entry is a recorded incident. No Booster retry hold is blocking future checks or updates.', 'ran-booster' ) . '</p><p>' . $incident_next_step . '</p>',
					array(
						'title'      => __( 'Next steps', 'ran-booster' ),
						'title_tag'  => 'h4',
						'title_id'   => 'ran-booster-activity-incident-guidance-heading',
						'actions'    => $incident_actions,
						'attributes' => array(
							'data-ran-booster-activity-incident-guidance' => true,
						),
					)
				);
				?>
			</section>
		<?php } ?>
		<?php if ( $attempt instanceof DeploymentAttempt && 'running' === $item['state'] ) { ?>
			<?php
			if ( is_array( $deployment_action_error ?? null ) && 'reconcile' === ( $deployment_action_error['target'] ?? null ) ) {
				\RAN\Admin\Component\AdminNotice::print_text(
					'error',
					(string) $deployment_action_error['message'],
					array(
						'id'         => 'ran-booster-reconcile-worker-error',
						'attributes' => array(
							'data-feedback-key' => (string) $deployment_action_error['feedback'],
							'role'              => 'alert',
							'tabindex'          => '-1',
						),
					)
				);
			}
			?>
			<form method="post" action="" data-ran-booster-submit-busy>
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-reconcile-deployment-worker' ); ?>
				<input type="hidden" name="ran_booster[action]" value="reconcile-deployment-worker">
				<input type="hidden" name="ran_booster[attempt_id]" value="<?php echo esc_attr( (string) $item['id'] ); ?>">
				<input type="hidden" name="ran_booster[correlation_id]" value="<?php echo esc_attr( (string) $item['correlation_id'] ); ?>">
				<p><label><input type="checkbox" name="ran_booster[confirm_stopped]" value="1" required> <?php esc_html_e( 'I have confirmed that the deployment worker has stopped.', 'ran-booster' ); ?></label></p>
				<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Reconciling…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Reconciling the stopped deployment worker. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Reconcile stopped worker', 'ran-booster' ); ?></button>
				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			</form>
		<?php } ?>
		<?php
		// The presenter offers only a lock whose owner record names this attempt and the current lock row (#1333).
		$lock_owner = $deployment_activity['lock_owner'] ?? null;
		if ( is_array( $lock_owner ) && is_string( $lock_owner['token'] ?? null ) && is_int( $lock_owner['started_at'] ?? null ) ) {
			?>
			<form method="post" action="" data-hx-boost="false">
				<?php /* translators: %s: date and time the deployment took the package lock. */ ?>
				<p><?php printf( esc_html__( 'This deployment still holds the package lock it took at %s.', 'ran-booster' ), \RAN\Admin\PackageStatusProjection::site_time_html( $lock_owner['started_at'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></p>
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-release-updater-lock|' . $lock_owner['token'] ); ?>
				<input type="hidden" name="ran_booster[action]" value="release-updater-lock">
				<input type="hidden" name="ran_booster[lock_token]" value="<?php echo esc_attr( $lock_owner['token'] ); ?>">
				<p><label><input type="checkbox" name="ran_booster[confirm_stopped]" value="1" required> <?php esc_html_e( 'I have confirmed that this deployment has stopped.', 'ran-booster' ); ?></label></p>
				<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"><?php esc_html_e( 'Release', 'ran-booster' ); ?></button>
			</form>
		<?php } ?>
	<?php } ?>
</section>
