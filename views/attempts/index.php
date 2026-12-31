<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by views/troubleshooting.php.
 *
 * @var array<string, mixed> $deployment_activity
 * @var array{target: 'runner'|'reconcile'|'resolve', attempt_id: ?int, feedback: string, message: string}|null $deployment_action_error
 * @var string $troubleshooting_base
 */

use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\Feedback\FeedbackFlash;

if ( ! defined( 'WPINC' ) ) {
	die;
}

$items                = is_array( $deployment_activity['items'] ?? null ) ? $deployment_activity['items'] : array();
$filters              = is_array( $deployment_activity['filters'] ?? null ) ? $deployment_activity['filters'] : array();
$filter_options       = is_array( $deployment_activity['filter_options'] ?? null ) ? $deployment_activity['filter_options'] : array();
$filter_state         = is_array( $deployment_activity['filter_state'] ?? null ) ? $deployment_activity['filter_state'] : array();
$unavailable          = true === ( $deployment_activity['unavailable'] ?? false );
$has_cursor           = true === ( $deployment_activity['has_cursor'] ?? false );
$activity_filter_key  = is_string( $deployment_activity['activity_filter_key'] ?? null ) ? $deployment_activity['activity_filter_key'] : '';
$base_url             = $troubleshooting_base . '&panel=activity';
$selected_provider    = is_string( $filter_state['provider'] ?? null ) ? $filter_state['provider'] : '';
$selected_package     = is_string( $filter_state['package'] ?? null ) ? $filter_state['package'] : '';
$selected_activity_id = is_string( $filter_state['activity_id'] ?? null ) ? $filter_state['activity_id'] : '';
if ( '' !== $selected_provider ) {
	$base_url .= '&activity_provider=' . rawurlencode( $selected_provider );
}
if ( '' !== $selected_package ) {
	$base_url .= '&activity_package=' . rawurlencode( $selected_package );
}
if ( '' !== $selected_activity_id ) {
	$base_url .= '&activity_id=' . rawurlencode( $selected_activity_id );
}
$has_active_filters = '' !== $selected_provider || '' !== $selected_package || '' !== $selected_activity_id;
$auto_open_details  = '' !== $selected_activity_id && 1 === count( $items );
$settings_urls      = is_array( $deployment_activity['package_settings_urls'] ?? null )
	? $deployment_activity['package_settings_urls']
	: array();
$display_names      = is_array( $deployment_activity['package_display_names'] ?? null )
	? $deployment_activity['package_display_names']
	: array();
