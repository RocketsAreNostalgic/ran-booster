<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.
/**
 * Dashboard sections share the Overview payload and storage flow.
 *
 * @var array<string, mixed> $onboarding
 * @var list<array{code: string, label: string, url: string, admitted: ?bool, message: ?string, source_kind?: ?string, source_name?: ?string}> $provider_summaries
 * @var array{status: string, total: ?int, items: list<array{provider: string, provider_label: string, label: string, badge_label: string, stage: string, effective_expires_at: string, source: string, observed_at: ?string, url: string}>} $credential_expiry
 * @var string|null $overview_dashboard_section
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

$dashboard_section           = is_string( $overview_dashboard_section ?? null )
	? $overview_dashboard_section
	: ( ! empty( $overview_dashboard_activity ) ? 'activity' : 'packages' );
$overview_can_manage_options = current_user_can( 'manage_options' );
$overview_admin_base         = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'network_admin_url' )
	? network_admin_url( 'admin.php' )
	: ( function_exists( 'admin_url' ) ? admin_url( 'admin.php' ) : '' );
$overview_installation_url   = '' !== trim( $overview_admin_base )
	? $overview_admin_base . '?page=ran-booster&tab=troubleshooting&panel=installation'
	: '';
$overview_installation_open  = $overview_can_manage_options && '' !== $overview_installation_url
	? '<a href="' . esc_url( $overview_installation_url ) . '">'
	: '';
$overview_installation_close = '' !== $overview_installation_open ? '</a>' : '';
$overview_inline_link_tags   = array( 'a' => array( 'href' => true ) );

if ( 'activity' === $dashboard_section ) {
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
	$activity     = $onboarding['activity'] ?? array(
		'available' => false,
		'records'   => array(),
	);
	?>
	<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-overview-activity"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<div class="ran-booster-settings-section__header">
			<h3 class="ran-booster-overview-card-title" id="ran-booster-overview-activity"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'history', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Recent activity', 'ran-booster' ); ?></span></span></h3>
		</div>
		<div class="ran-booster-settings-section__body">
			<?php if ( empty( $activity['available'] ) ) { ?>
				<p class="ran-booster-overview-card-note">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
							esc_html__( 'Activity is %1$sunavailable%2$s.', 'ran-booster' ),
							$overview_installation_open,
							$overview_installation_close
						),
						$overview_inline_link_tags
					);
					?>
				</p>
			<?php } elseif ( empty( $activity['records'] ) ) { ?>
				<p class="ran-booster-overview-card-note"><?php esc_html_e( 'No recent activity.', 'ran-booster' ); ?></p>
			<?php } else { ?>
				<ul class="ran-booster-overview-activity__list">
					<?php
					foreach ( array_slice( $activity['records'], 0, 5 ) as $record ) {
						$state                   = is_string( $record['status'] ?? null ) ? $record['status'] : '';
						$activity_time           = is_string( $record['time'] ?? null ) && '' !== $record['time'] ? $record['time'] : '';
						$activity_datetime       = is_string( $record['time_datetime'] ?? null ) && '' !== $record['time_datetime'] ? $record['time_datetime'] : '';
						$activity_raw_sort       = is_string( $record['sort_at'] ?? null ) ? $record['sort_at'] : '';
						$activity_pkg_name       = is_string( $record['package_name'] ?? null ) && '' !== $record['package_name'] ? $record['package_name'] : '';
						$activity_pkg_url        = is_string( $record['package_url'] ?? null ) && '' !== $record['package_url'] ? $record['package_url'] : '';
						$activity_operation_code = is_string( $record['operation'] ?? null ) ? trim( $record['operation'] ) : '';
						$activity_operation      = is_string( $record['operation_label'] ?? null ) && '' !== $record['operation_label']
							? $record['operation_label']
							: \RAN\Admin\OnboardingPresenter::operation_label( $activity_operation_code );
						$activity_operation_icon = \RAN\Admin\Component\AdminIcon::for_operation( $activity_operation_code );
						?>
						<li class="ran-booster-overview-activity__row" data-ran-booster-activity-tone="<?php echo esc_attr( $stripe_tones[ $state ] ?? 'neutral' ); ?>">
							<div class="ran-booster-overview-activity__header">
								<?php if ( '' !== $activity_time ) { ?>
									<?php if ( '' !== $activity_datetime ) { ?>
										<time class="ran-booster-overview-activity__time" datetime="<?php echo esc_attr( $activity_datetime ); ?>"><?php echo esc_html( $activity_time ); ?></time>
									<?php } else { ?>
										<span class="ran-booster-overview-activity__time"><?php echo esc_html( $activity_time ); ?></span>
									<?php } ?>
								<?php } elseif ( '' !== $activity_raw_sort ) { ?>
									<?php echo \RAN\Admin\PackageStatusProjection::site_time_html( $activity_raw_sort, 'ran-booster-overview-activity__time' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?>
								<?php } ?>
								<?php echo \RAN\Admin\Component\StatusBadge::markup( $state_labels[ $state ] ?? __( 'Unknown', 'ran-booster' ), $state_tones[ $state ] ?? 'neutral' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
							</div>
							<div class="ran-booster-overview-activity__summary">
								<?php if ( '' !== $activity_pkg_name ) { ?>
									<?php if ( '' !== $activity_pkg_url ) { ?>
										<a class="ran-booster-overview-activity__package" href="<?php echo esc_url( $activity_pkg_url ); ?>"><?php echo esc_html( $activity_pkg_name ); ?></a>
									<?php } else { ?>
										<span class="ran-booster-overview-activity__package"><?php echo esc_html( $activity_pkg_name ); ?></span>
									<?php } ?>
								<?php } ?>
								<?php if ( '' !== $activity_operation ) { ?>
									<span class="ran-booster-overview-activity__operation ran-booster-inline-label ran-booster-inline-label--tight">
										<?php
										if ( '' !== $activity_operation_icon ) {
											\RAN\Admin\Component\AdminIcon::print( $activity_operation_icon, 'ran-booster-icon--muted', 14 );
										}
										?>
										<span><?php echo esc_html( $activity_operation ); ?></span>
									</span>
								<?php } ?>
							</div>
						</li>
					<?php } ?>
				</ul>
			<?php } ?>
			<p class="ran-booster-overview-card-note"><a href="<?php echo esc_url( $onboarding['activity_url'] ); ?>"><?php esc_html_e( 'View activity', 'ran-booster' ); ?></a></p>
		</div>
	</div></div></section>
	<?php
	return;
}

if ( 'packages' === $dashboard_section ) {
	$inventory             = $onboarding['inventory'] ?? array(
		'plugins'    => null,
		'themes'     => null,
		'complete'   => false,
		'indicators' => null,
	);
	$inventory_complete    = ! empty( $inventory['complete'] );
	$inventory_indicators  = is_array( $inventory['indicators'] ?? null ) ? $inventory['indicators'] : array();
	$visible_indicators    = array_values(
		array_filter(
			$inventory_indicators,
			static fn ( mixed $indicator ): bool => is_array( $indicator ) && is_array( $indicator['segments'] ?? null ) && array() !== $indicator['segments']
		)
	);
	$overview_paused_lines = is_array( $onboarding['paused'] ?? null ) ? $onboarding['paused'] : array();
	?>
	<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-overview-packages"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<div class="ran-booster-settings-section__header">
			<h3 class="ran-booster-overview-card-title" id="ran-booster-overview-packages"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'layers', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Managed packages', 'ran-booster' ); ?></span></span></h3>
		</div>
		<div class="ran-booster-settings-section__body">
			<div class="ran-booster-overview-package-actions">
				<div class="ran-booster-overview-package-actions__group" role="group" aria-label="<?php esc_attr_e( 'Plugins', 'ran-booster' ); ?>">
					<p><strong class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'blocks', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Plugins', 'ran-booster' ); ?></span></strong> <span class="ran-booster-overview-package-count"><?php echo esc_html( null === $inventory['plugins'] ? __( 'Unknown', 'ran-booster' ) : (string) $inventory['plugins'] ); ?></span></p>
					<div class="ran-booster-overview-package-links">
						<a href="<?php echo esc_url( $onboarding['plugins_url'] ); ?>"><?php esc_html_e( 'Manage plugins', 'ran-booster' ); ?></a>
						<a href="<?php echo esc_url( $onboarding['install_plugin_url'] ); ?>"><?php esc_html_e( 'Install a plugin', 'ran-booster' ); ?></a>
					</div>
				</div>
				<div class="ran-booster-overview-package-actions__group" role="group" aria-label="<?php esc_attr_e( 'Themes', 'ran-booster' ); ?>">
					<p><strong class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'site-frame', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Themes', 'ran-booster' ); ?></span></strong> <span class="ran-booster-overview-package-count"><?php echo esc_html( null === $inventory['themes'] ? __( 'Unknown', 'ran-booster' ) : (string) $inventory['themes'] ); ?></span></p>
					<div class="ran-booster-overview-package-links">
						<a href="<?php echo esc_url( $onboarding['themes_url'] ); ?>"><?php esc_html_e( 'Manage themes', 'ran-booster' ); ?></a>
						<a href="<?php echo esc_url( $onboarding['install_theme_url'] ); ?>"><?php esc_html_e( 'Install a theme', 'ran-booster' ); ?></a>
					</div>
				</div>
			</div>
			<?php if ( ! $inventory_complete ) { ?>
				<p class="ran-booster-overview-package-unavailable">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
							esc_html__( 'Package status breakdown is %1$sunavailable%2$s.', 'ran-booster' ),
							$overview_installation_open,
							$overview_installation_close
						),
						$overview_inline_link_tags
					);
					?>
				</p>
			<?php } elseif ( array() !== $visible_indicators ) { ?>
				<div class="ran-booster-overview-indicators">
					<?php foreach ( $visible_indicators as $indicator ) { ?>
						<div class="ran-booster-overview-indicator" data-ran-booster-overview-indicator="<?php echo esc_attr( (string) $indicator['key'] ); ?>">
							<p class="ran-booster-overview-indicator__label"><?php echo esc_html( (string) $indicator['label'] ); ?></p>
							<div class="ran-booster-overview-proportion-bar" aria-hidden="true">
								<?php foreach ( $indicator['segments'] as $segment ) { ?>
									<span class="ran-booster-overview-proportion-bar__segment is-<?php echo esc_attr( (string) $segment['tone'] ); ?>" style="--ran-booster-proportion-weight: <?php echo (int) $segment['count']; ?>"></span>
								<?php } ?>
							</div>
							<ul class="ran-booster-overview-indicator__legend">
								<?php foreach ( $indicator['segments'] as $segment ) { ?>
									<li class="ran-booster-overview-indicator__legend-item">
										<span class="ran-booster-overview-indicator__swatch is-<?php echo esc_attr( (string) $segment['tone'] ); ?>" aria-hidden="true"></span>
										<span class="ran-booster-overview-indicator__name"><?php echo esc_html( (string) $segment['label'] ); ?></span>
										<strong class="ran-booster-overview-indicator__count"><?php echo esc_html( (string) $segment['count'] ); ?></strong>
									</li>
								<?php } ?>
							</ul>
						</div>
					<?php } ?>
				</div>
			<?php } ?>
			<?php if ( array() !== $overview_paused_lines ) { ?>
				<p class="ran-booster-overview-package-policy">
					<?php
					$overview_paused_badge    = \RAN\Admin\Component\StatusBadge::markup( __( 'Paused', 'ran-booster' ), 'warning' );
					$overview_paused_rendered = array();
					foreach ( $overview_paused_lines as $overview_paused ) {
						$overview_paused_parts = array();
						foreach ( $overview_paused['parts'] as $overview_paused_part ) {
							$overview_paused_parts[] = '<a href="' . esc_url( $overview_paused_part['url'] ) . '">' . esc_html( $overview_paused_part['label'] ) . '</a>';
						}
						/* translators: 1: linked source setting name; 2: linked numbers of paused plugins and themes. */
						$overview_paused_rendered[] = $overview_paused_badge . ' ' . wp_kses_post( sprintf( __( '%1$s off: %2$s paused', 'ran-booster' ), '<a href="' . esc_url( $overview_paused['url'] ) . '">' . esc_html( $overview_paused['title'] ) . '</a>', implode( ', ', $overview_paused_parts ) ) );
					}
					echo implode( '<br>', $overview_paused_rendered ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes the badge and wp_kses_post() sanitizes each line.
					?>
				</p>
			<?php } ?>
		</div>
	</div></div></section>
	<?php
	return;
}
?>
<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-overview-providers"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
	<div class="ran-booster-settings-section__header">
		<h3 class="ran-booster-overview-card-title" id="ran-booster-overview-providers"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'git-host', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Git providers', 'ran-booster' ); ?></span></span></h3>
	</div>
	<div class="ran-booster-settings-section__body">
		<?php
		$has_admitted_provider = array() !== array_filter(
			$provider_summaries,
			static fn ( array $provider ): bool => true === ( $provider['admitted'] ?? null )
		);
		$provider_failure_note = null;
		if ( ! $has_admitted_provider ) {
			$overview_troubleshooting_url = null;
			if ( current_user_can( 'manage_options' ) ) {
				$overview_admin_base          = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'network_admin_url' )
					? network_admin_url( 'admin.php' )
					: ( function_exists( 'admin_url' ) ? admin_url( 'admin.php' ) : '' );
				$overview_troubleshooting_url = is_string( $onboarding['troubleshooting_url'] ?? null ) && '' !== trim( $onboarding['troubleshooting_url'] )
					? $onboarding['troubleshooting_url']
					: ( '' !== trim( $overview_admin_base ) ? $overview_admin_base . '?page=ran-booster&tab=troubleshooting' : null );
			}
			$provider_failure_note = \RAN\Admin\GitHubSupplierNotice::active_recovery_html(
				__( 'No Git provider is available because Booster’s GitHub module could not load.', 'ran-booster' ),
				$overview_troubleshooting_url
			);
		}
		?>
		<?php if ( array() === $provider_summaries ) { ?>
			<?php if ( null !== $provider_failure_note ) { ?>
				<p class="ran-booster-overview-card-note"><?php echo wp_kses_post( $provider_failure_note ); ?></p>
			<?php } else { ?>
				<p class="ran-booster-overview-card-note">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
							esc_html__( 'No provider settings are currently %1$savailable%2$s.', 'ran-booster' ),
							$overview_installation_open,
							$overview_installation_close
						),
						$overview_inline_link_tags
					);
					?>
				</p>
			<?php } ?>
		<?php } else { ?>
			<ul class="ran-booster-overview-provider-list">
			<?php
			foreach ( $provider_summaries as $provider ) {
				$provider_uses_cloud_name    = 'extension' === ( $provider['source_kind'] ?? null ) && 'bb' === $provider['code'] && 'Bitbucket Cloud' === ( $provider['source_name'] ?? null ) && in_array( $provider['label'], array( 'Bitbucket', 'Bitbucket Cloud' ), true );
				$overview_provider_extension = isset( $provider_extensions )
					&& is_array( $provider_extensions )
					&& '' !== $provider['code']
					&& ( $provider_extensions[ $provider['code'] ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
					? $provider_extensions[ $provider['code'] ]
					: null;
				?>
				<li><a class="ran-booster-overview-provider-link" href="<?php echo esc_url( $provider['url'] ); ?>"><strong class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print_provider( $overview_provider_extension, '', 16, true ); ?><span><?php echo esc_html( $provider_uses_cloud_name ? $provider['source_name'] : $provider['label'] ); ?></span></strong><span><?php esc_html_e( 'Manage provider', 'ran-booster' ); ?> <span aria-hidden="true">→</span></span></a>
					<span class="ran-booster-overview-provider-origin">
					<?php if ( 'bundled' === ( $provider['source_kind'] ?? null ) ) { ?>
						<?php esc_html_e( 'Included with Booster', 'ran-booster' ); ?>
					<?php } elseif ( $provider_uses_cloud_name ) { ?>
						<?php esc_html_e( 'Provider extension', 'ran-booster' ); ?>
					<?php } elseif ( is_string( $provider['source_name'] ?? null ) && '' !== $provider['source_name'] ) { ?>
						<?php /* translators: %s: selected provider plugin name. */ ?>
						<?php echo esc_html( sprintf( __( 'Provider extension: %s', 'ran-booster' ), $provider['source_name'] ) ); ?>
					<?php } elseif ( false === ( $provider['admitted'] ?? null ) ) { ?>
						<?php esc_html_e( 'Unavailable', 'ran-booster' ); ?>
					<?php } else { ?>
						<?php esc_html_e( 'Provider source unknown', 'ran-booster' ); ?>
					<?php } ?>
					<?php
					if ( 'replacement' === ( $provider['source_kind'] ?? null ) ) {
						$custom_provider_label = __( 'Custom provider', 'ran-booster' );
						?>
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $custom_provider_label, 'none' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?><?php } ?>
					</span>
				</li>
			<?php } ?></ul>
			<?php if ( null !== $provider_failure_note ) { ?>
				<p class="ran-booster-overview-card-note"><?php echo wp_kses_post( $provider_failure_note ); ?></p>
			<?php } ?>
		<?php } ?>
	</div>
</div></div></section>
