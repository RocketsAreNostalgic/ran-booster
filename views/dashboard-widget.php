<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.
/**
 * Minimal, strictly read-only WordPress Dashboard status widget view.
 *
 * @var array{
 *     alerts: list<array{id: string, severity: 'warning'|'error', message: string, action_label: string, action_context: string, url: string}>,
 *     alert_tone: 'warning'|'error'|null,
 *     inventory: array{plugins: ?int, themes: ?int},
 *     activity: array{available: bool, records: list<array{operation: string, operation_label: string, package_name: ?string, package_url: ?string, status: string, sort_at: string, time: string, time_datetime: ?string}>},
 *     overview_url: string,
 *     plugins_url: string,
 *     themes_url: string,
 *     activity_url: string,
 *     version: string
 * } $dashboard_widget
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

$alerts       = $dashboard_widget['alerts'] ?? array();
$alert_tone   = $dashboard_widget['alert_tone'] ?? null;
$inventory    = $dashboard_widget['inventory'] ?? array(
	'plugins' => null,
	'themes'  => null,
);
$activity     = $dashboard_widget['activity'] ?? array(
	'available' => false,
	'records'   => array(),
);
$records      = array_slice( is_array( $activity['records'] ?? null ) ? $activity['records'] : array(), 0, 3 );
$overview_url = (string) ( $dashboard_widget['overview_url'] ?? '' );
$plugins_url  = (string) ( $dashboard_widget['plugins_url'] ?? '' );
$themes_url   = (string) ( $dashboard_widget['themes_url'] ?? '' );
$activity_url = (string) ( $dashboard_widget['activity_url'] ?? '' );
$version      = trim( (string) ( $dashboard_widget['version'] ?? '' ) );

$plugin_count       = $inventory['plugins'] ?? null;
$theme_count        = $inventory['themes'] ?? null;
$plugin_count_text  = null === $plugin_count ? __( 'Unknown', 'ran-booster' ) : (string) $plugin_count;
$theme_count_text   = null === $theme_count ? __( 'Unknown', 'ran-booster' ) : (string) $theme_count;
$plugin_count_class = null === $plugin_count ? ' is-unknown' : ( 0 === $plugin_count ? ' is-muted' : '' );
$theme_count_class  = null === $theme_count ? ' is-unknown' : ( 0 === $theme_count ? ' is-muted' : '' );

$state_tones  = array(
	'queued'          => 'pending',
	'running'         => 'pending',
	'succeeded'       => 'ok',
	'updated'         => 'ok',
	'failed'          => 'error',
	'needs_attention' => 'error',
);
$stripe_tones = array(
	'queued'          => 'pending',
	'running'         => 'pending',
	'incomplete'      => 'warning',
	'partial'         => 'warning',
	'needs_review'    => 'warning',
	'warning'         => 'warning',
	'succeeded'       => 'ok',
	'updated'         => 'ok',
	'failed'          => 'error',
	'needs_attention' => 'error',
);
$state_labels = array(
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
?>
<div class="ran-booster-dash">
	<?php if ( array() !== $alerts && null !== $alert_tone ) { ?>
		<div class="ran-booster-dash__alert<?php echo 'error' === $alert_tone ? ' is-error' : ''; ?>" role="region" aria-label="<?php esc_attr_e( 'Booster alerts', 'ran-booster' ); ?>">
			<?php echo \RAN\Admin\Component\NoticeIcon::status_markup( $alert_tone, 'rbd-ai', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- NoticeIcon::status_markup() escapes every attribute and path. ?>
			<ul>
				<?php foreach ( $alerts as $alert ) { ?>
					<li>
						<span><?php echo esc_html( $alert['message'] ); ?></span>
						<a href="<?php echo esc_url( $alert['url'] ); ?>">
							<?php echo esc_html( $alert['action_label'] ); ?>
							<?php if ( '' !== $alert['action_context'] ) { ?>
								<span class="screen-reader-text"> <?php echo esc_html( $alert['action_context'] ); ?></span>
							<?php } ?>
						</a>
					</li>
				<?php } ?>
			</ul>
		</div>
	<?php } ?>

	<div class="ran-booster-dash__tiles">
		<a href="<?php echo esc_url( $plugins_url ); ?>">
			<span class="rbd-th">
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true" focusable="false"><path d="M10.5 4v4h3V4H15v4h1.25c.69 0 1.25.56 1.25 1.25V12c0 2.66-1.89 4.88-4.4 5.39V20h-2.2v-2.61C8.39 16.88 6.5 14.66 6.5 12V9.25C6.5 8.56 7.06 8 7.75 8H9V4h1.5z"/></svg>
				<span><?php esc_html_e( 'Plugins', 'ran-booster' ); ?></span>
			</span>
			<span class="rbd-tf">
				<span class="rbd-c<?php echo esc_attr( $plugin_count_class ); ?>"><?php echo esc_html( $plugin_count_text ); ?></span>
				<span class="rbd-ar" aria-hidden="true">&rarr;</span>
			</span>
		</a>
		<a href="<?php echo esc_url( $themes_url ); ?>">
			<span class="rbd-th">
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true" focusable="false"><path d="M12 3a9 9 0 0 0 0 18h1.5a2.5 2.5 0 0 0 0-5H12a1 1 0 0 1 0-2h4a5 5 0 0 0 0-10h-4zm-4.5 7.5a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5zm3-3a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5zm4.5 0a1.25 1.25 0 1 1 0-2.5 1.25 1.25 0 0 1 0 2.5z"/></svg>
				<span><?php esc_html_e( 'Themes', 'ran-booster' ); ?></span>
			</span>
			<span class="rbd-tf">
				<span class="rbd-c<?php echo esc_attr( $theme_count_class ); ?>"><?php echo esc_html( $theme_count_text ); ?></span>
				<span class="rbd-ar" aria-hidden="true">&rarr;</span>
			</span>
		</a>
	</div>

	<div>
		<h3><?php esc_html_e( 'Recent Activity', 'ran-booster' ); ?></h3>
		<?php if ( empty( $activity['available'] ) ) { ?>
			<p class="ran-booster-dash__empty">
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: 1: opening link tag to Booster Overview, 2: closing link tag. */
						esc_html__( 'Activity is unavailable. %1$sOpen Booster Overview%2$s to check site status.', 'ran-booster' ),
						'<a href="' . esc_url( $overview_url ) . '">',
						'</a>'
					)
				);
				?>
			</p>
		<?php } elseif ( array() === $records ) { ?>
			<p class="ran-booster-dash__empty">
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: 1: opening link tag to Booster Overview, 2: closing link tag. */
						esc_html__( 'No recent activity yet. %1$sOpen Booster Overview%2$s to get started.', 'ran-booster' ),
						'<a href="' . esc_url( $overview_url ) . '">',
						'</a>'
					)
				);
				?>
			</p>
		<?php } else { ?>
			<ul class="ran-booster-dash__activity">
				<?php
				foreach ( $records as $record ) {
					$state            = is_string( $record['status'] ?? null ) ? $record['status'] : '';
					$record_time      = is_string( $record['time'] ?? null ) ? $record['time'] : '';
					$record_datetime  = is_string( $record['time_datetime'] ?? null ) ? $record['time_datetime'] : '';
					$record_raw_sort  = is_string( $record['sort_at'] ?? null ) ? $record['sort_at'] : '';
					$record_pkg_name  = is_string( $record['package_name'] ?? null ) ? $record['package_name'] : '';
					$record_pkg_url   = is_string( $record['package_url'] ?? null ) ? $record['package_url'] : '';
					$record_operation = is_string( $record['operation_label'] ?? null ) && '' !== $record['operation_label']
						? $record['operation_label']
						: \RAN\Admin\OnboardingPresenter::operation_label( is_string( $record['operation'] ?? null ) ? $record['operation'] : '' );
					?>
					<li data-ran-booster-activity-tone="<?php echo esc_attr( $stripe_tones[ $state ] ?? 'neutral' ); ?>">
						<div class="rbd-ah">
							<?php if ( '' !== $record_time ) { ?>
								<?php if ( '' !== $record_datetime ) { ?>
									<time class="rbd-at" datetime="<?php echo esc_attr( $record_datetime ); ?>"><?php echo esc_html( $record_time ); ?></time>
								<?php } else { ?>
									<span class="rbd-at"><?php echo esc_html( $record_time ); ?></span>
								<?php } ?>
							<?php } elseif ( '' !== $record_raw_sort ) { ?>
								<?php echo \RAN\Admin\PackageStatusProjection::site_time_html( $record_raw_sort, 'rbd-at' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?>
							<?php } else { ?>
								<span class="rbd-at"></span>
							<?php } ?>
							<?php echo \RAN\Admin\Component\StatusBadge::markup( $state_labels[ $state ] ?? __( 'Unknown', 'ran-booster' ), $state_tones[ $state ] ?? 'neutral' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge::markup() escapes every value. ?>
						</div>
						<div class="rbd-am">
							<?php if ( '' !== $record_pkg_name ) { ?>
								<?php if ( '' !== $record_pkg_url ) { ?>
									<a class="rbd-ap" href="<?php echo esc_url( $record_pkg_url ); ?>"><?php echo esc_html( $record_pkg_name ); ?></a>
								<?php } else { ?>
									<span class="rbd-ap"><?php echo esc_html( $record_pkg_name ); ?></span>
								<?php } ?>
							<?php } ?>
							<?php if ( '' !== $record_operation ) { ?>
								<span class="rbd-ao"><?php echo esc_html( $record_operation ); ?></span>
							<?php } ?>
						</div>
					</li>
				<?php } ?>
			</ul>
		<?php } ?>
	</div>

	<div class="ran-booster-dash__footer">
		<nav aria-label="<?php esc_attr_e( 'RAN Booster quick links', 'ran-booster' ); ?>">
			<a href="<?php echo esc_url( $overview_url ); ?>"><?php esc_html_e( 'Open Overview', 'ran-booster' ); ?></a>
			<span class="rbd-sep" aria-hidden="true">&middot;</span>
			<a href="<?php echo esc_url( $activity_url ); ?>"><?php esc_html_e( 'View Activity', 'ran-booster' ); ?></a>
		</nav>
		<?php if ( '' !== $version ) { ?>
			<span class="rbd-ver"><?php echo esc_html( 'v' . ltrim( $version, 'vV' ) ); ?></span>
		<?php } ?>
	</div>
</div>
