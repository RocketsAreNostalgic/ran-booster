<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by Dashboard::render().
 *
 * @var array<string, mixed> $troubleshooting
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$troubleshooting_panel = isset( $troubleshooting_panel ) && is_string( $troubleshooting_panel ) ? $troubleshooting_panel : 'installation';
$admin_base            = is_multisite()
	? network_admin_url( 'admin.php' )
	: admin_url( 'admin.php' );
$troubleshooting_base  = $admin_base . '?page=ran-booster&tab=troubleshooting';
// The boosted tabs request a relative URL, so a swap stays on the admin host and path the page was served from.
$troubleshooting_request = 'admin.php?page=ran-booster&tab=troubleshooting';
$secondary_navigation    = array(
	array(
		'key'         => 'installation',
		'label'       => __( 'Installation', 'ran-booster' ),
		'icon'        => 'server',
		'url'         => $troubleshooting_base . '&panel=installation',
		'request_url' => $troubleshooting_request . '&panel=installation',
	),
	array(
		'key'         => 'diagnostics',
		'label'       => __( 'Diagnostics', 'ran-booster' ),
		'icon'        => 'pulse',
		'url'         => $troubleshooting_base . '&panel=diagnostics',
		'request_url' => $troubleshooting_request . '&panel=diagnostics',
	),
	array(
		'key'         => 'activity',
		'label'       => __( 'Activity', 'ran-booster' ),
		'icon'        => 'history',
		'url'         => $troubleshooting_base . '&panel=activity',
		'request_url' => $troubleshooting_request . '&panel=activity',
	),
	array(
		'key'         => 'logging',
		'label'       => __( 'Logging', 'ran-booster' ),
		'icon'        => 'terminal',
		'url'         => $troubleshooting_base . '&panel=logging',
		'request_url' => $troubleshooting_request . '&panel=logging',
	),
	array(
		'key'         => 'support-report',
		'label'       => __( 'Diagnostic report', 'ran-booster' ),
		'icon'        => 'file-code',
		'url'         => $troubleshooting_base . '&panel=support-report',
		'request_url' => $troubleshooting_request . '&panel=support-report',
	),
);

$status_labels          = array(
	'pass'           => __( 'Passed', 'ran-booster' ),
	'warning'        => __( 'Warning', 'ran-booster' ),
	'fail'           => __( 'Failed', 'ran-booster' ),
	'not_configured' => __( 'Not configured', 'ran-booster' ),
);
$status_badge_tones     = array(
	'pass'           => 'ok',
	'warning'        => 'warning',
	'fail'           => 'error',
	'not_configured' => 'warning',
);
$status_badge_intents   = array(
	'pass'           => 'stable',
	'warning'        => 'medium',
	'fail'           => 'high',
	'not_configured' => 'medium',
);
$diagnostics_providers  = is_array( $troubleshooting['providers'] ?? null ) ? $troubleshooting['providers'] : array();
$provider_count         = count( $diagnostics_providers );
$has_providers          = $provider_count > 0;
$has_multiple_providers = $provider_count > 1;
$selected_provider      = is_string( $troubleshooting['selected_provider'] ?? null ) ? $troubleshooting['selected_provider'] : '';
$is_multi_provider_run  = $has_multiple_providers && '' === $selected_provider;
$partial_messages       = $is_multi_provider_run
	? array(
		'local_incomplete'         => __( 'Local checks could not finish, so Git provider checks were not started.', 'ran-booster' ),
		'deadline_exhausted'       => __( 'The ten-second diagnostic deadline was reached across registered Git providers. Completed checks are shown below.', 'ran-booster' ),
		'remote_calls_exhausted'   => __( 'The remote-request budget was reached across registered Git providers. Completed checks are shown below.', 'ran-booster' ),
		'provider_unavailable'     => __( 'One or more Git providers could not complete diagnostics. Completed results are shown below.', 'ran-booster' ),
		'provider_results_invalid' => __( 'A Git provider returned an unsafe or invalid diagnostic result, which Booster omitted.', 'ran-booster' ),
		'result_limit_exhausted'   => __( 'A diagnostic result limit was reached across registered Git providers. Earlier results are shown below.', 'ran-booster' ),
	)
	: array(
		'local_incomplete'         => __( 'Local checks could not finish, so Git provider checks were not started.', 'ran-booster' ),
		'deadline_exhausted'       => __( 'The ten-second diagnostic deadline was reached. Completed checks are shown below.', 'ran-booster' ),
		'remote_calls_exhausted'   => __( 'The five-request Git provider budget was reached. Completed checks are shown below.', 'ran-booster' ),
		'provider_unavailable'     => __( 'The selected Git provider could not complete diagnostics. Local results are still available.', 'ran-booster' ),
		'provider_results_invalid' => __( 'The Git provider returned an unsafe or invalid diagnostic result, which Booster omitted.', 'ran-booster' ),
		'result_limit_exhausted'   => __( 'The eight-result limit was reached. Earlier results are shown below.', 'ran-booster' ),
	);
