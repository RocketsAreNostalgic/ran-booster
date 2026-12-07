<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by Dashboard::render().
 *
 * @var array<string, mixed> $onboarding
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$overview_view = ( $onboarding['view'] ?? 'onboarding' ) === 'dashboard' ? 'dashboard' : 'onboarding';
$overview_url  = $onboarding['overview_url'] ?? admin_url( 'admin.php?page=ran-booster&tab=overview' );

$provider_summaries = $onboarding['provider_summaries'] ?? array_map(
	static fn( array $link ): array => array(
		'code'     => '',
		'label'    => $link['label'],
		'url'      => $link['url'],
		'admitted' => null,
		'message'  => null,
	),
	$onboarding['provider_links']
);
// A provider that is not admitted names its own reason when Core knows it.
$provider_attention_message = static function ( array $provider ): string {
	return is_string( $provider['message'] ?? null ) && '' !== $provider['message'] ? $provider['message'] : __( 'Provider is not admitted.', 'ran-booster' );
};
$provider_attention         = array_filter(
	$provider_summaries,
	static fn( array $provider ): bool => false === $provider['admitted']
);

?>
<section class="ran-booster-page-shell ran-booster-onboarding<?php echo 'onboarding' === $overview_view ? ' ran-booster-onboarding--setup' : ''; ?>" aria-labelledby="ran-booster-onboarding-heading">
	<header class="ran-booster-page-shell__header ran-booster-onboarding__header">
		<?php if ( 'onboarding' === $overview_view ) { ?>
			<div>
				<h2 id="ran-booster-onboarding-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Prepare your site', 'ran-booster' ); ?></h2>
				<p class="ran-booster-page-heading__description"><?php esc_html_e( 'Public repositories do not need credentials or webhooks.', 'ran-booster' ); ?></p>
			</div>
		<?php } else { ?>
			<div>
				<h2 id="ran-booster-onboarding-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Overview', 'ran-booster' ); ?></h2>
				<p class="ran-booster-page-heading__description"><?php esc_html_e( 'Review recent activity, managed packages and your site’s configuration.', 'ran-booster' ); ?></p>
			</div>
		<?php } ?>
		<?php if ( current_user_can( 'manage_options' ) ) { ?>
			<form method="post" action="<?php echo esc_url( $overview_url ); ?>">
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-overview-presentation' ); ?>
				<input type="hidden" name="ran_booster[action]" value="overview-presentation">
				<input type="hidden" name="ran_booster[presentation]" value="<?php echo 'onboarding' === $overview_view ? 'dashboard' : 'onboarding'; ?>">
				<span data-ran-booster-ui-button="overview-presentation">
					<button type="submit" class="button" data-ran-booster-ui-button-fallback><?php echo esc_html( 'onboarding' === $overview_view ? __( 'Skip onboarding', 'ran-booster' ) : __( 'Return to onboarding', 'ran-booster' ) ); ?></button>
					<span data-ran-booster-ui-button-mount></span>
				</span>
			</form>
		<?php } ?>
	</header>

	<?php if ( 'onboarding' === $overview_view && ! empty( $onboarding_local_development_notice ) ) { ?>
		<?php $local_development_docs_url = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster&tab=documentation#ran-booster-file-protection'; ?>
		<div class="notice notice-info inline is-dismissible ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-development-safety data-ran-booster-notice-state="<?php echo esc_attr( \RAN\Admin\DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE ); ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><strong><?php esc_html_e( 'Nice, looks like you’re building the next big thing.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'This is a local site, so Push-to-Deploy from your Git provider can’t reach it. Manual installs and release updates still work. Be sure to turn updates off for anything you’re editing, so Booster doesn’t overwrite your changes.', 'ran-booster' ); ?> <a href="<?php echo esc_url( $local_development_docs_url ); ?>"><?php esc_html_e( 'Learn about local development', 'ran-booster' ); ?></a></p>
			<?php
			if ( isset( $core_self_update_development_notice ) && $core_self_update_development_notice instanceof \RAN\Admin\CoreSelfUpdateDevelopmentNotice ) {
				$core_self_update_development_notice->render_local_fact();
			}
			?>
		</div>
		<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'ran-booster' ); ?></span></button>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
		</div>
	<?php } ?>

	<?php
	$credential_expiry             = $onboarding['credential_expiry'] ?? array(
		'status' => 'unknown',
		'total'  => null,
		'items'  => array(),
	);
	$overview_attention            = $onboarding['attention'] ?? array(
		'updates_available' => true,
		'items'             => array(),
		'total'             => 0,
		'hidden_critical'   => 0,
		'more_url'          => '',
	);
	$overview_inventory_incomplete = isset( $onboarding['inventory'] ) && empty( $onboarding['inventory']['complete'] );
	$overview_storage_summary      = $onboarding['storage_summary'] ?? null;
	$overview_storage_url          = $overview_storage_summary['url'] ?? admin_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' );
	$overview_storage_status       = is_array( $overview_storage_summary ) ? (string) ( $overview_storage_summary['status'] ?? '' ) : '';
	$overview_storage_labels       = array(
		'path_configured'         => __( 'Path configured', 'ran-booster' ),
		'storage_healthy'         => __( 'Storage healthy', 'ran-booster' ),
		'storage_needs_attention' => __( 'Storage needs attention', 'ran-booster' ),
		'setup_available'         => __( 'Setup available', 'ran-booster' ),
		'manual_required'         => __( 'Needs attention', 'ran-booster' ),
		'unsupported'             => __( 'Unavailable', 'ran-booster' ),
		'pending_verification'    => __( 'Verification pending', 'ran-booster' ),
	);
	$overview_storage_classes      = array(
		'path_configured'         => 'neutral',
		'storage_healthy'         => 'ok',
		'storage_needs_attention' => 'warning',
		'setup_available'         => 'warning',
		'manual_required'         => 'warning',
		'unsupported'             => 'error',
		'pending_verification'    => 'pending',
	);
	$overview_storage_intents      = array(
		'path_configured'         => 'none',
		'storage_healthy'         => 'stable',
		'storage_needs_attention' => 'medium',
		'setup_available'         => 'medium',
		'manual_required'         => 'medium',
		'unsupported'             => 'high',
		'pending_verification'    => 'informational',
	);
	$overview_storage_unknown      = '' === $overview_storage_status;
	$overview_storage_problem      = in_array( $overview_storage_status, array( 'storage_needs_attention', 'manual_required', 'unsupported' ), true );
	?>
	<?php
	$has_overview_attention = $overview_inventory_incomplete
		|| $overview_storage_unknown
		|| $overview_storage_problem
		|| array() !== $provider_attention
		|| 'unavailable' === $credential_expiry['status']
		|| array() !== $overview_attention['items']
		|| ! $overview_attention['updates_available'];
	?>
	<?php if ( $has_overview_attention ) { ?>
		<?php
		$attention_system_count = ( ! $overview_attention['updates_available'] ? 1 : 0 )
			+ ( 'unavailable' === $credential_expiry['status'] ? 1 : 0 )
			+ count( $provider_attention )
			+ ( $overview_inventory_incomplete ? 1 : 0 )
			+ ( ( $overview_storage_unknown || $overview_storage_problem ) ? 1 : 0 );
		$attention_badge_count  = (int) $overview_attention['total'] + $attention_system_count;
		/* translators: %d: item count. */
		$attention_count_label  = sprintf( _n( '%d item', '%d items', $attention_badge_count, 'ran-booster' ), $attention_badge_count );
		$attention_has_critical = (int) $overview_attention['hidden_critical'] > 0
			|| array() !== array_filter( $overview_attention['items'], static fn ( array $item ): bool => ! empty( $item['critical'] ) )
			|| 'unsupported' === $overview_storage_status
			|| array() !== $provider_attention;
		?>
		<div class="ran-booster-overview-attention<?php echo $attention_has_critical ? '' : ' ran-booster-overview-attention--warning'; ?>" data-ran-booster-ui-disclosure="overview-attention" data-ran-booster-ui-disclosure-density="prominent"<?php echo $attention_has_critical ? ' data-ran-booster-ui-disclosure-tone="danger"' : ''; ?>>
		<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>
		<summary aria-label="<?php esc_attr_e( 'Needs attention', 'ran-booster' ); ?>"><span id="ran-booster-overview-attention" data-ran-booster-ui-disclosure-heading="h3"><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></span><span data-ran-booster-ui-disclosure-meta><?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $attention_count_label, $attention_has_critical ? 'high' : 'medium' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?></span></summary>
		<div class="ran-booster-disclosure__body ran-booster-overview-attention__body" data-ran-booster-ui-disclosure-content>
			<?php if ( array() !== $overview_attention['items'] ) { ?>
				<ul class="ran-booster-overview-attention__list">
					<?php
					foreach ( $overview_attention['items'] as $attention_index => $attention_item ) {
						$attention_is_critical   = ! empty( $attention_item['critical'] );
						$attention_time          = is_string( $attention_item['time'] ?? null ) && '' !== $attention_item['time'] ? $attention_item['time'] : '';
						$attention_time_datetime = is_string( $attention_item['time_datetime'] ?? null ) && '' !== $attention_item['time_datetime'] ? $attention_item['time_datetime'] : '';
						$attention_title_id      = 'ran-booster-overview-attention-item-' . (int) $attention_index . '-title';
						$attention_condition     = (string) ( $attention_item['badge'] ?? '' );
						$attention_condition_id  = 'ran-booster-overview-attention-item-' . (int) $attention_index . '-condition';
						$attention_describedby   = '' !== $attention_condition ? $attention_title_id . ' ' . $attention_condition_id : $attention_title_id;
						?>
						<li class="ran-booster-overview-attention__row" data-ran-booster-attention-severity="<?php echo $attention_is_critical ? 'critical' : 'warning'; ?>">
							<span class="ran-booster-overview-attention__icon"><?php \RAN\Admin\Component\NoticeIcon::print_status( $attention_is_critical ? 'error' : 'warning' ); ?></span>
							<div class="ran-booster-overview-attention__text">
								<strong id="<?php echo esc_attr( $attention_title_id ); ?>" class="ran-booster-overview-attention__title"><?php echo esc_html( (string) $attention_item['label'] ); ?></strong>
								<?php if ( '' !== $attention_condition ) { ?>
									<span id="<?php echo esc_attr( $attention_condition_id ); ?>" class="ran-booster-overview-attention__condition"><?php echo esc_html( $attention_condition ); ?></span>
								<?php } ?>
							</div>
							<?php if ( '' !== $attention_time ) { ?>
								<?php if ( '' !== $attention_time_datetime ) { ?>
									<time class="ran-booster-overview-attention__time" datetime="<?php echo esc_attr( $attention_time_datetime ); ?>"><?php echo esc_html( $attention_time ); ?></time>
								<?php } else { ?>
									<span class="ran-booster-overview-attention__time"><?php echo esc_html( $attention_time ); ?></span>
								<?php } ?>
							<?php } ?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?> ran-booster-overview-attention__action" href="<?php echo esc_url( (string) $attention_item['url'] ); ?>" aria-describedby="<?php echo esc_attr( $attention_describedby ); ?>"><?php esc_html_e( 'Review', 'ran-booster' ); ?></a>
						</li>
					<?php } ?>
				</ul>
			<?php } ?>
			<?php if ( $overview_attention['total'] > count( $overview_attention['items'] ) ) { ?>
				<p class="ran-booster-overview-attention__overflow">
				<?php // translators: 1: displayed items, 2: total items. ?>
				<a href="<?php echo esc_url( $overview_attention['more_url'] ); ?>"><?php echo esc_html( sprintf( __( 'Showing %1$d of %2$d items.', 'ran-booster' ), count( $overview_attention['items'] ), $overview_attention['total'] ) ); ?></a>
				<?php if ( $overview_attention['hidden_critical'] > 0 ) { ?>
					<?php // translators: %d: hidden critical items. ?>
					<?php echo esc_html( sprintf( _n( '%d more is critical.', '%d more are critical.', $overview_attention['hidden_critical'], 'ran-booster' ), $overview_attention['hidden_critical'] ) ); ?>
				<?php } ?>
				</p>
			<?php } ?>
			<?php if ( ! $overview_attention['updates_available'] ) { ?>
				<p class="ran-booster-overview-attention__system"><?php esc_html_e( 'Activity is unavailable.', 'ran-booster' ); ?></p>
			<?php } ?>
			<?php if ( 'unavailable' === $credential_expiry['status'] ) { ?>
				<p class="ran-booster-overview-attention__system"><?php esc_html_e( 'Credential expiry reminders are unavailable. Review credentials in provider settings.', 'ran-booster' ); ?>
				<?php foreach ( $onboarding['provider_links'] as $provider_link ) { ?>
					<a href="<?php echo esc_url( $provider_link['url'] ); ?>"><?php echo esc_html( $provider_link['label'] ); ?></a>
				<?php } ?>
				</p>
			<?php } ?>
			<?php foreach ( $provider_attention as $provider ) { ?>
				<p class="ran-booster-overview-attention__system"><a href="<?php echo esc_url( $provider['url'] ); ?>"><?php echo esc_html( $provider['label'] ); ?></a>: <?php echo esc_html( $provider_attention_message( $provider ) ); ?></p>
			<?php } ?>
			<?php if ( $overview_inventory_incomplete ) { ?>
				<p class="ran-booster-overview-attention__system">
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: opening link tag to Troubleshooting, or nothing; 2: closing link tag, or nothing. */
							esc_html__( 'The managed package inventory is %1$sincomplete or unavailable%2$s.', 'ran-booster' ),
							current_user_can( 'manage_options' ) ? '<a href="' . esc_url( ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster&tab=troubleshooting' ) . '">' : '',
							current_user_can( 'manage_options' ) ? '</a>' : ''
						)
					);
					?>
				</p>
			<?php } ?>
			<?php if ( $overview_storage_unknown ) { ?>
				<p class="ran-booster-overview-attention__system"><?php esc_html_e( 'Secure credential storage status is unavailable.', 'ran-booster' ); ?> <a href="<?php echo esc_url( $overview_storage_url ); ?>"><?php esc_html_e( 'Review storage', 'ran-booster' ); ?></a></p>
			<?php } elseif ( $overview_storage_problem ) { ?>
				<p class="ran-booster-overview-attention__system"><?php echo esc_html( $overview_storage_summary['message'] ?? '' ); ?> <a href="<?php echo esc_url( $overview_storage_url ); ?>"><?php esc_html_e( 'Review storage', 'ran-booster' ); ?></a></p>
			<?php } ?>
			<p class="ran-booster-overview-attention__footnote"><?php esc_html_e( "Release updates aren't shown here yet.", 'ran-booster' ); ?></p>
		</div>
		</details>
		</div>
	<?php } ?>

	<div class="ran-booster-overview-grid<?php echo 'dashboard' === $overview_view ? ' ran-booster-overview-grid--dashboard' : ''; ?>">
	<?php if ( 'dashboard' === $overview_view ) { ?>
		<?php
		$overview_dashboard_section = 'activity';
		require __DIR__ . '/overview-dashboard.php';
		$overview_dashboard_section = 'packages';
		require __DIR__ . '/overview-dashboard.php';
		?>
		<div class="ran-booster-overview-stack">
		<?php
		$overview_dashboard_section = 'providers';
		require __DIR__ . '/overview-dashboard.php';
		?>
	<?php } ?>
	<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-onboarding-storage-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<div class="ran-booster-settings-section__header ran-booster-onboarding__storage-heading">
			<h3 id="ran-booster-onboarding-storage-heading"><?php echo esc_html( 'onboarding' === $overview_view ? __( '1. Secure credential storage', 'ran-booster' ) : __( 'Secure credential storage', 'ran-booster' ) ); ?></h3>
			<?php $overview_storage_label = $overview_storage_labels[ $overview_storage_status ] ?? __( 'Status unknown', 'ran-booster' ); ?>
			<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $overview_storage_label, (string) ( $overview_storage_intents[ $overview_storage_status ] ?? 'none' ), array( 'data-ran-booster-storage-status' => (string) $overview_storage_status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
		</div>
		<div class="ran-booster-settings-section__body">
			<p><?php echo esc_html( $overview_storage_summary['message'] ?? __( 'Storage status is unavailable.', 'ran-booster' ) ); ?></p>
			<?php if ( 'onboarding' === $overview_view && ! empty( $overview_storage_summary['can_provision'] ) ) { ?>
				<form class="ran-booster-onboarding__storage-actions" method="post" action="<?php echo esc_url( (string) ( $overview_storage_summary['action_url'] ?? admin_url( 'admin.php?page=ran-booster&tab=overview' ) ) ); ?>">
					<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-create-secure-storage' ); ?>
					<input type="hidden" name="ran_booster[action]" value="create-secure-storage">
					<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Set up default storage', 'ran-booster' ); ?></button>
				</form>
			<?php } elseif ( 'onboarding' === $overview_view && 'setup_available' === $overview_storage_status && ! empty( $overview_storage_summary['file_mods_disabled'] ) ) { ?>
				<p id="ran-booster-onboarding-storage-file-mods-reason" class="description" data-ran-booster-storage-file-mods-reason><?php esc_html_e( 'This site does not allow file changes, so Booster cannot change its secure storage.', 'ran-booster' ); ?></p>
				<p class="ran-booster-onboarding__storage-actions">
					<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="ran-booster-onboarding-storage-file-mods-reason"><?php esc_html_e( 'Set up default storage', 'ran-booster' ); ?></button>
				</p>
			<?php } ?>
			<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $overview_storage_url ); ?>"><?php esc_html_e( 'Review secure credential storage', 'ran-booster' ); ?></a></p>
		</div>
	</div></div></section>
	<?php if ( 'dashboard' === $overview_view ) { ?>
		</div>
	<?php } ?>

	<?php if ( 'onboarding' === $overview_view ) { ?>

	<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-onboarding-connect-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<div class="ran-booster-settings-section__header">
			<h3 class="ran-booster-overview-card-title" id="ran-booster-onboarding-connect-heading"><?php esc_html_e( '2. Choose a Git provider', 'ran-booster' ); ?></h3>
		</div>
		<div class="ran-booster-settings-section__body">
			<p><?php esc_html_e( 'Add credentials on the provider’s page if needed.', 'ran-booster' ); ?></p>
			<p class="ran-booster-onboarding__actions">
				<?php foreach ( $provider_summaries as $provider ) { ?>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $provider['url'] ); ?>"><?php echo esc_html( $provider['label'] ); ?></a>
				<?php } ?>
				<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=ran-booster-extensions' ) ); ?>"><?php esc_html_e( 'Install another provider', 'ran-booster' ); ?></a>
			</p>
		</div>
	</div></div></section>
	<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-onboarding-next-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<div class="ran-booster-settings-section__header">
			<h3 class="ran-booster-overview-card-title" id="ran-booster-onboarding-next-heading"><?php esc_html_e( '3. Import or migrate (optional)', 'ran-booster' ); ?></h3>
		</div>
		<div class="ran-booster-settings-section__body">
			<p><?php esc_html_e( 'Import a Booster Blueprint with Transporter. To migrate from another tool, browse the available extensions.', 'ran-booster' ); ?></p>
			<p class="ran-booster-onboarding__actions">
				<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding['portability_url'] ); ?>"><?php esc_html_e( 'Transporter', 'ran-booster' ); ?></a>
				<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=ran-booster-extensions' ) ); ?>"><?php esc_html_e( 'Browse extensions', 'ran-booster' ); ?></a>
			</p>
		</div>
	</div></div></section>
	<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<div class="ran-booster-settings-section__header">
			<h3 class="ran-booster-overview-card-title"><?php esc_html_e( '4. Install and manage packages', 'ran-booster' ); ?></h3>
		</div>
		<div class="ran-booster-settings-section__body">
			<p><?php esc_html_e( 'Install a plugin or theme from a Git repository, or link one already installed on this site.', 'ran-booster' ); ?></p>
			<p class="ran-booster-onboarding__actions">
				<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding['install_plugin_url'] ); ?>"><?php esc_html_e( 'Install a plugin', 'ran-booster' ); ?></a>
				<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding['install_theme_url'] ); ?>"><?php esc_html_e( 'Install a theme', 'ran-booster' ); ?></a>
			</p>
		</div>
	</div></div></section>

	<?php } ?>
	</div>

	<?php
	$migration_prompt_buffer_level = ob_get_level();
	ob_start();
	try {
		do_action( 'ran_booster_overview_render_migration_prompt' );
		$migration_prompt = (string) ob_get_clean();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Add-ons own and escape their bounded migration prompt.
		echo $migration_prompt;
	} catch ( \Throwable $failure ) {
		while ( ob_get_level() > $migration_prompt_buffer_level ) {
			ob_end_clean();
		}
		\RAN\Logging\BoosterLogger::log_exception( 'overview migration prompt rendering failed', $failure, array( 'step' => 'overview_migration_prompt_render' ) );
	}
	?>

</section>
