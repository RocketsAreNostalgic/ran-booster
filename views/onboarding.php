<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by Dashboard::render().
 *
 * @var array<string, mixed> $onboarding
 * @var list<array{id: string, severity: 'critical'|'warning'|'notice', title: string, summary: string, action_label: ?string, action_url: ?string, targets: array{booster?: string, php?: string, wp?: string}}>|null $security_advisories
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$admin_base          = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
$can_manage_options  = current_user_can( 'manage_options' );
$installation_url    = $admin_base . '?page=ran-booster&tab=troubleshooting&panel=installation';
$installation_open   = $can_manage_options ? '<a href="' . esc_url( $installation_url ) . '">' : '';
$installation_close  = $can_manage_options ? '</a>' : '';
$allowed_inline_link = array( 'a' => array( 'href' => true ) );
$overview_view       = ( $onboarding['view'] ?? 'onboarding' ) === 'dashboard' ? 'dashboard' : 'onboarding';
$overview_url        = $onboarding['overview_url'] ?? $admin_base . '?page=ran-booster&tab=overview';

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
$provider_attention_html      = static function ( array $provider ) use ( $installation_open, $installation_close ): string {
	if ( is_string( $provider['message'] ?? null ) && '' !== $provider['message'] ) {
		return esc_html( $provider['message'] );
	}
	return sprintf(
		/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
		esc_html__( 'Provider is %1$snot admitted%2$s.', 'ran-booster' ),
		$installation_open,
		$installation_close
	);
};
$provider_attention           = array_values(
	array_filter(
		$provider_summaries,
		static fn( array $provider ): bool => false === $provider['admitted']
	)
);
$overview_troubleshooting_url = $can_manage_options
	? ( is_string( $onboarding['troubleshooting_url'] ?? null ) && '' !== trim( $onboarding['troubleshooting_url'] )
		? $onboarding['troubleshooting_url']
		: $admin_base . '?page=ran-booster&tab=troubleshooting' )
	: null;
$active_github_recovery_html  = \RAN\Admin\GitHubSupplierNotice::active_recovery_html( null, $overview_troubleshooting_url );
$overview_attention           = $onboarding['attention'] ?? array(
	'updates_available' => true,
	'items'             => array(),
	'total'             => 0,
);

$credential_expiry             = $onboarding['credential_expiry'] ?? array(
	'status' => 'unknown',
	'total'  => null,
	'items'  => array(),
);
$overview_inventory_incomplete = isset( $onboarding['inventory'] ) && empty( $onboarding['inventory']['complete'] );
$overview_storage_summary      = $onboarding['storage_summary'] ?? null;
$overview_storage_url          = $overview_storage_summary['url'] ?? $admin_base . '?page=ran-booster-settings#ran-booster-storage';
$overview_storage_status       = is_array( $overview_storage_summary ) ? (string) ( $overview_storage_summary['status'] ?? '' ) : '';
$overview_storage_labels       = array(
	'path_configured'         => __( 'Path configured', 'ran-booster' ),
	'storage_healthy'         => __( 'Healthy', 'ran-booster' ),
	'storage_needs_attention' => __( 'Storage needs attention', 'ran-booster' ),
	'setup_available'         => __( 'Setup available', 'ran-booster' ),
	'manual_required'         => __( 'Needs attention', 'ran-booster' ),
	'unsupported'             => __( 'Unavailable', 'ran-booster' ),
	'pending_verification'    => __( 'Verification pending', 'ran-booster' ),
);
$overview_storage_intents      = array(
	'path_configured'         => 'none',
	'storage_healthy'         => 'stable',
	'storage_needs_attention' => 'medium',
	'setup_available'         => 'none',
	'manual_required'         => 'medium',
	'unsupported'             => 'high',
	'pending_verification'    => 'informational',
);
$overview_storage_unknown      = '' === $overview_storage_status;
$overview_storage_problem      = in_array( $overview_storage_status, array( 'storage_needs_attention', 'manual_required', 'unsupported' ), true );
$has_overview_attention        = $overview_inventory_incomplete
	|| $overview_storage_unknown
	|| $overview_storage_problem
	|| array() !== $provider_attention
	|| 'unavailable' === $credential_expiry['status']
	|| array() !== $overview_attention['items']
	|| ! $overview_attention['updates_available'];