$next               = is_string( $deployment_activity['next_cursor'] ?? null ) ? $deployment_activity['next_cursor'] : null;
$has_queued         = count( array_filter( $items, static fn ( array $item ): bool => 'queued' === ( $item['state'] ?? null ) ) ) > 0;
$state_tones        = array(
	'queued'          => 'pending',
	'running'         => 'pending',
	'succeeded'       => 'ok',
	'updated'         => 'ok',
	'failed'          => 'error',
	'needs_attention' => 'error',
);
$state_labels       = array(
	'queued'          => __( 'Queued', 'ran-booster' ),
	'running'         => __( 'Running', 'ran-booster' ),
	'incomplete'      => __( 'Unconfirmed', 'ran-booster' ),
	'succeeded'       => __( 'Succeeded', 'ran-booster' ),
	'updated'         => __( 'Updated', 'ran-booster' ),
	'failed'          => __( 'Failed', 'ran-booster' ),
	'rejected'        => __( 'Rejected', 'ran-booster' ),
	'skipped'         => __( 'Skipped', 'ran-booster' ),
	'needs_attention' => __( 'Needs attention', 'ran-booster' ),
);
$origin_labels      = array(
	'manual'  => __( 'Manual administrator action', 'ran-booster' ),
	'webhook' => __( 'Repository webhook', 'ran-booster' ),
);
?>
<section class="ran-booster-activity" aria-labelledby="ran-booster-activity-heading" data-ran-booster-activity data-ran-booster-activity-filter="<?php echo esc_attr( $activity_filter_key ); ?>" data-ran-booster-activity-provider="<?php echo esc_attr( $selected_provider ); ?>" data-ran-booster-activity-package="<?php echo esc_attr( $selected_package ); ?>" data-ran-booster-activity-id="<?php echo esc_attr( $selected_activity_id ); ?>" data-ran-booster-activity-has-cursor="<?php echo $has_cursor ? '1' : '0'; ?>" data-ran-booster-activity-unavailable="<?php echo $unavailable ? '1' : '0'; ?>">
	<header class="ran-booster-activity__header">
		<h3 id="ran-booster-activity-heading"><?php esc_html_e( 'Activity', 'ran-booster' ); ?></h3>
		<p><?php esc_html_e( 'Review recorded checks and deployments. Activity is recorded independently of diagnostic logging.', 'ran-booster' ); ?></p>
	</header>
	<?php
	if ( is_string( $deployment_activity['filter_notice'] ?? null ) ) {
		\RAN\Admin\Component\AdminNotice::print_text( 'warning', $deployment_activity['filter_notice'] );
	}
	?>
	<?php if ( $has_queued ) { ?>
		<?php
		// Read WP-Cron state passively only when queued rows render the runner control (never triggers loopback HTTP).
		$wp_cron_status        = is_array( $deployment_activity['wp_cron_status'] ?? null )
			? $deployment_activity['wp_cron_status']
			: \RAN\Troubleshooting\LocalTroubleshootingService::wp_cron_status();
		$disable_wp_cron       = true === ( $wp_cron_status['disable_wp_cron'] ?? false );
		$cron_available        = true === ( $wp_cron_status['cron_array_available'] ?? false );
		$overdue_other         = is_int( $wp_cron_status['overdue_other_count'] ?? null )
			? max( 0, $wp_cron_status['overdue_other_count'] )
			: 0;
		$auto_update_due       = true === ( $wp_cron_status['auto_update_due'] ?? false );
		$auto_update_hooks     = is_array( $wp_cron_status['auto_update_hooks'] ?? null )
			? array_values( array_filter( $wp_cron_status['auto_update_hooks'], 'is_string' ) )
			: array();
		$last_worker_wakeup_at = is_int( $wp_cron_status['last_worker_wakeup_at'] ?? null )
			&& $wp_cron_status['last_worker_wakeup_at'] > 0
			&& $wp_cron_status['last_worker_wakeup_at'] <= 253402300799
			? $wp_cron_status['last_worker_wakeup_at']
			: null;
		$cron_intent           = ( $disable_wp_cron || $overdue_other > 0 || $auto_update_due ) ? 'warning' : 'info';
		$cron_paragraphs       = array(
			$disable_wp_cron
				? '<p>' . sprintf(
					/* translators: %s: DISABLE_WP_CRON constant wrapped in <code> tags. */
					esc_html__( '%s is enabled. Requesting the deployment runner spawns WP-Cron on demand; otherwise an external system cron job must run due events.', 'ran-booster' ),
					'<code>DISABLE_WP_CRON</code>'
				) . '</p>'
				: '<p>' . esc_html__( 'WP-Cron is enabled (WordPress triggers scheduled events automatically on site visits).', 'ran-booster' ) . '</p>',
		);
		if ( null !== $last_worker_wakeup_at ) {
			$cron_paragraphs[] = '<p>' . sprintf(
				/* translators: %s: formatted date and time of the last recorded deployment worker wake-up. */
				esc_html__( 'Last recorded deployment worker wake-up: %s.', 'ran-booster' ),
				\RAN\Admin\PackageStatusProjection::site_time_html( $last_worker_wakeup_at )
			) . '</p>';
		}
		if ( $cron_available ) {
			$cron_paragraphs[] = $overdue_other > 0
				? '<p>' . esc_html(
					sprintf(
						/* translators: %d: number of overdue non-Booster WP-Cron tasks. */
						_n(
							'%d overdue non-Booster WP-Cron task is also due and may run when you request the deployment runner.',
							'%d overdue non-Booster WP-Cron tasks are also due and may run when you request the deployment runner.',
							$overdue_other,
							'ran-booster'
						),
						$overdue_other
					)
				) . '</p>'
				: '<p>' . esc_html__( 'No overdue non-Booster WP-Cron tasks are currently due.', 'ran-booster' ) . '</p>';
			if ( $auto_update_due ) {
				if ( array( 'wp_version_check' ) === $auto_update_hooks ) {
					$cron_paragraphs[] = '<p>' . sprintf(
						/* translators: 1: wp_version_check hook wrapped in <code> tags, 2: wp_maybe_auto_update hook wrapped in <code> tags. */
						esc_html__( '%1$s is currently due and can trigger %2$s, so requesting the deployment runner may also run WordPress automatic updates.', 'ran-booster' ),
						'<code>wp_version_check</code>',
						'<code>wp_maybe_auto_update</code>'
					) . '</p>';
				} elseif ( array( 'wp_maybe_auto_update' ) === $auto_update_hooks ) {
					$cron_paragraphs[] = '<p>' . sprintf(
						/* translators: %s: wp_maybe_auto_update hook name wrapped in <code> tags. */
						esc_html__( '%s is currently due, so requesting the deployment runner may also trigger WordPress automatic updates.', 'ran-booster' ),
						'<code>wp_maybe_auto_update</code>'
					) . '</p>';
				} else {
					$cron_paragraphs[] = '<p>' . sprintf(
						/* translators: 1: wp_maybe_auto_update hook wrapped in <code> tags, 2: wp_version_check hook wrapped in <code> tags. */
						esc_html__( 'WordPress automatic update checks (%1$s and %2$s) are currently due, so requesting the deployment runner may also trigger WordPress automatic updates.', 'ran-booster' ),
						'<code>wp_maybe_auto_update</code>',
						'<code>wp_version_check</code>'
					) . '</p>';
				}
			}
		} else {
			$cron_paragraphs[] = '<p>' . esc_html__( 'WordPress cron schedule details are unavailable in this environment.', 'ran-booster' ) . '</p>';
		}
		?>
		<form method="post" data-ran-booster-activity-runner data-ran-booster-submit-busy>
			<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-request-deployment-runner' ); ?>
			<input type="hidden" name="ran_booster[action]" value="request-deployment-runner">
			<button type="submit" name="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" aria-describedby="ran-booster-activity-cron-status" data-ran-booster-busy-label="<?php esc_attr_e( 'Requesting…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Requesting the deployment runner. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Request deployment runner', 'ran-booster' ); ?></button>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
		</form>
		<?php
		\RAN\Admin\Component\AdminNotice::print(
			$cron_intent,
			implode( '', $cron_paragraphs ),
			array(
				'id'         => 'ran-booster-activity-cron-status',
				'title'      => __( 'WP-Cron status before running', 'ran-booster' ),
				'attributes' => array(
					'data-ran-booster-activity-cron-status' => true,
				),
			)
		);
		if ( is_array( $deployment_action_error ?? null ) && 'runner' === ( $deployment_action_error['target'] ?? null ) ) {
			\RAN\Admin\Component\AdminNotice::print_text(
				'error',
				(string) $deployment_action_error['message'],
				array(
					'id'         => 'ran-booster-deployment-runner-error',
					'attributes' => array(
						'data-feedback-key' => (string) $deployment_action_error['feedback'],
						'role'              => 'alert',
						'tabindex'          => '-1',
					),
				)
			);
		}
		?>
	<?php } ?>
	<div class="ran-booster-collection">
	<div class="ran-booster-package-list-controls ran-booster-collection__toolbar">
		<form class="ran-booster-package-list-filters" method="get">
			<input type="hidden" name="page" value="ran-booster">
			<input type="hidden" name="tab" value="troubleshooting">
			<input type="hidden" name="panel" value="activity">
			<label class="screen-reader-text" for="ran-booster-activity-provider"><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></label>
			<select id="ran-booster-activity-provider" name="activity_provider">
				<option value=""><?php esc_html_e( 'All Git providers', 'ran-booster' ); ?></option>
				<?php foreach ( $filter_options['providers'] ?? array() as $option ) { ?>
					<?php if ( is_array( $option ) && is_string( $option['value'] ?? null ) && is_string( $option['label'] ?? null ) ) { ?>
						<option value="<?php echo esc_attr( $option['value'] ); ?>" <?php selected( $option['value'], $selected_provider ); ?>><?php echo esc_html( $option['label'] ); ?></option>
					<?php } ?>
				<?php } ?>
			</select>
			<label class="screen-reader-text" for="ran-booster-activity-package"><?php esc_html_e( 'Activity subject', 'ran-booster' ); ?></label>
			<select id="ran-booster-activity-package" name="activity_package">
				<option value=""><?php esc_html_e( 'All subjects', 'ran-booster' ); ?></option>
				<?php foreach ( $filter_options['packages'] ?? array() as $option ) { ?>
					<?php if ( is_array( $option ) && is_string( $option['value'] ?? null ) && is_string( $option['label'] ?? null ) ) { ?>
						<option value="<?php echo esc_attr( $option['value'] ); ?>" <?php selected( $option['value'], $selected_package ); ?>><?php echo esc_html( $option['label'] ); ?></option>
					<?php } ?>
				<?php } ?>
			</select>
			<label class="screen-reader-text" for="ran-booster-activity-id"><?php esc_html_e( 'Activity ID', 'ran-booster' ); ?></label>
			<input id="ran-booster-activity-id" class="ran-booster-activity__id-filter" type="search" name="activity_id" value="<?php echo esc_attr( $selected_activity_id ); ?>" placeholder="<?php esc_attr_e( 'Activity ID (32-char hex)', 'ran-booster' ); ?>" maxlength="64" spellcheck="false" autocomplete="off" autocapitalize="off">
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>"><?php esc_html_e( 'Filter', 'ran-booster' ); ?></button>
			<?php if ( $has_active_filters ) { ?>
				<a class="ran-booster-package-list-filters__clear" href="<?php echo esc_url( $troubleshooting_base . '&panel=activity' ); ?>"><?php esc_html_e( 'Clear filters', 'ran-booster' ); ?></a>
			<?php } ?>
		</form>
	</div>
	<?php if ( $unavailable ) { ?>
		<?php \RAN\Admin\Component\AdminNotice::print_text( 'error', __( 'Activity is temporarily unavailable.', 'ran-booster' ) ); ?>
	<?php } elseif ( array() === $items && $has_cursor ) { ?>
		<p class="ran-booster-collection__empty" data-ran-booster-activity-exhausted><?php esc_html_e( 'No older activity is available.', 'ran-booster' ); ?></p>
	<?php } elseif ( array() === $items && '' !== $selected_activity_id ) { ?>
		<p class="ran-booster-collection__empty"><?php esc_html_e( 'No retained activity matches that Activity ID. It may have been pruned, or clear filters to view other recorded activity.', 'ran-booster' ); ?></p>
	<?php } elseif ( array() === $items && $has_active_filters ) { ?>
		<p class="ran-booster-collection__empty"><?php esc_html_e( 'No activity matches these filters.', 'ran-booster' ); ?></p>
	<?php } elseif ( array() === $items ) { ?>
		<p class="ran-booster-collection__empty"><?php esc_html_e( 'No activity has been recorded yet.', 'ran-booster' ); ?></p>
	<?php } else { ?>
		<div class="ran-booster-data-table-wrap ran-booster-attempt-table" role="region" tabindex="0" aria-label="<?php esc_attr_e( 'Recorded checks and deployments', 'ran-booster' ); ?>">
			<table class="ran-booster-data-table ran-booster-attempt-list" data-ran-booster-activity-list>
				<caption class="screen-reader-text"><?php esc_html_e( 'Recorded checks and deployments', 'ran-booster' ); ?></caption>
				<thead>
				<tr>
					<th scope="col" class="ran-booster-attempt-table__time"><?php esc_html_e( 'Time', 'ran-booster' ); ?></th>
					<th scope="col" class="ran-booster-attempt-table__subject"><?php esc_html_e( 'Subject', 'ran-booster' ); ?></th>
					<th scope="col" class="ran-booster-attempt-table__source"><?php esc_html_e( 'Source', 'ran-booster' ); ?></th>
					<th scope="col" class="ran-booster-attempt-table__activity"><?php esc_html_e( 'Activity', 'ran-booster' ); ?></th>
					<th scope="col" class="ran-booster-attempt-table__outcome"><?php esc_html_e( 'Outcome', 'ran-booster' ); ?></th>
				</tr>
				</thead>
			<?php
			foreach ( $items as $item ) {
				$recorded_check   = 'activity' === ( $item['record_source'] ?? '' );
				$state            = (string) ( $item['state'] ?? '' );
				$project_label    = (string) ( $item['package_slug'] ?? '' );
				$package_type     = (string) ( $item['package_type'] ?? '' );
				$provider_code    = is_string( $item['provider'] ?? null ) ? $item['provider'] : '';
				$provider_label   = (string) ( $item['provider_label'] ?? $provider_code );
				$subject_identity = (string) ( $item['subject_identity'] ?? $project_label );
				$summary          = $recorded_check
					? DeploymentOutcomeMessage::for_activity_html(
						$state,
						(string) ( $item['reason'] ?? '' ),
						(string) ( $item['message'] ?? '' ),
						$provider_code,
						$package_type,
						$subject_identity
					)
					: DeploymentOutcomeMessage::for_code_html( (string) ( $item['outcome_code'] ?? 'pending' ), $item['outcome_facts'] ?? null, $provider_label );
				$subject_display  = is_string( $display_names[ $package_type ][ $subject_identity ] ?? null ) && '' !== $display_names[ $package_type ][ $subject_identity ]
					? $display_names[ $package_type ][ $subject_identity ]
					: ( is_string( $display_names[ $package_type ][ $project_label ] ?? null ) && '' !== $display_names[ $package_type ][ $project_label ]
						? $display_names[ $package_type ][ $project_label ]
						: $subject_identity );
				$addon_slug       = null;
				$addon_reason     = null;
				if ( $recorded_check && \RAN\Activity\ActivityStore::ADDON_REPORT_PURPOSE === ( $item['operation'] ?? '' ) ) {
					$raw_facts = is_string( $item['facts'] ?? null ) && strlen( $item['facts'] ) <= 4096 ? json_decode( $item['facts'], true ) : null;
					if ( is_array( $raw_facts ) && is_string( $raw_facts['addon_slug'] ?? null ) && \RAN\Activity\ActivityStore::valid_addon_slug( $raw_facts['addon_slug'] ) ) {
						$addon_slug = $raw_facts['addon_slug'];
					}
					if ( is_string( $item['reason'] ?? null ) && in_array( $item['reason'], \RAN\Activity\ActivityStore::ADDON_REPORT_REASONS, true ) ) {
						$addon_reason = DeploymentOutcomeMessage::for_activity( $state, $item['reason'] );
					}
				}
				$subject_label = match ( $package_type ) {
					'plugin' => __( 'Plugin', 'ran-booster' ) . ': ' . $subject_display,
					'theme' => __( 'Theme', 'ran-booster' ) . ': ' . $subject_display,
					'provider' => $provider_label,
					'site' => null !== $addon_slug ? __( 'Add-on', 'ran-booster' ) . ': ' . $addon_slug : __( 'This site', 'ran-booster' ),
					default => $provider_label . ' · ' . __( 'Repository', 'ran-booster' ) . ': ' . $subject_identity,
				};
				$package_settings_url   = is_string( $settings_urls[ $package_type ][ $subject_identity ] ?? null )
					? $settings_urls[ $package_type ][ $subject_identity ]
					: ( is_string( $settings_urls[ $package_type ][ $project_label ] ?? null )
						? $settings_urls[ $package_type ][ $project_label ]
						: '' );
				$package_settings_label = 'theme' === $package_type
					? __( 'Open theme settings', 'ran-booster' )
					: __( 'Open plugin settings', 'ran-booster' );
				$activity_operation     = is_string( $item['operation'] ?? null ) ? trim( $item['operation'] ) : '';
				$activity_icon          = \RAN\Admin\Component\AdminIcon::for_operation(
					$activity_operation,
					! $recorded_check ? ( is_string( $item['source'] ?? null ) ? $item['source'] : '' ) : null
				);
				$activity_label         = match ( $activity_operation ) {
					'addon.report' => __( 'Add-on report', 'ran-booster' ),
					'blueprint.apply' => __( 'Blueprint apply', 'ran-booster' ),
					'blueprint.export' => __( 'Blueprint export', 'ran-booster' ),
					'branch.check' => __( 'Branch check', 'ran-booster' ),
					'package.adopt' => __( 'Connect package', 'ran-booster' ),
					'package.install' => __( 'Install release', 'ran-booster' ),
					'package.switch' => __( 'Switch to releases', 'ran-booster' ),
					'package.switch_to_branch' => __( 'Switch to branch', 'ran-booster' ),
					'release.check' => __( 'Release check', 'ran-booster' ),
					'workflow.assessment' => __( 'Workflow assessment', 'ran-booster' ),
					default => ucfirst( str_replace( array( '.', '_' ), ' ', (string) ( $item['operation'] ?? '' ) ) ),
				};
				$details_activity = null !== $addon_reason
					? sprintf(
						/* translators: 1: activity name, 2: translated add-on failure reason. */
						_x( '%1$s: %2$s', 'activity name and add-on failure reason', 'ran-booster' ),
						$activity_label,
						$addon_reason
					)
					: $activity_label;
				$recorded_datetime = \RAN\Admin\PackageStatusProjection::format_site_datetime( (string) ( $item['created_at'] ?? '' ) );
				$details_label     = sprintf(
					/* translators: 1: activity subject, 2: activity name, 3: recorded time. Gives each row's disclosure a distinct accessible name. */
					__( 'View details: %1$s, %2$s, %3$s', 'ran-booster' ),
					$subject_label,
					$details_activity,
					$recorded_datetime
				);
				$attempt_detail_url = '';
				$review_context     = '';
				if ( ! $recorded_check && 'needs_attention' === $state && '' === trim( (string) ( $item['resolved_at'] ?? '' ) ) && current_user_can( 'manage_options' ) ) {
					$attempt_id     = is_int( $item['id'] ?? null ) ? $item['id'] : ( is_string( $item['id'] ?? null ) && ctype_digit( $item['id'] ) ? (int) $item['id'] : 0 );
					$correlation_id = is_string( $item['correlation_id'] ?? null ) ? $item['correlation_id'] : '';
					if ( $attempt_id > 0 && 1 === preg_match( '/\A[a-f0-9]{32}\z/', $correlation_id ) ) {
						$attempt_detail_url = FeedbackFlash::activity_url()
							. '&attempt=' . rawurlencode( (string) $attempt_id )
							. '&reference=' . rawurlencode( $correlation_id );
						$review_context     = sprintf(
							/* translators: 1: activity subject, 2: recorded time. Appended as screen-reader context to "Review and allow retry". */
							__( ': %1$s, %2$s', 'ran-booster' ),
							$subject_label,
							$recorded_datetime
						);
					}
				}
				?>
				<tbody class="ran-booster-attempt-row<?php echo $auto_open_details ? ' ran-booster-attempt-row--matched' : ''; ?>" data-ran-booster-activity-row="<?php echo esc_attr( (string) ( $item['activity_record_id'] ?? '' ) ); ?>"<?php echo $auto_open_details ? ' data-ran-booster-activity-matched="1"' : ''; ?>>
					<tr class="ran-booster-attempt-row__summary">
						<td class="ran-booster-attempt-row__time" data-label="<?php esc_attr_e( 'Time', 'ran-booster' ); ?>"><?php echo \RAN\Admin\PackageStatusProjection::site_time_html( (string) ( $item['created_at'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></td>
						<td class="ran-booster-attempt-row__package" data-label="<?php esc_attr_e( 'Subject', 'ran-booster' ); ?>">
						<?php
						if ( '' !== $package_settings_url ) {
							?>
							<a href="<?php echo esc_url( $package_settings_url ); ?>"><?php echo esc_html( $subject_label ); ?></a>
							<?php
						} else {
							?>
							<?php echo esc_html( $subject_label ); ?><?php } ?></td>
						<td class="ran-booster-attempt-row__source" data-label="<?php esc_attr_e( 'Source', 'ran-booster' ); ?>"><?php echo esc_html( $recorded_check ? ( 'site' === $package_type ? __( 'Booster Core', 'ran-booster' ) : $provider_label ) : __( 'Branch deployment', 'ran-booster' ) ); ?></td>
						<td data-label="<?php esc_attr_e( 'Activity', 'ran-booster' ); ?>"><span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php \RAN\Admin\Component\AdminIcon::print( $activity_icon, 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( $activity_label ); ?></span></span></td>
						<td data-label="<?php esc_attr_e( 'Outcome', 'ran-booster' ); ?>"><span class="ran-booster-attempt-row__outcome"><?php $outcome_label = $state_labels[ $state ] ?? ( $recorded_check ? __( 'Unknown', 'ran-booster' ) : $state ); ?><?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $outcome_label, \RAN\Admin\Component\StatusBadge::intent_for( $state_tones[ $state ] ?? '' ), array( 'class' => 'ran-booster-deployment-state ran-booster-deployment-state--' . (string) $state ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?><?php if ( $recorded_check ) { ?>
							<span class="ran-booster-attempt-row__message"><?php echo wp_kses( $summary, array( 'a' => array( 'href' => true ) ) ); ?></span>
						<?php } elseif ( '' !== $attempt_detail_url ) { ?>
							<span class="ran-booster-attempt-row__message"><a href="<?php echo esc_url( $attempt_detail_url ); ?>"><?php esc_html_e( 'Review and allow retry', 'ran-booster' ); ?><span class="screen-reader-text"><?php echo esc_html( $review_context ); ?></span></a></span>
						<?php } ?></span></td>
					</tr>
					<?php
					$row_reconcile_error = ! $recorded_check
						&& is_array( $deployment_action_error ?? null )
						&& 'reconcile' === ( $deployment_action_error['target'] ?? null )
						&& (int) ( $item['id'] ?? 0 ) === ( $deployment_action_error['attempt_id'] ?? null );
					?>
					<tr class="ran-booster-attempt-row__details-row">
						<td colspan="5" class="ran-booster-attempt-row__details-cell">
							<?php ob_start(); ?>
								<?php if ( $recorded_check ) { ?>
									<dl class="ran-booster-activity__details">
										<div><dt><?php esc_html_e( 'Reported by', 'ran-booster' ); ?></dt><dd><?php echo esc_html( 'core' === ( $item['provenance'] ?? '' ) ? __( 'Recorded by Core', 'ran-booster' ) : __( 'Reported by Git provider', 'ran-booster' ) ); ?></dd></div>
										<?php
										$activity_fields = array(
											'stage'       => __( 'Last recorded stage', 'ran-booster' ),
											'reason'      => __( 'Reason', 'ran-booster' ),
											'remediation' => __( 'Remediation', 'ran-booster' ),
											'correlation' => __( 'Activity ID', 'ran-booster' ),
										);
										if ( 'incomplete' !== $state ) {
											$activity_fields['completed_at'] = __( 'Completed (UTC)', 'ran-booster' );
										}
										foreach ( $activity_fields as $key => $label ) {
											?>
											<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( (string) ( $item[ $key ] ?? '' ) ); ?></dd></div>
										<?php } ?>
										<?php foreach ( DeploymentOutcomeMessage::activity_facts( $item['facts'] ?? null ) as $fact_label => $fact_value ) { ?>
											<div><dt><?php echo esc_html( $fact_label ); ?></dt><dd><?php echo esc_html( $fact_value ); ?></dd></div>
										<?php } ?>
										<?php if ( is_string( $item['source_reference'] ?? null ) ) { ?>
											<div><dt><?php echo esc_html( (string) ( $deployment_activity['failure_reference_label'] ?? '' ) ); ?></dt><dd><?php echo esc_html( (string) $item['provider_label'] ); ?>: <code><?php echo esc_html( $item['source_reference'] ); ?></code></dd></div>
										<?php } ?>
									</dl>
									<?php
									$is_recorded_incident = 'needs_attention' === $state
										|| (
											'incomplete' === $state
											&& '' !== trim( (string) ( $item['stage'] ?? '' ) )
											&& ! in_array( $item['operation'] ?? '', array( 'branch.check', 'release.check', 'workflow.assessment' ), true )
										);
									if ( $is_recorded_incident ) {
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
												'title'   => __( 'Next steps', 'ran-booster' ),
												'actions' => $incident_actions,
												'attributes' => array(
													'data-ran-booster-activity-incident-guidance' => true,
												),
											)
										);
									}
									?>
								<?php } else { ?>
									<?php
									$deployment_summary_allowed = array(
										'a'    => array( 'href' => true ),
										'time' => array(
											'datetime' => true,
											'data-ran-booster-rate-limit' => true,
										),
									);
									?>
								<dl class="ran-booster-activity__details">
									<div><dt><?php echo esc_html( in_array( $state, array( 'failed', 'needs_attention' ), true ) ? __( 'Failure reason', 'ran-booster' ) : __( 'Outcome', 'ran-booster' ) ); ?></dt><dd><?php echo wp_kses( $summary, $deployment_summary_allowed ); ?></dd></div>
									<?php if ( is_array( $item['cause'] ?? null ) && is_string( $item['cause']['code'] ?? null ) ) { ?>
										<div><dt><?php esc_html_e( 'Cause', 'ran-booster' ); ?></dt><dd><?php echo 'outcome' === ( $item['cause']['kind'] ?? null ) ? wp_kses_post( DeploymentOutcomeMessage::for_code_html( $item['cause']['code'] ) ) : '<code>' . esc_html( $item['cause']['code'] ) . '</code>'; ?></dd></div>
									<?php } ?>
									<?php foreach ( DeploymentOutcomeMessage::activity_facts( $item['facts'] ?? null ) as $fact_label => $fact_value ) { ?>
										<div><dt><?php echo esc_html( $fact_label ); ?></dt><dd><?php echo esc_html( $fact_value ); ?></dd></div>
									<?php } ?>
									<?php if ( is_string( $item['source_reference'] ?? null ) ) { ?>
										<div><dt><?php echo esc_html( (string) ( $deployment_activity['failure_reference_label'] ?? '' ) ); ?></dt><dd><?php echo esc_html( (string) $item['provider_label'] ); ?>: <code><?php echo esc_html( $item['source_reference'] ); ?></code></dd></div>
									<?php } ?>
									<div><dt><?php esc_html_e( 'Activity ID', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( (string) ( $item['correlation_id'] ?? '' ) ); ?></code></dd></div>
									<div><dt><?php esc_html_e( 'Package', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $project_label ); ?> (<?php echo esc_html( (string) ( $item['package_type'] ?? '' ) ); ?>)</dd></div>
									<div><dt><?php esc_html_e( 'Origin', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $origin_labels[ $item['source'] ?? '' ] ?? (string) ( $item['source'] ?? '' ) ); ?></dd></div>
									<div><dt><?php esc_html_e( 'Requested branch or commit', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( (string) ( $item['requested_ref'] ?? '' ) ); ?></code></dd></div>
									<div><dt><?php esc_html_e( 'Resolved reference', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( (string) ( $item['resolved_ref'] ?? __( 'Not resolved', 'ran-booster' ) ) ); ?></code></dd></div>
									<div><dt><?php esc_html_e( 'Mutation began', 'ran-booster' ); ?></dt><dd><?php echo is_string( $item['mutation_started_at'] ?? null ) && '' !== $item['mutation_started_at'] ? \RAN\Admin\PackageStatusProjection::site_time_html( $item['mutation_started_at'] ) : esc_html__( 'No', 'ran-booster' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd></div>
									<div><dt><?php esc_html_e( 'Finished', 'ran-booster' ); ?></dt><dd><?php echo is_string( $item['finished_at'] ?? null ) && '' !== $item['finished_at'] ? \RAN\Admin\PackageStatusProjection::site_time_html( $item['finished_at'] ) : esc_html__( 'Not finished', 'ran-booster' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd></div>
									<?php if ( null !== ( $item['resolved_at'] ?? null ) && null !== ( $item['resolved_by'] ?? null ) ) { ?>
										<div><dt><?php esc_html_e( 'Operator review', 'ran-booster' ); ?></dt><dd><?php printf( /* translators: 1: review date and time, 2: WordPress user ID. */ esc_html__( 'Resolved %1$s by user #%2$d', 'ran-booster' ), \RAN\Admin\PackageStatusProjection::site_time_html( (string) $item['resolved_at'] ), (int) $item['resolved_by'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></dd></div>
									<?php } ?>
									<?php if ( '' !== $package_settings_url ) { ?>
										<div><dt><?php esc_html_e( 'Package settings', 'ran-booster' ); ?></dt><dd><a href="<?php echo esc_url( $package_settings_url ); ?>"><?php echo esc_html( $package_settings_label ); ?></a></dd></div>
									<?php } ?>
								</dl>
									<?php if ( 'running' === $state ) { ?>
										<?php
										if ( $row_reconcile_error && is_array( $deployment_action_error ?? null ) ) {
											\RAN\Admin\Component\AdminNotice::print_text(
												'error',
												(string) $deployment_action_error['message'],
												array(
													'id' => 'ran-booster-reconcile-worker-error-' . (int) $item['id'],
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
										<input type="hidden" name="ran_booster[correlation_id]" value="<?php echo esc_attr( (string) ( $item['correlation_id'] ?? '' ) ); ?>">
										<p><label><input type="checkbox" name="ran_booster[confirm_stopped]" value="1" required> <?php esc_html_e( 'I have confirmed that the deployment worker has stopped.', 'ran-booster' ); ?></label></p>
										<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Reconciling…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Reconciling the stopped deployment worker. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Reconcile stopped worker', 'ran-booster' ); ?></button>
										<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
									</form>
								<?php } ?>
								<?php } ?>
							<?php
							\RAN\Admin\Component\AdminDisclosure::print(
								'activity-details',
								__( 'View details', 'ran-booster' ),
								(string) ob_get_clean(),
								array(
									'open'               => $row_reconcile_error || $auto_open_details,
									'classes'            => array( 'ran-booster-attempt-row__details' ),
									'summary_aria_label' => $details_label,
								)
							);
							?>
						</td>
					</tr>
				</tbody>
			<?php } ?>
			</table>
		</div>
	<?php } ?>
	<?php if ( ( ! $unavailable && $has_cursor ) || null !== $next ) { ?>
		<div class="ran-booster-provider-table-navigation">
			<?php if ( ! $unavailable && $has_cursor ) { ?>
				<p><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $base_url ); ?>"><?php esc_html_e( 'View latest activity', 'ran-booster' ); ?></a></p>
			<?php } ?>
			<?php if ( null !== $next ) { ?>
				<p data-ran-booster-activity-load-older-wrap><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" data-ran-booster-activity-load-older href="<?php echo esc_url( $base_url . '&before=' . rawurlencode( $next ) ); ?>"><?php esc_html_e( 'View older activity', 'ran-booster' ); ?></a></p>
				<p data-ran-booster-activity-progress hidden><?php esc_html_e( 'Loading older activity…', 'ran-booster' ); ?></p>
				<?php
				\RAN\Admin\Component\AdminNotice::print_text(
					'error',
					__( 'Older activity could not be loaded. Try again.', 'ran-booster' ),
					array(
						'attributes' => array(
							'data-ran-booster-activity-error' => true,
							'tabindex' => '-1',
							'hidden'   => true,
						),
					)
				);
				?>
				<p class="screen-reader-text" data-ran-booster-activity-announcement role="status" aria-live="polite"></p>
			<?php } ?>
		</div>
	<?php } ?>
	</div>
</section>