$skipped_providers      = is_array( $troubleshooting['skipped_providers'] ?? null )
	? array_values( array_filter( $troubleshooting['skipped_providers'], static fn ( mixed $label ): bool => is_string( $label ) && '' !== trim( $label ) ) )
	: array();
$validation_error       = is_string( $troubleshooting['validation_error'] ?? null ) ? trim( $troubleshooting['validation_error'] ) : '';
$results                = is_array( $troubleshooting['results'] ?? null ) ? $troubleshooting['results'] : array();
$credentials            = is_array( $troubleshooting['credentials'] ?? null ) ? $troubleshooting['credentials'] : array();
$credential_id          = is_string( $troubleshooting['credential_id'] ?? null ) ? $troubleshooting['credential_id'] : '';
$repository             = is_string( $troubleshooting['repository'] ?? null ) ? $troubleshooting['repository'] : '';
$show_specific_form     = '' !== $credential_id || '' !== $repository || '' !== $validation_error || ( $has_multiple_providers && '' !== $selected_provider );
$core_self_update       = is_array( $troubleshooting['core_self_update'] ?? null )
	? $troubleshooting['core_self_update']
	: array();
$locator_hints          = is_array( $troubleshooting['provider_locator_hints'] ?? null ) ? $troubleshooting['provider_locator_hints'] : array();
$locator_examples       = array();
foreach ( $diagnostics_providers as $provider_code => $provider_label ) {
	$hint = $locator_hints[ $provider_code ] ?? '';
	if ( is_string( $hint ) && is_string( $provider_label ) && '' !== $hint ) {
		$locator_examples[] = $hint . ' (' . $provider_label . ')';
	}
}
$repository_placeholder = array() === $locator_examples
	? __( 'account/repository', 'ran-booster' )
	: implode( ' or ', $locator_examples );

