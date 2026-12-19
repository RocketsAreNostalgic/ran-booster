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

$alerts       = $dashboard_widget['alerts'];
$alert_tone   = $dashboard_widget['alert_tone'];
$plugin_count = $dashboard_widget['inventory']['plugins'];
$theme_count  = $dashboard_widget['inventory']['themes'];
$activity     = $dashboard_widget['activity'];
$records      = $activity['records'];
$overview_url = $dashboard_widget['overview_url'];
$plugins_url  = $dashboard_widget['plugins_url'];
$themes_url   = $dashboard_widget['themes_url'];
$activity_url = $dashboard_widget['activity_url'];
$version      = $dashboard_widget['version'];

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
		<?php
		$notice_only_alerts = 'warning' === $alert_tone
			&& array() === array_filter(
				$alerts,
				static fn ( array $alert_item ): bool => ! str_starts_with( $alert_item['id'], 'advisory_notice_' )
			);
		$alert_icon_status  = $notice_only_alerts ? 'info' : $alert_tone;
		?>
		<div class="ran-booster-dash__alert<?php echo 'error' === $alert_tone ? ' is-error' : ''; ?>" role="region" aria-label="<?php esc_attr_e( 'Booster alerts', 'ran-booster' ); ?>">
			<?php echo \RAN\Admin\Component\NoticeIcon::status_markup( $alert_icon_status, 'rbd-ai', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- NoticeIcon::status_markup() escapes every attribute and path. ?>
			<ul>
				<?php foreach ( $alerts as $alert ) { ?>
					<?php $is_external_advisory = \RAN\Advisories\AdvisoryVerifier::is_valid_action_url( $alert['url'] ); ?>
					<li>
						<span><?php echo esc_html( $alert['message'] ); ?></span>
						<a href="<?php echo esc_url( $alert['url'] ); ?>"<?php echo $is_external_advisory ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>>
							<?php echo esc_html( $alert['action_label'] ); ?>
							<?php if ( '' !== $alert['action_context'] ) { ?>
								<span class="screen-reader-text"> <?php echo esc_html( $alert['action_context'] ); ?></span>
							<?php } ?>
							<?php
							if ( $is_external_advisory ) {
								echo ' ';
								\RAN\Admin\Component\ExternalLinkMarker::print();
							}
							?>
						</a>
					</li>
				<?php } ?>
			</ul>
		</div>
	<?php } ?>

	<div class="ran-booster-dash__tiles">
		<a href="<?php echo esc_url( $plugins_url ); ?>">
			<span class="rbd-th">
				<?php \RAN\Admin\Component\AdminIcon::print( 'blocks', '', 18 ); ?>
				<span><?php esc_html_e( 'Plugins', 'ran-booster' ); ?></span>
			</span>
			<span class="rbd-tf">
				<span class="rbd-c<?php echo esc_attr( $plugin_count_class ); ?>"><?php echo esc_html( $plugin_count_text ); ?></span>
				<span class="rbd-ar" aria-hidden="true">&rarr;</span>
			</span>
		</a>
		<a href="<?php echo esc_url( $themes_url ); ?>">
			<span class="rbd-th">
				<?php \RAN\Admin\Component\AdminIcon::print( 'site-frame', '', 18 ); ?>
				<span><?php esc_html_e( 'Themes', 'ran-booster' ); ?></span>
			</span>
			<span class="rbd-tf">
				<span class="rbd-c<?php echo esc_attr( $theme_count_class ); ?>"><?php echo esc_html( $theme_count_text ); ?></span>
				<span class="rbd-ar" aria-hidden="true">&rarr;</span>
			</span>
		</a>
	</div>

	<div>
		<h3><?php \RAN\Admin\Component\AdminIcon::print( 'history', '', 15 ); ?><span><?php esc_html_e( 'Recent activity', 'ran-booster' ); ?></span></h3>
		<?php if ( ! $activity['available'] ) { ?>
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
					$state                 = $record['status'];
					$record_time           = $record['time'];
					$record_datetime       = $record['time_datetime'] ?? '';
					$record_pkg_name       = $record['package_name'] ?? '';
					$record_pkg_url        = $record['package_url'] ?? '';
					$record_operation_icon = \RAN\Admin\Component\AdminIcon::for_operation( $record['operation'] );
					?>
					<li data-ran-booster-activity-tone="<?php echo esc_attr( $stripe_tones[ $state ] ?? 'neutral' ); ?>">
						<div class="rbd-ah">
							<?php if ( '' !== $record_time && '' !== $record_datetime ) { ?>
								<time class="rbd-at" datetime="<?php echo esc_attr( $record_datetime ); ?>"><?php echo esc_html( $record_time ); ?></time>
							<?php } else { ?>
								<span class="rbd-at"><?php echo esc_html( $record_time ); ?></span>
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
							<?php if ( '' !== $record['operation_label'] ) { ?>
								<span class="rbd-ao">
									<?php
									if ( '' !== $record_operation_icon ) {
										\RAN\Admin\Component\AdminIcon::print( $record_operation_icon, '', 13 );
									}
									?>
									<span><?php echo esc_html( $record['operation_label'] ); ?></span>
								</span>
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
			<a href="<?php echo esc_url( $activity_url ); ?>"><?php esc_html_e( 'View activity', 'ran-booster' ); ?></a>
		</nav>
		<?php if ( '' !== $version ) { ?>
			<span class="rbd-ver"><?php echo esc_html( 'v' . ltrim( $version, 'vV' ) ); ?></span>
		<?php } ?>
	</div>
</div>
