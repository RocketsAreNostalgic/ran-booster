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
		'url'         => $troubleshooting_base . '&panel=installation',
		'request_url' => $troubleshooting_request . '&panel=installation',
	),
	array(
		'key'         => 'diagnostics',
		'label'       => __( 'Diagnostics', 'ran-booster' ),
		'url'         => $troubleshooting_base . '&panel=diagnostics',
		'request_url' => $troubleshooting_request . '&panel=diagnostics',
	),
	array(
		'key'         => 'activity',
		'label'       => __( 'Activity', 'ran-booster' ),
		'url'         => $troubleshooting_base . '&panel=activity',
		'request_url' => $troubleshooting_request . '&panel=activity',
	),
	array(
		'key'         => 'logging',
		'label'       => __( 'Logging', 'ran-booster' ),
		'url'         => $troubleshooting_base . '&panel=logging',
		'request_url' => $troubleshooting_request . '&panel=logging',
	),
	array(
		'key'         => 'support-report',
		'label'       => __( 'Diagnostic report', 'ran-booster' ),
		'url'         => $troubleshooting_base . '&panel=support-report',
		'request_url' => $troubleshooting_request . '&panel=support-report',
	),
);

$status_labels        = array(
	'pass'           => __( 'Passed', 'ran-booster' ),
	'warning'        => __( 'Warning', 'ran-booster' ),
	'fail'           => __( 'Failed', 'ran-booster' ),
	'not_configured' => __( 'Not configured', 'ran-booster' ),
);
$status_badge_tones   = array(
	'pass'           => 'ok',
	'warning'        => 'warning',
	'fail'           => 'error',
	'not_configured' => 'warning',
);
$status_badge_intents = array(
	'pass'           => 'stable',
	'warning'        => 'medium',
	'fail'           => 'high',
	'not_configured' => 'medium',
);
$partial_messages     = array(
	'local_incomplete'         => __( 'Local checks could not finish, so Git provider checks were not started.', 'ran-booster' ),
	'deadline_exhausted'       => __( 'The ten-second diagnostic deadline was reached. Completed checks are shown below.', 'ran-booster' ),
	'remote_calls_exhausted'   => __( 'The five-request Git provider budget was reached. Completed checks are shown below.', 'ran-booster' ),
	'provider_unavailable'     => __( 'The selected Git provider could not complete diagnostics. Local results are still available.', 'ran-booster' ),
	'provider_results_invalid' => __( 'The Git provider returned an unsafe or invalid diagnostic result, which Booster omitted.', 'ran-booster' ),
	'result_limit_exhausted'   => __( 'The eight-result limit was reached. Earlier results are shown below.', 'ran-booster' ),
);
$selected_provider    = $troubleshooting['selected_provider'] ?? '';
$results              = is_array( $troubleshooting['results'] ?? null ) ? $troubleshooting['results'] : array();
$credentials          = is_array( $troubleshooting['credentials'] ?? null ) ? $troubleshooting['credentials'] : array();
$credential_id        = is_string( $troubleshooting['credential_id'] ?? null ) ? $troubleshooting['credential_id'] : '';
$repository           = is_string( $troubleshooting['repository'] ?? null ) ? $troubleshooting['repository'] : '';
$show_specific_form   = '' !== $credential_id || '' !== $repository;
$core_self_update     = is_array( $troubleshooting['core_self_update'] ?? null )
	? $troubleshooting['core_self_update']
	: array();