?>
<section id="ran-booster-troubleshooting-diagnostics-region" class="ran-booster-page-shell ran-booster-troubleshooting" aria-labelledby="ran-booster-troubleshooting-heading">
	<header class="ran-booster-page-shell__header ran-booster-troubleshooting__header ran-booster-identity-header">
		<?php \RAN\Admin\Component\AdminIcon::print_identity_mark( 'tools' ); ?>
		<div class="ran-booster-identity-header__title-row">
			<h2 id="ran-booster-troubleshooting-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Troubleshooting', 'ran-booster' ); ?></h2>
		</div>
		<p class="ran-booster-page-heading__description ran-booster-identity-header__meta"><?php esc_html_e( 'Run protected checks, temporarily capture Booster events, or review recent update activity.', 'ran-booster' ); ?></p>
	</header>

	<div class="ran-booster-page-shell__body">
		<?php
		\RAN\Admin\Component\AdminNotice::print_text(
			'error',
			__( 'Booster could not load that Troubleshooting view. The current view is unchanged; choose the view again to retry.', 'ran-booster' ),
			array(
				'classes'    => array( 'ran-booster-provider-task-error' ),
				'attributes' => array(
					'data-ran-booster-provider-task-error' => true,
					'tabindex'                             => '-1',
					'hidden'                               => true,
				),
			)
		);
		?>
		<nav class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::STRIP_CLASS ); ?> ran-booster-troubleshooting__tabs" aria-label="<?php echo esc_attr( __( 'Troubleshooting views', 'ran-booster' ) ); ?>" hx-boost="true" hx-target="#ran-booster-troubleshooting-diagnostics-region" hx-select="#ran-booster-troubleshooting-diagnostics-region" hx-swap="outerHTML transition:false show:none" hx-push-url="true" hx-history="false" hx-sync="#ran-booster-troubleshooting-diagnostics-region:replace">
			<ul class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::LIST_CLASS ); ?>">
			<?php foreach ( $secondary_navigation as $secondary_item ) { ?>
				<?php $secondary_current = $troubleshooting_panel === $secondary_item['key']; ?>
				<li><a class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::TAB_CLASS ); ?><?php echo $secondary_current ? ' current' : ''; ?>" href="<?php echo esc_url( $secondary_item['url'] ); ?>"<?php echo $secondary_current ? ' aria-current="page"' : ''; ?> hx-get="<?php echo esc_url( $secondary_item['request_url'] ); ?>" aria-controls="ran-booster-troubleshooting-diagnostics-region"><?php \RAN\Admin\Component\AdminIcon::print( $secondary_item['icon'], 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( $secondary_item['label'] ); ?></span></a></li>
			<?php } ?>
			</ul>
			<p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress hidden><span class="spinner is-active" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Loading Troubleshooting view…', 'ran-booster' ); ?></span></p>
		</nav>

		<?php
		// The Diagnostics form (when providers are loaded), the Diagnostic report form and the Logging capture actions finish the Card with a footer band; Logging has none when the capture is unavailable or unreadable.
		$troubleshooting_footed = ( 'diagnostics' === $troubleshooting_panel && $has_providers )
			|| 'support-report' === $troubleshooting_panel
			|| ( 'logging' === $troubleshooting_panel && is_array( $debug_capture ?? null ) && in_array( $debug_capture['state'] ?? null, array( 'inactive', 'active', 'retained' ), true ) );
		?>
		<div class="ran-booster-card" data-ran-booster-card="troubleshooting"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content<?php echo $troubleshooting_footed ? ' ran-booster-card__content--footed' : ''; ?>">
	<?php if ( 'installation' === $troubleshooting_panel ) { ?>
		<?php require __DIR__ . '/troubleshooting-installation.php'; ?>
	<?php } elseif ( 'support-report' === $troubleshooting_panel ) { ?>
		<?php require __DIR__ . '/troubleshooting-support-report.php'; ?>
	<?php } elseif ( 'logging' === $troubleshooting_panel ) { ?>
		<?php require __DIR__ . '/debug-capture.php'; ?>
	<?php } elseif ( 'activity' === $troubleshooting_panel ) { ?>
		<?php
		$deployment_activity = isset( $deployment_activity ) && is_array( $deployment_activity )
			? $deployment_activity
			: array();
		$activity_mode       = isset( $deployment_activity['mode'] ) && in_array( $deployment_activity['mode'], array( 'list', 'detail' ), true )
			? $deployment_activity['mode']
			: 'list';
		if ( 'detail' === $activity_mode ) {
			require __DIR__ . '/attempts/detail.php';
		} else {
			require __DIR__ . '/attempts/index.php';
		}
		?>
	<?php } else { ?>
		<div class="ran-booster-troubleshooting__panel-header">
			<h3 class="ran-booster-section__title" id="ran-booster-run-diagnostics-heading"><?php esc_html_e( 'Run diagnostics', 'ran-booster' ); ?></h3>
			<p class="ran-booster-section__description"><?php esc_html_e( 'Run a health check across Core and all registered Git providers, or test a specific credential or repository.', 'ran-booster' ); ?></p>
		</div>

		<?php if ( ! $has_providers ) { ?>
			<?php
			$no_providers_body = \RAN\Admin\GitHubSupplierNotice::active_recovery_html( null, $troubleshooting_base, null, false );
			if ( null === $no_providers_body ) {
				$no_providers_cause = is_string( $troubleshooting['github_supplier'] ?? null ) && '' !== trim( $troubleshooting['github_supplier'] )
					? trim( $troubleshooting['github_supplier'] )
					: '';
				$can_manage_plugins = is_multisite() ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
				$wp_plugins_url     = $can_manage_plugins
					? ( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) )
					: '';
				$plugins_open       = '' !== $wp_plugins_url ? '<a href="' . esc_url( $wp_plugins_url ) . '">' : '';
				$plugins_close      = '' !== $wp_plugins_url ? '</a>' : '';
				$generic_recovery   = sprintf(
					/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'No Git provider is currently loaded, so provider diagnostics cannot run. Verify that RAN Booster and any Git provider add-ons are installed and active in %1$sPlugins%2$s.', 'ran-booster' ),
					$plugins_open,
					$plugins_close
				);
				$no_providers_body = '' !== $no_providers_cause
					? esc_html( $no_providers_cause ) . ' ' . $generic_recovery
					: $generic_recovery;
			}
			\RAN\Admin\Component\AdminNotice::print(
				'warning',
				'<p>' . wp_kses_post( $no_providers_body ) . '</p>',
				array(
					'title'      => __( 'No Git provider is loaded', 'ran-booster' ),
					'attributes' => array(
						'data-ran-booster-diagnostics-no-providers' => true,
					),
				)
			);
			?>
		<?php } else { ?>
	<form method="post" action="" class="ran-booster-troubleshooting__form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-troubleshooting-diagnostics-error" hx-post="" hx-target="#ran-booster-troubleshooting-diagnostics-region" hx-swap="outerHTML transition:true show:none" hx-sync="#ran-booster-troubleshooting-diagnostics-region:drop">
			<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-run-troubleshooting' ); ?>
		<input type="hidden" name="ran_booster[action]" value="run-troubleshooting">
			<?php
			\RAN\Admin\Component\AdminNotice::print(
				'error',
				'<p data-ran-booster-ui-notice-primary></p>',
				array(
					'id'         => 'ran-booster-troubleshooting-diagnostics-error',
					'attributes' => array(
						'data-ran-booster-admin-mutation-error' => true,
						'tabindex' => '-1',
						'hidden'   => true,
					),
				)
			);
			?>

		<div class="ran-booster-troubleshooting__specific" data-ran-booster-ui-disclosure="troubleshooting-credential-check" data-ran-booster-ui-disclosure-density="compact">
		<details data-ran-booster-ui-disclosure-fallback class="ran-booster-troubleshooting__disclosure ran-booster-disclosure"<?php echo $show_specific_form ? ' open' : ''; ?>>
			<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title"><?php esc_html_e( 'Check credential or repository access (optional)', 'ran-booster' ); ?></span>
				<span class="ran-booster-troubleshooting__entry-description"><?php esc_html_e( 'Checks credential and repository access only.', 'ran-booster' ); ?></span></span></summary>
			<div data-ran-booster-ui-disclosure-content class="ran-booster-troubleshooting__disclosure-body ran-booster-troubleshooting__fields ran-booster-disclosure__body">
				<?php if ( $has_multiple_providers ) { ?>
				<div class="ran-booster-troubleshooting__field">
					<label for="ran-booster-troubleshooting-provider"><?php esc_html_e( 'Git provider', 'ran-booster' ); ?> <span class="description"><?php esc_html_e( '(optional)', 'ran-booster' ); ?></span></label>
					<select id="ran-booster-troubleshooting-provider" class="ran-booster-troubleshooting__provider" name="ran_booster[provider]"<?php echo '' !== $validation_error ? ' aria-invalid="true"' : ''; ?><?php echo '' !== $validation_error && ! \RAN\Admin\Interaction\AdminHttpTransport::is_htmx_request() ? ' autofocus' : ''; ?> aria-describedby="<?php echo esc_attr( '' !== $validation_error ? 'ran-booster-troubleshooting-provider-error ran-booster-troubleshooting-provider-hint' : 'ran-booster-troubleshooting-provider-hint' ); ?>">
						<option value=""><?php esc_html_e( 'All registered providers', 'ran-booster' ); ?></option>
						<?php foreach ( $diagnostics_providers as $code => $label ) { ?>
							<option value="<?php echo esc_attr( $code ); ?>"<?php selected( $selected_provider, $code ); ?>><?php echo esc_html( $label ); ?></option>
						<?php } ?>
					</select>
					<?php if ( '' !== $validation_error ) { ?>
						<p id="ran-booster-troubleshooting-provider-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="provider"><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $validation_error ); ?></span></p>
					<?php } ?>
					<span id="ran-booster-troubleshooting-provider-hint" class="description"><?php esc_html_e( 'Choose a provider to test a saved credential or repository.', 'ran-booster' ); ?></span>
				</div>
				<?php } ?>
				<p>
					<label for="ran-booster-troubleshooting-credential"><?php esc_html_e( 'Saved credential', 'ran-booster' ); ?> <span class="description"><?php esc_html_e( '(optional)', 'ran-booster' ); ?></span></label>
					<select id="ran-booster-troubleshooting-credential" class="ran-booster-troubleshooting__credential" name="ran_booster[credential_id]">
						<option value=""><?php esc_html_e( 'No saved credential (check public access)', 'ran-booster' ); ?></option>
						<?php
						foreach ( $credentials as $provider_code => $provider_credentials ) {
							if ( ! is_string( $provider_code ) || ! is_array( $provider_credentials ) ) {
								continue;
							}
							$valid_choices = array();
							foreach ( $provider_credentials as $credential ) {
								$choice_id    = is_string( $credential['id'] ?? null ) ? $credential['id'] : '';
								$choice_label = is_string( $credential['label'] ?? null ) ? $credential['label'] : '';
								if ( '' !== $choice_id && '' !== $choice_label ) {
									$valid_choices[] = array(
										'id'    => $choice_id,
										'label' => $choice_label,
									);
								}
							}
							if ( array() === $valid_choices ) {
								continue;
							}
							$group_label     = is_string( $diagnostics_providers[ $provider_code ] ?? null ) ? $diagnostics_providers[ $provider_code ] : $provider_code;
							$option_disabled = $has_multiple_providers && '' !== $selected_provider && $selected_provider !== $provider_code;
							if ( $has_multiple_providers ) {
								?>
								<optgroup label="<?php echo esc_attr( $group_label ); ?>" data-provider="<?php echo esc_attr( $provider_code ); ?>"<?php disabled( $option_disabled ); ?><?php echo $option_disabled ? ' hidden' : ''; ?>>
								<?php
							}
							foreach ( $valid_choices as $choice ) {
								?>
								<option value="<?php echo esc_attr( $choice['id'] ); ?>" data-provider="<?php echo esc_attr( $provider_code ); ?>"<?php selected( ( ! $has_multiple_providers || '' === $selected_provider || $selected_provider === $provider_code ) ? $credential_id : '', $choice['id'] ); ?><?php disabled( $option_disabled ); ?><?php echo $option_disabled ? ' hidden' : ''; ?>><?php echo esc_html( $choice['label'] ); ?></option>
								<?php
							}
							if ( $has_multiple_providers ) {
								?>
								</optgroup>
								<?php
							}
						}
						?>
					</select>
					<span class="description"><?php esc_html_e( 'Required for private repositories.', 'ran-booster' ); ?></span>
				</p>
				<p>
					<label for="ran-booster-troubleshooting-repository"><?php esc_html_e( 'Repository', 'ran-booster' ); ?> <span class="description"><?php esc_html_e( '(optional)', 'ran-booster' ); ?></span></label>
						<input id="ran-booster-troubleshooting-repository" type="text" name="ran_booster[repository]" value="<?php echo esc_attr( $repository ); ?>" maxlength="512" placeholder="<?php echo esc_attr( $repository_placeholder ); ?>">
					<span class="description"><?php esc_html_e( 'Without a credential, Booster only checks public repos.', 'ran-booster' ); ?></span>
				</p>
			</div>
		</details></div>

		<div class="ran-booster-card-footer"><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Run diagnostics', 'ran-booster' ); ?></button></div>
	</form>
		<?php } ?>

	<?php } ?>
		</div></div></div>

		<?php if ( 'diagnostics' === $troubleshooting_panel && ! empty( $troubleshooting['ran'] ) ) { ?>
			<?php
			$results_provider_label = is_string( $diagnostics_providers[ $selected_provider ] ?? null ) ? $diagnostics_providers[ $selected_provider ] : '';
			$results_count          = count( $results );
			?>
		<div class="ran-booster-card ran-booster-troubleshooting__results-card" data-ran-booster-card="troubleshooting"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<?php if ( isset( $troubleshooting['retention_available'] ) && ! $troubleshooting['retention_available'] ) { ?>
				<?php \RAN\Admin\Component\AdminNotice::print_text( 'warning', __( 'These results remain available below, but could not be retained for a later diagnostic report.', 'ran-booster' ) ); ?>
			<?php } ?>
			<div id="ran-booster-troubleshooting-results" class="ran-booster-troubleshooting__results" aria-live="polite">
				<h3 class="ran-booster-section__title"><?php esc_html_e( 'Diagnostic results', 'ran-booster' ); ?></h3>
				<?php if ( '' !== $results_provider_label ) { ?>
				<p class="ran-booster-section__description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of diagnostic checks, 2: Git provider name. */
							_n( '%1$d check run for %2$s.', '%1$d checks run for %2$s.', $results_count, 'ran-booster' ),
							$results_count,
							$results_provider_label
						)
					);
					?>
				</p>
				<?php } elseif ( $has_multiple_providers ) { ?>
				<p class="ran-booster-section__description">
					<?php
					if ( array() !== $skipped_providers || 'local_incomplete' === ( $troubleshooting['partial_reason'] ?? null ) ) {
						echo esc_html(
							sprintf(
								/* translators: %d: number of diagnostic checks completed before stopping early. */
								_n( '%d check completed before diagnostics stopped early.', '%d checks completed before diagnostics stopped early.', $results_count, 'ran-booster' ),
								$results_count
							)
						);
					} else {
						echo esc_html(
							sprintf(
								/* translators: 1: number of diagnostic checks, 2: number of registered Git providers. */
								_n( '%1$d check run across Core and all %2$d registered Git providers.', '%1$d checks run across Core and all %2$d registered Git providers.', $results_count, 'ran-booster' ),
								$results_count,
								$provider_count
							)
						);
					}
					?>
				</p>
				<?php } ?>
			<?php if ( ! empty( $troubleshooting['partial'] ) ) { ?>
				<?php
				$partial_notice_text = $partial_messages[ $troubleshooting['partial_reason'] ?? '' ] ?? __( 'Diagnostics finished with partial results.', 'ran-booster' );
				if ( array() !== $skipped_providers ) {
					$partial_notice_text .= ' ' . sprintf(
						/* translators: %s: comma-separated Git provider names that were not checked. */
						__( 'Not checked: %s.', 'ran-booster' ),
						implode( ', ', $skipped_providers )
					);
				}
				\RAN\Admin\Component\AdminNotice::print_text(
					'warning',
					$partial_notice_text,
					array(
						'attributes' => array(
							'data-feedback-key' => 'troubleshooting_diagnostics_partial',
							'role'              => 'status',
						),
					)
				);
				?>
			<?php } ?>

			<div class="ran-booster-collection">
			<div class="ran-booster-data-table-wrap">
				<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-troubleshooting__table">
					<caption class="screen-reader-text"><?php esc_html_e( 'Booster diagnostic results', 'ran-booster' ); ?></caption>
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Check', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Action', 'ran-booster' ); ?></th>
					</tr></thead>
					<?php
					$local_results    = array();
					$provider_results = array();
					foreach ( $results as $result ) {
						if ( str_starts_with( $result['code'], 'local.' ) ) {
							$local_results[] = $result;
						} else {
							$provider_results[] = $result;
						}
					}

					$local_count = count( $local_results );
					foreach ( array(
						'local'    => $local_results,
						'provider' => $provider_results,
					) as $result_group => $group_results ) {
						if ( array() === $group_results ) {
							continue;
						}
						$stripe_start_attr = 'provider' === $result_group && 1 === $local_count % 2
							? ' data-stripe-start="even"'
							: '';
						?>
						<tbody class="ran-booster-troubleshooting__<?php echo esc_attr( $result_group ); ?>-results"<?php echo $stripe_start_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute literal. ?>>
						<?php foreach ( $group_results as $result ) { ?>
							<?php
							$diagnostic_status = $result['status'] ?? '';
							$diagnostic_status = isset( $status_labels[ $diagnostic_status ] ) ? $diagnostic_status : 'unknown';
							$status_label      = $status_labels[ $diagnostic_status ] ?? __( 'Unknown', 'ran-booster' );
							$status_tone       = $status_badge_tones[ $diagnostic_status ] ?? 'neutral';
							$status_intent     = $status_badge_intents[ $diagnostic_status ] ?? 'none';
							?>
						<tr>
							<th scope="row" data-label="<?php esc_attr_e( 'Check', 'ran-booster' ); ?>">
							<?php
								$check_parts  = explode( '.', $result['code'] );
								$check_prefix = $check_parts[0] ?? '';
								$check_family = $check_parts[1] ?? '';
								$check_labels = array(
									'runtime'             => __( 'WordPress runtime', 'ran-booster' ),
									'database'            => __( 'Database storage', 'ran-booster' ),
									'filesystem'          => __( 'Filesystem access', 'ran-booster' ),
									'destinations'        => __( 'Package destinations', 'ran-booster' ),
									'deployment_attempts' => __( 'Deployment history', 'ran-booster' ),
									'deployment_worker'   => __( 'Deployment worker', 'ran-booster' ),
									'credential'          => __( 'Credential access', 'ran-booster' ),
									'repository'          => __( 'Repository access', 'ran-booster' ),
								);
								$check_label  = $check_labels[ $check_family ] ?? __( 'Git provider check', 'ran-booster' );
								if ( $has_multiple_providers && '' === $selected_provider && is_string( $diagnostics_providers[ $check_prefix ] ?? null ) ) {
									$check_label = $diagnostics_providers[ $check_prefix ] . ': ' . $check_label;
								}
								echo esc_html( $check_label );
								?>
								<br><code class="description"><?php echo esc_html( $result['code'] ); ?></code></th>
							<td data-label="<?php esc_attr_e( 'Status', 'ran-booster' ); ?>"><?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $status_label, (string) $status_intent, array( 'class' => 'ran-booster-diagnostic-status ran-booster-diagnostic-status--' . $diagnostic_status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?></td>
							<td data-label="<?php esc_attr_e( 'Details', 'ran-booster' ); ?>"><?php echo esc_html( $result['message'] ); ?></td>
							<td data-label="<?php esc_attr_e( 'Action', 'ran-booster' ); ?>">
								<?php
								$can_open_troubleshooting_panel = current_user_can( 'manage_options' );
								if ( 'local.deployment_attempts.attention_required' === $result['code'] ) {
									echo wp_kses(
										sprintf(
											/* translators: 1: opening link tag to Deployment activity, or nothing; 2: closing link tag, or nothing. */
											esc_html__( 'Review %1$sDeployment activity%2$s and reconcile only after confirming the worker has stopped.', 'ran-booster' ),
											$can_open_troubleshooting_panel ? '<a href="' . esc_url( $troubleshooting_base . '&panel=activity' ) . '">' : '',
											$can_open_troubleshooting_panel ? '</a>' : ''
										),
										array( 'a' => array( 'href' => true ) )
									);
								} elseif ( 'local.database.schema_unavailable' === $result['code'] ) {
									echo wp_kses(
										sprintf(
											/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
											esc_html__( 'Booster database storage needs attention. Review %1$sInstallation%2$s before trying again.', 'ran-booster' ),
											$can_open_troubleshooting_panel ? '<a href="' . esc_url( $troubleshooting_base . '&panel=installation' ) . '">' : '',
											$can_open_troubleshooting_panel ? '</a>' : ''
										),
										array( 'a' => array( 'href' => true ) )
									);
								} else {
									echo esc_html( $result['remediation'] );
								}
								?>
							</td>
						</tr>
					<?php } ?>
					</tbody>
					<?php } ?>
				</table>
			</div>
			</div>

		</div>
		</div></div></div>
		<?php } ?>
	</div>
</section>