$overview_security_advisories = isset( $security_advisories ) && is_array( $security_advisories ) ? $security_advisories : array();
$render_security_advisories   = static function () use ( $overview_security_advisories ): void {
	foreach ( $overview_security_advisories as $overview_advisory ) {
		if ( is_array( $overview_advisory ) ) {
			\RAN\Booster::render_advisory_notice( $overview_advisory );
		}
	}
};

?>
<section class="ran-booster-page-shell ran-booster-onboarding<?php echo 'onboarding' === $overview_view ? ' ran-booster-onboarding--setup' : ''; ?>" aria-labelledby="ran-booster-onboarding-heading">
	<?php if ( 'dashboard' === $overview_view ) { ?>
		<header class="ran-booster-page-shell__header ran-booster-onboarding__header ran-booster-identity-header">
			<?php \RAN\Admin\Component\AdminIcon::print_identity_mark( 'home' ); ?>
			<div class="ran-booster-identity-header__title-row">
				<h2 id="ran-booster-onboarding-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Overview', 'ran-booster' ); ?></h2>
				<?php if ( current_user_can( 'manage_options' ) ) { ?>
					<form method="post" action="<?php echo esc_url( $overview_url ); ?>">
						<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-overview-presentation' ); ?>
						<input type="hidden" name="ran_booster[action]" value="overview-presentation">
						<input type="hidden" name="ran_booster[presentation]" value="onboarding">
						<span data-ran-booster-ui-button="overview-presentation">
							<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-ui-button-fallback><?php esc_html_e( 'Return to onboarding', 'ran-booster' ); ?></button>
							<span data-ran-booster-ui-button-mount></span>
						</span>
					</form>
				<?php } ?>
			</div>
			<p class="ran-booster-page-heading__description ran-booster-identity-header__meta"><?php esc_html_e( 'Review recent activity, managed packages and your site’s configuration.', 'ran-booster' ); ?></p>
		</header>
		<?php $render_security_advisories(); ?>
	<?php } ?>

	<?php if ( 'onboarding' === $overview_view ) { ?>
		<?php
		$onboarding_nozzle_url                 = plugins_url( 'assets/booster-nozzle-10364e-cream-transparent.svg', dirname( __DIR__ ) . '/ran-booster.php' );
		$onboarding_extensions_url             = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-extensions';
		$onboarding_provider_ready             = array() === $provider_attention;
		$onboarding_has_extension_provider     = count( $provider_summaries ) > 1
			|| array() !== array_filter(
				$provider_summaries,
				static fn ( array $provider ): bool => '' !== (string) ( $provider['code'] ?? '' ) && 'gh' !== (string) $provider['code']
			);
		$onboarding_inventory                  = is_array( $onboarding['inventory'] ?? null ) ? $onboarding['inventory'] : array();
		$onboarding_has_packages               = ! empty( $onboarding_inventory['complete'] )
			&& ( (int) ( $onboarding_inventory['plugins'] ?? 0 ) + (int) ( $onboarding_inventory['themes'] ?? 0 ) ) > 0;
		$onboarding_completed_steps            = ( $onboarding_provider_ready ? 1 : 0 ) + ( $onboarding_has_packages ? 1 : 0 );
		$onboarding_storage_ready              = in_array( $overview_storage_status, array( 'storage_healthy', 'path_configured' ), true );
		$onboarding_storage_optional           = null === $overview_storage_summary || 'setup_available' === $overview_storage_status;
		$onboarding_storage_file_mods_disabled = is_array( $overview_storage_summary ) && ! empty( $overview_storage_summary['file_mods_disabled'] );
		$onboarding_storage_message            = is_array( $overview_storage_summary ) && is_string( $overview_storage_summary['message'] ?? null )
			? $overview_storage_summary['message']
			: __( 'Storage status is unavailable.', 'ran-booster' );
		if ( 2 === $onboarding_completed_steps && $onboarding_storage_ready ) {
			$onboarding_progress_summary = __( 'All set up', 'ran-booster' );
		} elseif ( $onboarding_storage_ready ) {
			/* translators: %d: number of required onboarding steps set up (0 to 2). */
			$onboarding_progress_summary = sprintf( __( '%d of 2 set up', 'ran-booster' ), $onboarding_completed_steps );
		} else {
			/* translators: %d: number of required onboarding steps set up (0 to 2). */
			$onboarding_progress_summary = sprintf( __( '%d of 2 set up · secure storage is optional', 'ran-booster' ), $onboarding_completed_steps );
		}
		?>
		<section class="ran-booster-onboarding__welcome">
			<img class="ran-booster-onboarding__welcome-rings" src="<?php echo esc_url( $onboarding_nozzle_url ); ?>" width="512" height="512" alt="" aria-hidden="true" />
			<?php if ( current_user_can( 'manage_options' ) ) { ?>
				<form method="post" action="<?php echo esc_url( $overview_url ); ?>" class="ran-booster-onboarding__welcome-skip">
					<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-overview-presentation' ); ?>
					<input type="hidden" name="ran_booster[action]" value="overview-presentation">
					<input type="hidden" name="ran_booster[presentation]" value="dashboard">
					<span data-ran-booster-ui-button="overview-presentation">
						<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-ui-button-fallback><?php esc_html_e( 'Skip onboarding', 'ran-booster' ); ?></button>
						<span data-ran-booster-ui-button-mount></span>
					</span>
				</form>
			<?php } ?>
			<div class="ran-booster-onboarding__welcome-content">
				<h2 id="ran-booster-onboarding-heading" class="ran-booster-onboarding__welcome-title"><?php esc_html_e( 'Install plugins and themes straight from Git', 'ran-booster' ); ?></h2>
				<p class="ran-booster-onboarding__welcome-body"><?php esc_html_e( 'Booster installs and updates your plugins and themes from GitHub, and from more Git providers through extensions. Free and open source, with no middleman between your site and repos.', 'ran-booster' ); ?></p>
			</div>
		</section>
		<?php $render_security_advisories(); ?>

		<?php if ( ! empty( $onboarding_local_development_notice ) ) { ?>
			<?php
			$local_development_docs_url = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster&tab=documentation#ran-booster-file-protection';
			$local_development_body     = '<p>' . esc_html__( 'This is a local site, so Push-to-Deploy from your Git provider can’t reach it. Manual installs and release updates still work. Booster never overwrites a folder under version control. Set Updates to Disabled for other packages you edit.', 'ran-booster' ) . '</p>';
			if ( isset( $core_self_update_development_notice ) && $core_self_update_development_notice instanceof \RAN\Admin\CoreSelfUpdateDevelopmentNotice ) {
				ob_start();
				$core_self_update_development_notice->render_local_fact();
				$local_development_body .= (string) ob_get_clean();
			}
			$launchpad_rocket_mark = '<span class="ran-wp-ui-notice__icon ran-booster-onboarding__launchpad-mark" aria-hidden="true">'
				. \RAN\Admin\Component\AdminIcon::markup( 'rocket', 'ran-booster-onboarding__launchpad-rocket', 20 )
				. '</span>';
			\RAN\Admin\Component\AdminNotice::print(
				'info',
				$local_development_body,
				array(
					'title'          => __( 'Nice, looks like you’re building the next big thing.', 'ran-booster' ),
					'icon_html'      => $launchpad_rocket_mark,
					'actions'        => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $local_development_docs_url ) . '">' . esc_html__( 'Learn about local development', 'ran-booster' ) . '</a>',
					'classes'        => array( 'ran-booster-onboarding__launchpad-callout' ),
					'dismissible'    => true,
					'dismiss_button' => true,
					'attributes'     => array(
						'data-ran-booster-development-safety' => true,
						'data-ran-booster-notice-state' => \RAN\Admin\DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE,
					),
				)
			);
			?>
		<?php } ?>

		<div class="ran-booster-onboarding__stack">
			<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-onboarding__get-started ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-onboarding-get-started-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<div class="ran-booster-settings-section__header ran-booster-onboarding__get-started-header">
					<div class="ran-booster-onboarding__get-started-heading">
						<h3 id="ran-booster-onboarding-get-started-heading"><?php esc_html_e( 'Get started', 'ran-booster' ); ?></h3>
						<p class="ran-booster-onboarding__progress-summary"><?php echo esc_html( $onboarding_progress_summary ); ?></p>
					</div>
					<div class="ran-booster-onboarding__progress-bar" aria-hidden="true">
						<span class="ran-booster-onboarding__progress-segment<?php echo $onboarding_provider_ready ? ' is-complete' : ''; ?>" data-ran-booster-onboarding-segment="provider"></span>
						<span class="ran-booster-onboarding__progress-segment<?php echo $onboarding_has_packages ? ' is-complete' : ''; ?>" data-ran-booster-onboarding-segment="package"></span>
						<span class="ran-booster-onboarding__progress-segment ran-booster-onboarding__progress-segment--optional<?php echo $onboarding_storage_ready ? ' is-complete' : ''; ?>" data-ran-booster-onboarding-segment="storage"></span>
					</div>
				</div>
				<div class="ran-booster-settings-section__body">
					<ul class="ran-booster-onboarding__steps">
						<li class="ran-booster-onboarding__step" data-ran-booster-onboarding-step="provider" data-ran-booster-onboarding-state="<?php echo $onboarding_provider_ready ? 'done' : 'attention'; ?>">
							<span class="ran-booster-onboarding__step-icon">
								<?php if ( $onboarding_provider_ready ) { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'success' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Done', 'ran-booster' ); ?></span>
								<?php } else { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'warning' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></span>
								<?php } ?>
							</span>
							<div class="ran-booster-onboarding__step-body">
								<div class="ran-booster-onboarding__step-header">
									<h4 class="ran-booster-onboarding__step-title"><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></h4>
								</div>
								<p class="ran-booster-onboarding__step-description"><?php esc_html_e( 'Booster ships with GitHub support. More Git providers are available as extensions.', 'ran-booster' ); ?></p>
								<?php foreach ( $provider_attention as $provider ) { ?>
									<?php $provider_recovery_html = 'gh' === ( $provider['code'] ?? '' ) ? $active_github_recovery_html : null; ?>
									<p class="ran-booster-onboarding__step-attention"><a href="<?php echo esc_url( $provider['url'] ); ?>"><?php echo esc_html( $provider['label'] ); ?></a>: <?php echo null !== $provider_recovery_html ? wp_kses_post( $provider_recovery_html ) : wp_kses( $provider_attention_html( $provider ), $allowed_inline_link ); ?></p>
								<?php } ?>
							</div>
							<p class="ran-booster-onboarding__actions">
								<?php foreach ( $provider_summaries as $provider ) { ?>
									<?php
									$onboarding_provider_extension = isset( $provider_extensions )
										&& is_array( $provider_extensions )
										&& is_string( $provider['code'] ?? null )
										&& '' !== $provider['code']
										&& ( $provider_extensions[ $provider['code'] ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata
										? $provider_extensions[ $provider['code'] ]
										: null;
									?>
									<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $provider['url'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print_provider( $onboarding_provider_extension, '', 15, true ); ?><span><?php echo esc_html( $provider['label'] ); ?></span></a>
								<?php } ?>
								<?php if ( ! $onboarding_has_extension_provider ) { ?>
									<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding_extensions_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'extensions', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Browse extensions', 'ran-booster' ); ?></span></a>
								<?php } ?>
							</p>
						</li>
						<li class="ran-booster-onboarding__step" data-ran-booster-onboarding-step="package" data-ran-booster-onboarding-state="<?php echo $onboarding_has_packages ? 'done' : 'todo'; ?>">
							<span class="ran-booster-onboarding__step-icon">
								<?php if ( $onboarding_has_packages ) { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'success' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Done', 'ran-booster' ); ?></span>
								<?php } else { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'not_checked', 'ran-booster-status-icon ran-booster-onboarding__step-icon--muted' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Not set up', 'ran-booster' ); ?></span>
								<?php } ?>
							</span>
							<div class="ran-booster-onboarding__step-body">
								<div class="ran-booster-onboarding__step-header">
									<h4 class="ran-booster-onboarding__step-title"><?php esc_html_e( 'Your first plugin or theme', 'ran-booster' ); ?></h4>
								</div>
								<p class="ran-booster-onboarding__step-description"><?php esc_html_e( 'Install from a Git repository, or connect one already on this site.', 'ran-booster' ); ?></p>
							</div>
							<p class="ran-booster-onboarding__actions">
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding['install_plugin_url'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'blocks', '', 15 ); ?><span><?php esc_html_e( 'Install a plugin', 'ran-booster' ); ?></span></a>
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding['install_theme_url'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'site-frame', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Install a theme', 'ran-booster' ); ?></span></a>
							</p>
						</li>
						<li class="ran-booster-onboarding__step" data-ran-booster-onboarding-step="storage" data-ran-booster-onboarding-state="<?php echo $onboarding_storage_ready ? 'done' : ( $overview_storage_problem ? 'attention' : 'optional' ); ?>">
							<span class="ran-booster-onboarding__step-icon">
								<?php if ( $onboarding_storage_ready ) { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'success' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Done', 'ran-booster' ); ?></span>
								<?php } elseif ( $overview_storage_problem ) { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'warning' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></span>
								<?php } elseif ( 'pending_verification' === $overview_storage_status ) { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'info' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Verification pending', 'ran-booster' ); ?></span>
								<?php } else { ?>
									<?php \RAN\Admin\Component\NoticeIcon::print_status( 'not_checked', 'ran-booster-status-icon ran-booster-onboarding__step-icon--muted' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Optional', 'ran-booster' ); ?></span>
								<?php } ?>
							</span>
							<div class="ran-booster-onboarding__step-body">
								<div class="ran-booster-onboarding__step-header">
									<h4 class="ran-booster-onboarding__step-title"><?php esc_html_e( 'Secure storage', 'ran-booster' ); ?></h4>
									<?php if ( $onboarding_storage_optional ) { ?>
										<?php echo \RAN\Admin\Component\StatusBadge::for_intent( __( 'When you’re ready', 'ran-booster' ), 'none' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
									<?php } else { ?>
										<?php $overview_storage_label = $overview_storage_labels[ $overview_storage_status ] ?? __( 'Status unknown', 'ran-booster' ); ?>
										<?php $onboarding_storage_badge_intent = 'unsupported' === $overview_storage_status ? 'medium' : (string) ( $overview_storage_intents[ $overview_storage_status ] ?? 'none' ); ?>
										<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $overview_storage_label, $onboarding_storage_badge_intent, array( 'data-ran-booster-storage-status' => (string) $overview_storage_status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
									<?php } ?>
								</div>
								<p class="ran-booster-onboarding__step-description">
									<?php
									if ( $onboarding_storage_optional ) {
										if ( $onboarding_storage_file_mods_disabled ) {
											esc_html_e( 'Only needed for private repositories or Push-to-Deploy. This site does not allow file changes, so Booster cannot set up encrypted storage automatically. Review storage for manual setup instructions.', 'ran-booster' );
										} else {
											esc_html_e( 'Only needed for private repositories or Push-to-Deploy. Booster can create it when you add your first credential or webhook secret.', 'ran-booster' );
										}
									} else {
										echo esc_html( $onboarding_storage_message );
									}
									?>
								</p>
							</div>
							<p class="ran-booster-onboarding__actions">
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $overview_storage_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'lock', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Review storage', 'ran-booster' ); ?></span></a>
							</p>
						</li>
						<li class="ran-booster-onboarding__step" data-ran-booster-onboarding-step="migration" data-ran-booster-onboarding-state="optional">
							<span class="ran-booster-onboarding__step-icon">
								<?php \RAN\Admin\Component\NoticeIcon::print_status( 'not_checked', 'ran-booster-status-icon ran-booster-onboarding__step-icon--muted' ); ?>
								<span class="screen-reader-text"><?php esc_html_e( 'Optional', 'ran-booster' ); ?></span>
							</span>
							<div class="ran-booster-onboarding__step-body">
								<div class="ran-booster-onboarding__step-header">
									<h4 class="ran-booster-onboarding__step-title"><?php esc_html_e( 'Moving to or from another site', 'ran-booster' ); ?></h4>
									<?php echo \RAN\Admin\Component\StatusBadge::for_intent( __( 'When you’re ready', 'ran-booster' ), 'none' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
								</div>
								<p class="ran-booster-onboarding__step-description"><?php esc_html_e( 'Export or import a Booster Blueprint with Transporter.', 'ran-booster' ); ?></p>
							</div>
							<p class="ran-booster-onboarding__actions">
								<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding['portability_url'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'transporter', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Transporter', 'ran-booster' ); ?></span></a>
							</p>
						</li>
					</ul>
				</div>
			</div></div></section>

			<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-onboarding__extensions ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-onboarding-extensions-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<div class="ran-booster-onboarding__extensions-row">
					<div class="ran-booster-onboarding__extensions-copy">
						<h3 id="ran-booster-onboarding-extensions-heading" class="ran-booster-onboarding__extensions-title"><?php esc_html_e( 'Do more with extensions', 'ran-booster' ); ?></h3>
						<p class="ran-booster-onboarding__extensions-description"><?php esc_html_e( 'Add more Git providers, migration tools, and site integrations as you need them.', 'ran-booster' ); ?></p>
					</div>
					<p class="ran-booster-onboarding__actions ran-booster-onboarding__extensions-actions">
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $onboarding_extensions_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'extensions', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Browse extensions', 'ran-booster' ); ?></span></a>
					</p>
				</div>
			</div></div></section>
		</div>
	<?php } else { ?>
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
			$attention_has_critical = array() !== array_filter( $overview_attention['items'], static fn ( array $item ): bool => ! empty( $item['critical'] ) )
				|| 'unsupported' === $overview_storage_status
				|| array() !== $provider_attention;
			$attention_scrollable   = count( $overview_attention['items'] ) > 5;
			?>
			<div class="ran-booster-overview-attention<?php echo $attention_has_critical ? '' : ' ran-booster-overview-attention--warning'; ?>" data-ran-booster-ui-disclosure="overview-attention" data-ran-booster-ui-disclosure-density="prominent"<?php echo $attention_has_critical ? ' data-ran-booster-ui-disclosure-tone="danger"' : ''; ?>>
			<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>
			<summary><span id="ran-booster-overview-attention" data-ran-booster-ui-disclosure-heading="h3"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\NoticeIcon::print_status( $attention_has_critical ? 'error' : 'warning' ); ?><span><?php esc_html_e( 'Needs attention', 'ran-booster' ); ?></span></span></span><span data-ran-booster-ui-disclosure-meta><?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $attention_count_label, $attention_has_critical ? 'high' : 'medium' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?></span></summary>
			<div class="ran-booster-disclosure__body ran-booster-overview-attention__body" data-ran-booster-ui-disclosure-content>
				<?php if ( array() !== $overview_attention['items'] ) { ?>
					<ul class="ran-booster-overview-attention__list<?php echo $attention_scrollable ? ' ran-booster-overview-attention__list--scrollable' : ''; ?>">
						<?php
						foreach ( $overview_attention['items'] as $attention_index => $attention_item ) {
							$attention_is_critical   = ! empty( $attention_item['critical'] );
							$attention_time          = is_string( $attention_item['time'] ?? null ) && '' !== $attention_item['time'] ? $attention_item['time'] : '';
							$attention_time_datetime = is_string( $attention_item['time_datetime'] ?? null ) && '' !== $attention_item['time_datetime'] ? $attention_item['time_datetime'] : '';
							$attention_title_id      = 'ran-booster-overview-attention-item-' . (int) $attention_index . '-title';
							$attention_is_paused     = 'paused' === (string) ( $attention_item['type'] ?? '' );
							$attention_condition     = $attention_is_paused ? '' : (string) ( $attention_item['badge'] ?? '' );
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
								<?php if ( ! $attention_is_paused && '' !== $attention_time ) { ?>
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
				<?php if ( ! $overview_attention['updates_available'] ) { ?>
					<p class="ran-booster-overview-attention__system">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
								esc_html__( 'Activity is %1$sunavailable%2$s.', 'ran-booster' ),
								$installation_open,
								$installation_close
							),
							$allowed_inline_link
						);
						?>
					</p>
				<?php } ?>
				<?php if ( 'unavailable' === $credential_expiry['status'] ) { ?>
					<?php
					$credential_expiry_provider = '';
					foreach ( array_merge( $credential_expiry['items'] ?? array(), $provider_summaries ) as $expiry_candidate ) {
						$candidate_code = is_array( $expiry_candidate ) ? ( $expiry_candidate['provider'] ?? $expiry_candidate['code'] ?? '' ) : '';
						if ( is_string( $candidate_code ) && '' !== trim( $candidate_code ) ) {
							$credential_expiry_provider = trim( $candidate_code );
							break;
						}
					}
					if ( '' === $credential_expiry_provider && is_string( $onboarding['provider_links'][0]['url'] ?? null ) ) {
						$parsed_provider_url = function_exists( 'wp_parse_url' ) ? wp_parse_url( $onboarding['provider_links'][0]['url'] ) : parse_url( $onboarding['provider_links'][0]['url'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback when wp_parse_url is absent in isolated tests.
						parse_str( is_array( $parsed_provider_url ) ? (string) ( $parsed_provider_url['query'] ?? '' ) : '', $provider_query );
						$credential_expiry_provider = is_string( $provider_query['tab'] ?? null ) ? trim( $provider_query['tab'] ) : '';
					}
					$credential_expiry_link = \RAN\Admin\ProviderTabLinks::credential_link( null, $credential_expiry_provider );
					?>
					<p class="ran-booster-overview-attention__system">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: opening link tag to provider Credentials, or nothing; 2: closing link tag, or nothing. */
								esc_html__( 'Credential expiry reminders are unavailable. Review credentials in %1$sprovider settings%2$s.', 'ran-booster' ),
								null !== $credential_expiry_link ? '<a href="' . esc_url( $credential_expiry_link['url'] ) . '">' : '',
								null !== $credential_expiry_link ? '</a>' : ''
							),
							$allowed_inline_link
						);
						?>
					</p>
				<?php } ?>
				<?php foreach ( $provider_attention as $provider ) { ?>
					<?php $provider_recovery_html = 'gh' === ( $provider['code'] ?? '' ) ? $active_github_recovery_html : null; ?>
					<p class="ran-booster-overview-attention__system"><a href="<?php echo esc_url( $provider['url'] ); ?>"><?php echo esc_html( $provider['label'] ); ?></a>: <?php echo null !== $provider_recovery_html ? wp_kses_post( $provider_recovery_html ) : wp_kses( $provider_attention_html( $provider ), $allowed_inline_link ); ?></p>
				<?php } ?>
				<?php if ( $overview_inventory_incomplete ) { ?>
					<p class="ran-booster-overview-attention__system">
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: 1: opening link tag to Troubleshooting, or nothing; 2: closing link tag, or nothing. */
								esc_html__( 'The managed package inventory is %1$sincomplete or unavailable%2$s.', 'ran-booster' ),
								$can_manage_options ? '<a href="' . esc_url( $admin_base . '?page=ran-booster&tab=troubleshooting' ) . '">' : '',
								$can_manage_options ? '</a>' : ''
							)
						);
						?>
					</p>
				<?php } ?>
				<?php
				$storage_open  = $can_manage_options ? '<a href="' . esc_url( $overview_storage_url ) . '">' : '';
				$storage_close = $can_manage_options ? '</a>' : '';
				?>
				<?php if ( $overview_storage_unknown ) { ?>
					<p class="ran-booster-overview-attention__system">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: opening link tag to Storage settings, or nothing; 2: closing link tag, or nothing. */
								esc_html__( '%1$sSecure credential storage%2$s status is unavailable.', 'ran-booster' ),
								$storage_open,
								$storage_close
							),
							$allowed_inline_link
						);
						?>
					</p>
				<?php } elseif ( $overview_storage_problem ) { ?>
					<?php
					$overview_storage_message      = (string) ( $overview_storage_summary['message'] ?? '' );
					$overview_storage_problem_html = esc_html( $overview_storage_message );
					if ( $can_manage_options ) {
						$storage_phrase_matched = 0;
						$linked_storage_message = preg_replace_callback(
							'/\b(credential storage|secrets storage|secure storage|storage)\b/i',
							static fn ( array $matched ): string => $storage_open . $matched[1] . $storage_close,
							$overview_storage_problem_html,
							1,
							$storage_phrase_matched
						);
						if ( is_string( $linked_storage_message ) && $storage_phrase_matched > 0 ) {
							$overview_storage_problem_html = $linked_storage_message;
						} elseif ( '' === trim( $overview_storage_message ) ) {
							/* translators: 1: opening link tag to Storage settings; 2: closing link tag. */
							$overview_storage_problem_html = sprintf( esc_html__( '%1$sSecure credential storage%2$s needs attention.', 'ran-booster' ), $storage_open, $storage_close );
						} else {
							/* translators: 1: opening link tag to Storage settings; 2: closing link tag; 3: storage status message. */
							$overview_storage_problem_html = sprintf( esc_html__( '%1$sCredential storage%2$s: %3$s', 'ran-booster' ), $storage_open, $storage_close, $overview_storage_problem_html );
						}
					}
					?>
					<p class="ran-booster-overview-attention__system"><?php echo wp_kses( $overview_storage_problem_html, $allowed_inline_link ); ?></p>
				<?php } ?>
				<p class="ran-booster-overview-attention__footnote"><?php esc_html_e( 'Release updates aren’t shown here yet.', 'ran-booster' ); ?></p>
			</div>
			</details>
			</div>
		<?php } ?>

		<div class="ran-booster-overview-grid ran-booster-overview-grid--dashboard">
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
				<section class="ran-booster-panel ran-booster-onboarding__storage ran-booster-card" data-ran-booster-card="overview" aria-labelledby="ran-booster-onboarding-storage-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
					<div class="ran-booster-settings-section__header ran-booster-onboarding__storage-heading">
						<h3 id="ran-booster-onboarding-storage-heading"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'lock', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Secure storage', 'ran-booster' ); ?></span></span></h3>
						<?php $overview_storage_label = $overview_storage_labels[ $overview_storage_status ] ?? __( 'Status unknown', 'ran-booster' ); ?>
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $overview_storage_label, (string) ( $overview_storage_intents[ $overview_storage_status ] ?? 'none' ), array( 'data-ran-booster-storage-status' => (string) $overview_storage_status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
					</div>
					<div class="ran-booster-settings-section__body">
						<p><?php echo esc_html( $overview_storage_summary['message'] ?? __( 'Storage status is unavailable.', 'ran-booster' ) ); ?></p>
						<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $overview_storage_url ); ?>"><?php esc_html_e( 'Review secure credential storage', 'ran-booster' ); ?></a></p>
					</div>
				</div></div></section>
			</div>
		</div>
	<?php } ?>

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
