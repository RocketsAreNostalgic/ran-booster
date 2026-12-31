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
	<?php \RAN\Admin\Component\PageHeader::print( 'tools', __( 'Troubleshooting', 'ran-booster' ), 'ran-booster-troubleshooting-heading', __( 'Run protected checks, temporarily capture Booster events, or review recent update activity.', 'ran-booster' ) ); ?>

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
			$no_providers_body = \RAN\Admin\GitHubSupplierNotice::active_recovery_html();
			if ( null === $no_providers_body ) {
				$no_providers_cause = is_string( $troubleshooting['github_supplier'] ?? null ) && '' !== trim( $troubleshooting['github_supplier'] )
					? trim( $troubleshooting['github_supplier'] )
					: '';
				$can_manage_plugins = is_multisite() ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
				$wp_plugins_url     = $can_manage_plugins
					? ( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) )
					: null;
				$generic_recovery   = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
					/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
					__( 'No Git provider is currently loaded, so provider diagnostics cannot run. Verify that RAN Booster and any Git provider add-ons are installed and active in %1$sPlugins%2$s.', 'ran-booster' ),
					$wp_plugins_url,
					true,
					false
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

			<?php ob_start(); ?>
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
			<?php
			\RAN\Admin\Component\AdminDisclosure::print_card(
				'troubleshooting-credential-check',
				esc_html__( 'Check credential or repository access (optional)', 'ran-booster' ),
				(string) ob_get_clean(),
				array(
					'heading_tag'      => 'h4',
					'density'          => 'compact',
					'description_html' => esc_html__( 'Checks credential and repository access only.', 'ran-booster' ),
					'classes'          => array( 'ran-booster-troubleshooting__specific' ),
					'open'             => $show_specific_form,
					'body_classes'     => array( 'ran-booster-troubleshooting__disclosure-body', 'ran-booster-troubleshooting__fields' ),
				)
			);
			?>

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
			<div class="ran-booster-data-table-wrap" role="region" tabindex="0" aria-label="<?php esc_attr_e( 'Booster diagnostic results', 'ran-booster' ); ?>">
				<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-troubleshooting__table">
					<caption class="screen-reader-text"><?php esc_html_e( 'Booster diagnostic results', 'ran-booster' ); ?></caption>
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Check', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Action', 'ran-booster' ); ?></th>
					</tr></thead>
					<?php
					$can_manage_options         = current_user_can( 'manage_options' );
					$can_manage_webhook_secrets = $can_manage_options && \RAN\Secrets\CredentialAuthority::held();
					// WordPress Site Health exists only at the site-admin screen (no wp-admin/network/site-health.php counterpart).
					$diagnostic_urls       = array(
						'activity'     => $can_manage_options ? $troubleshooting_base . '&panel=activity' : null,
						'installation' => $can_manage_options ? $troubleshooting_base . '&panel=installation' : null,
						'logging'      => $can_manage_options ? $troubleshooting_base . '&panel=logging' : null,
						'numeric'      => $can_manage_options ? $admin_base . '?page=ran-booster-settings#ran-booster-general-numeric' : null,
						'storage'      => $can_manage_options ? $admin_base . '?page=ran-booster-settings#ran-booster-storage' : null,
						'site_health'  => current_user_can( 'view_site_health_checks' ) ? admin_url( 'site-health.php' ) : null,
					);
					$remediation_templates = array(
						/* translators: 1: opening link tag to Activity, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_worker.cron_disabled', __( 'Confirm an external system cron job runs wp-cron.php or wp cron event run, or use Request deployment runner in %1$sActivity%2$s.', 'ran-booster' ), 'activity' ),
						/* translators: 1: opening link tag to Deployment activity, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_worker.wakeup_missing', __( 'Verify WordPress cron in Site Health, then refresh %1$sDeployment activity%2$s before resubmitting work.', 'ran-booster' ), 'activity' ),
						/* translators: 1: opening link tag to WordPress Site Health, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_worker.cron_lock_stuck', __( 'Check for a stalled PHP cron process or stuck doing_cron lock in %1$sSite Health%2$s before requesting the deployment runner.', 'ran-booster' ), 'site_health' ),
						/* translators: 1: opening link tag to WordPress Site Health, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_worker.wakeup_overdue', __( 'Check WP-Cron execution in %1$sSite Health%2$s and confirm wp-cron.php can run due events before resubmitting work.', 'ran-booster' ), 'site_health' ),
						/* translators: 1: opening link tag to WordPress Site Health, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_worker.cron_backlog', __( 'Review overdue WP-Cron tasks in %1$sSite Health%2$s; requesting the deployment runner may also trigger WordPress automatic updates.', 'ran-booster' ), 'site_health' ),
						/* translators: 1: opening link tag to WordPress Site Health, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_worker.cron_backlog', __( 'Review overdue WP-Cron tasks in %1$sSite Health%2$s; requesting the deployment runner will also run due WordPress cron tasks.', 'ran-booster' ), 'site_health' ),
						/* translators: 1: opening link tag to Booster Settings, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_attempts.retention_configuration_invalid', __( 'Set RAN_BOOSTER_HISTORY_ROWS to an integer from 200 through 100000 and RAN_BOOSTER_HISTORY_DAYS from 1 through 365 in %1$sBooster Settings%2$s or wp-config.php, then run diagnostics again.', 'ran-booster' ), 'numeric' ),
						/* translators: 1: opening link tag to Deployment activity, or nothing; 2: closing link tag, or nothing. */
						array( 'local.deployment_attempts.attention_required', __( 'Review %1$sDeployment activity%2$s and reconcile only after confirming the worker has stopped.', 'ran-booster' ), 'activity' ),
						/* translators: 1: opening link tag to Secure credential storage in Booster Settings, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Review %1$sSecure credential storage in Booster Settings%2$s to restore readable sidecar access.', 'ran-booster' ), 'storage' ),
						/* translators: 1: opening link tag to provider webhook signing secrets, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Verify that the webhook secret configured at the Git provider matches a %1$ssaved Booster signing secret%2$s for this provider.', 'ran-booster' ), 'secrets' ),
						/* translators: 1: opening link tag to provider webhook signing secrets, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Assign a repository-scoped or matching owner-scoped signing secret for the managed repository on the %1$sprovider tab%2$s.', 'ran-booster' ), 'secrets' ),
						/* translators: 1: opening link tag to provider webhook signing secrets, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Add a webhook signing secret on the %1$sprovider tab%2$s and configure the matching secret on the Git provider webhook.', 'ran-booster' ), 'secrets' ),
						/* translators: 1: opening link tag to provider webhook signing secrets, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Review and re-save the webhook signing secret on the %1$sprovider tab%2$s.', 'ran-booster' ), 'secrets' ),
						/* translators: 1: opening link tag to provider webhook signing secrets, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Remove unused webhook signing secrets on the %1$sprovider tab%2$s until the count is within the allowed limit.', 'ran-booster' ), 'secrets' ),
						/* translators: 1: opening link tag to provider webhook signing secrets, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Replace the %1$swebhook signing secret%2$s with a valid secret meeting the provider verification requirements.', 'ran-booster' ), 'secrets' ),
						/* translators: 1: opening link tag to temporary logging in Troubleshooting, or nothing; 2: closing link tag, or nothing. */
						array( 'local.webhook_intake.rejected', __( 'Review the provider Push-to-Deploy card and enable %1$stemporary logging in Troubleshooting%2$s if needed.', 'ran-booster' ), 'logging' ),
					);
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
								$remediation_html = null;
								if ( 'local.database.schema_unavailable' === $result['code'] && in_array( $result['remediation'], array( \RAN\Storage\DatabaseLifecycleFailure::translated_requirement(), \RAN\Storage\DatabaseLifecycleFailure::REQUIREMENT ), true ) ) {
									/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
									$remediation_html = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Booster database storage needs attention. Review %1$sInstallation%2$s before trying again.', 'ran-booster' ), $diagnostic_urls['installation'], true, false );
								} else {
									foreach ( $remediation_templates as list( $row_code, $template, $target ) ) {
										if ( $row_code !== $result['code'] || \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( $template, null, false ) !== $result['remediation'] ) {
											continue;
										}
										$remediation_url = $diagnostic_urls[ $target ] ?? null;
										if ( 'secrets' === $target && $can_manage_webhook_secrets ) {
											$matched   = array_values( array_filter( array_keys( $diagnostics_providers ), static fn ( mixed $code ): bool => is_string( $code ) && 1 === preg_match( '/(?<![a-z0-9_-])' . preg_quote( $code, '/' ) . ':/', (string) $result['message'] ) ) );
											$candidate = '' !== $selected_provider && isset( $diagnostics_providers[ $selected_provider ] )
												? $selected_provider
												: ( 1 === $provider_count ? array_key_first( $diagnostics_providers ) : ( 1 === count( $matched ) ? $matched[0] : null ) );
											if ( is_string( $candidate ) ) {
												try {
													$remediation_url = $admin_base . '?page=ran-booster&tab=' . rawurlencode( \RAN\RepositoryProvider\ProviderCode::parse( $candidate )->value ) . '&view=signing-secrets';
												} catch ( \RAN\RepositoryProvider\InvalidProviderCode ) {
													$remediation_url = null;
												}
											}
										}
										$remediation_html = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( $template, $remediation_url, true, false );
										break;
									}
								}
								echo wp_kses( $remediation_html ?? esc_html( $result['remediation'] ), array( 'a' => array( 'href' => true ) ) );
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