$locator_hints        = is_array( $troubleshooting['provider_locator_hints'] ?? null ) ? $troubleshooting['provider_locator_hints'] : array();
$locator_examples     = array();
foreach ( $troubleshooting['providers'] ?? array() as $provider_code => $provider_label ) {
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
	<header class="ran-booster-page-shell__header ran-booster-troubleshooting__header">
		<h2 id="ran-booster-troubleshooting-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Troubleshooting', 'ran-booster' ); ?></h2>
		<p class="ran-booster-page-heading__description"><?php esc_html_e( 'Run protected checks, temporarily capture Booster events, or review recent update activity.', 'ran-booster' ); ?></p>
	</header>

	<div class="ran-booster-page-shell__body">
		<div class="notice notice-error inline ran-booster-provider-task-error ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-task-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'Booster could not load that Troubleshooting view. The current view is unchanged; choose the view again to retry.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
		<nav class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::STRIP_CLASS ); ?> ran-booster-troubleshooting__tabs" aria-label="<?php echo esc_attr( __( 'Troubleshooting views', 'ran-booster' ) ); ?>" hx-boost="true" hx-target="#ran-booster-troubleshooting-diagnostics-region" hx-select="#ran-booster-troubleshooting-diagnostics-region" hx-swap="outerHTML transition:false show:none" hx-push-url="true" hx-history="false" hx-sync="#ran-booster-troubleshooting-diagnostics-region:replace">
			<ul class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::LIST_CLASS ); ?>">
			<?php foreach ( $secondary_navigation as $secondary_item ) { ?>
				<?php $secondary_current = $troubleshooting_panel === $secondary_item['key']; ?>
				<li><a class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::TAB_CLASS ); ?><?php echo $secondary_current ? ' current' : ''; ?>" href="<?php echo esc_url( $secondary_item['url'] ); ?>"<?php echo $secondary_current ? ' aria-current="page"' : ''; ?> hx-get="<?php echo esc_url( $secondary_item['request_url'] ); ?>" aria-controls="ran-booster-troubleshooting-diagnostics-region"><?php echo esc_html( $secondary_item['label'] ); ?></a></li>
			<?php } ?>
			</ul>
			<p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress role="status" aria-live="polite" hidden><span class="spinner is-active" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Loading Troubleshooting view…', 'ran-booster' ); ?></span></p>
		</nav>

		<?php
		// The Diagnostics form, the Diagnostic report form and the Logging capture actions finish the Card with a footer band; Logging has none when the capture is unavailable or unreadable.
		$troubleshooting_footed = in_array( $troubleshooting_panel, array( 'diagnostics', 'support-report' ), true )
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
		<h3 class="ran-booster-section__title" id="ran-booster-run-diagnostics-heading"><?php esc_html_e( 'Run diagnostics', 'ran-booster' ); ?></h3>
		<p class="ran-booster-section__description"><?php esc_html_e( 'Choose a Git provider and run a health check.', 'ran-booster' ); ?></p>
		<div data-ran-booster-ui-disclosure="troubleshooting-skipped-releases" data-ran-booster-ui-disclosure-density="compact">
		<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback>
			<summary><?php esc_html_e( 'Why published releases may be skipped', 'ran-booster' ); ?></summary>
			<div class="ran-booster-disclosure__body" data-ran-booster-ui-disclosure-content>
				<p><?php esc_html_e( 'The release picker shows observations from its current bounded search, including skipped releases and whether the search stopped early. An empty search does not prove that the repository has no releases.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Listing checks release metadata. Selecting a release inspects its exact ZIP, including its published digest. Automatic preflight considers at most two candidates and continues only after incompatibility.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Open a managed package’s Releases settings or choose Releases while adding a package to see its current search. Troubleshooting does not fetch or retain that list.', 'ran-booster' ); ?></p>
				<p><a href="<?php echo esc_url( $admin_base . '?page=ran-booster-plugins' ); ?>"><?php esc_html_e( 'Manage plugins', 'ran-booster' ); ?></a> · <a href="<?php echo esc_url( $admin_base . '?page=ran-booster-themes' ); ?>"><?php esc_html_e( 'Manage themes', 'ran-booster' ); ?></a></p>
			</div>
		</details>
		</div>

	<form method="post" action="" class="ran-booster-troubleshooting__form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-troubleshooting-diagnostics-error" hx-post="" hx-target="#ran-booster-troubleshooting-diagnostics-region" hx-swap="outerHTML transition:true show:none" hx-sync="#ran-booster-troubleshooting-diagnostics-region:drop">
		<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-run-troubleshooting' ); ?>
		<input type="hidden" name="ran_booster[action]" value="run-troubleshooting">
		<div id="ran-booster-troubleshooting-diagnostics-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>

		<div class="ran-booster-troubleshooting__fields ran-booster-troubleshooting__provider-field">
			<p>
				<label for="ran-booster-troubleshooting-provider"><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></label>
				<select id="ran-booster-troubleshooting-provider" class="ran-booster-troubleshooting__provider" name="ran_booster[provider]" required>
					<?php foreach ( $troubleshooting['providers'] as $code => $label ) { ?>
						<option value="<?php echo esc_attr( $code ); ?>"<?php selected( $selected_provider, $code ); ?>><?php echo esc_html( $label ); ?></option>
					<?php } ?>
				</select>
			</p>
		</div>

		<div class="ran-booster-troubleshooting__specific" data-ran-booster-ui-disclosure="troubleshooting-credential-check" data-ran-booster-ui-disclosure-density="compact">
		<details data-ran-booster-ui-disclosure-fallback class="ran-booster-troubleshooting__disclosure ran-booster-disclosure"<?php echo $show_specific_form ? ' open' : ''; ?>>
			<summary aria-label="<?php esc_attr_e( 'Check credential or repository access (optional)', 'ran-booster' ); ?>"><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title"><?php esc_html_e( 'Check credential or repository access (optional)', 'ran-booster' ); ?></span>
				<span class="ran-booster-troubleshooting__entry-description"><?php esc_html_e( 'Checks credential and repository access only.', 'ran-booster' ); ?></span></span></summary>
			<div data-ran-booster-ui-disclosure-content class="ran-booster-troubleshooting__disclosure-body ran-booster-troubleshooting__fields ran-booster-disclosure__body">
				<p>
					<label for="ran-booster-troubleshooting-credential"><?php esc_html_e( 'Saved credential', 'ran-booster' ); ?> <span class="description"><?php esc_html_e( '(optional)', 'ran-booster' ); ?></span></label>
					<select id="ran-booster-troubleshooting-credential" class="ran-booster-troubleshooting__credential" name="ran_booster[credential_id]">
						<option value=""><?php esc_html_e( 'No saved credential (check public access)', 'ran-booster' ); ?></option>
						<?php
						foreach ( $credentials as $provider_code => $provider_credentials ) {
							if ( ! is_string( $provider_code ) || ! is_array( $provider_credentials ) ) {
								continue;
							}
							foreach ( $provider_credentials as $credential ) {
								$choice_id    = is_string( $credential['id'] ?? null ) ? $credential['id'] : '';
								$choice_label = is_string( $credential['label'] ?? null ) ? $credential['label'] : '';
								if ( '' === $choice_id || '' === $choice_label ) {
									continue;
								}
								?>
								<option value="<?php echo esc_attr( $choice_id ); ?>" data-provider="<?php echo esc_attr( $provider_code ); ?>"<?php selected( $selected_provider === $provider_code ? $credential_id : '', $choice_id ); ?><?php disabled( $selected_provider !== $provider_code ); ?><?php echo $selected_provider !== $provider_code ? ' hidden' : ''; ?>><?php echo esc_html( $choice_label ); ?></option>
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
		</div></div></div>

		<?php if ( 'diagnostics' === $troubleshooting_panel && ! empty( $troubleshooting['ran'] ) ) { ?>
			<?php
			$results_provider_label = is_string( $troubleshooting['providers'][ $selected_provider ] ?? null ) ? $troubleshooting['providers'][ $selected_provider ] : '';
			$results_count          = count( $results );
			?>
		<div class="ran-booster-card ran-booster-troubleshooting__results-card" data-ran-booster-card="troubleshooting"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<?php if ( isset( $troubleshooting['retention_available'] ) && ! $troubleshooting['retention_available'] ) { ?>
			<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'These results remain available below, but could not be retained for a later diagnostic report.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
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
				<?php } ?>
			<?php if ( ! empty( $troubleshooting['partial'] ) ) { ?>
				<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $partial_messages[ $troubleshooting['partial_reason'] ?? '' ] ?? __( 'Diagnostics finished with partial results.', 'ran-booster' ) ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
			<?php } ?>

			<div class="ran-booster-collection">
			<div class="ran-booster-data-table-wrap">
				<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-troubleshooting__table">
					<caption class="screen-reader-text"><?php esc_html_e( 'Booster diagnostic results', 'ran-booster' ); ?></caption>
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Status', 'ran-booster' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Check', 'ran-booster' ); ?></th>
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

					foreach ( array(
						'local'    => $local_results,
						'provider' => $provider_results,
					) as $result_group => $group_results ) {
						if ( array() === $group_results ) {
							continue;
						}
						?>
						<tbody class="ran-booster-troubleshooting__<?php echo esc_attr( $result_group ); ?>-results">
						<?php foreach ( $group_results as $result ) { ?>
							<?php
							$diagnostic_status = $result['status'] ?? '';
							$diagnostic_status = isset( $status_labels[ $diagnostic_status ] ) ? $diagnostic_status : 'unknown';
							$status_label      = $status_labels[ $diagnostic_status ] ?? __( 'Unknown', 'ran-booster' );
							$status_tone       = $status_badge_tones[ $diagnostic_status ] ?? 'neutral';
							$status_intent     = $status_badge_intents[ $diagnostic_status ] ?? 'none';
							?>
						<tr>
							<td data-label="<?php esc_attr_e( 'Status', 'ran-booster' ); ?>"><?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $status_label, (string) $status_intent, array( 'class' => 'ran-booster-diagnostic-status ran-booster-diagnostic-status--' . $diagnostic_status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?></td>
							<th scope="row" data-label="<?php esc_attr_e( 'Check', 'ran-booster' ); ?>">
							<?php
								$check_family = explode( '.', $result['code'] )[1] ?? '';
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
								echo esc_html( $check_labels[ $check_family ] ?? __( 'Git provider check', 'ran-booster' ) );
								?>
								<br><code class="description"><?php echo esc_html( $result['code'] ); ?></code></th>
							<td data-label="<?php esc_attr_e( 'Details', 'ran-booster' ); ?>"><?php echo esc_html( $result['message'] ); ?></td>
							<td data-label="<?php esc_attr_e( 'Action', 'ran-booster' ); ?>"><?php echo esc_html( $result['remediation'] ); ?></td>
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
