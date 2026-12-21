<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Provider overview surface (repository access summary, public lookup profile,
 * and HTMX-swapped repository integration panels) included by views/provider.php.
 *
 * @var string $activity_url
 * @var string $add_webhook_url
 * @var list<array{type:string,display_name:string,settings_url:string}>|null $automatic_branch_packages
 * @var int|null $automatic_branch_packages_omitted
 * @var int|null $branch_repository_count
 * @var bool $credential_authority_held
 * @var int $credential_row_count
 * @var array{tone: string, status: string, heading: string, description: string, affected_packages?: list<array{type: string, identifier: string, display_name?: string, installed: bool, edit_url: ?string}>, affected_packages_omitted?: int} $credential_summary
 * @var bool $credentials_read_only
 * @var string $credentials_url
 * @var string $empty_repository_description
 * @var bool $has_credential_settings
 * @var bool $has_webhook_settings
 * @var string $install_plugin_url
 * @var string $install_theme_url
 * @var string $manual_setup_description
 * @var string $overview_url
 * @var array<string, mixed> $provider
 * @var string $provider_instructions_label
 * @var string $provider_task
 * @var array{configured_id: string, stale: bool}|null $public_lookup_profile
 * @var int $ready_webhook_profile_count
 * @var callable(string, bool, bool=): void $render_add_profile_action
 * @var callable(array<string, mixed>): void $render_credential_package_item
 * @var list<array{step:string,message_html:string}>|null $repository_enrichment_warnings
 * @var bool $repository_integration_available
 * @var bool $repository_inventory_available
 * @var string $repository_row_count_label
 * @var \RAN\Admin\Component\RepositoryTableRenderer $repository_table_renderer
 * @var list<array<string, mixed>> $repository_table_rows
 * @var string $repository_webhook_description
 * @var string $secrets_url
 * @var \RAN\Admin\Component\AdminStatusSummaryRenderer $status_summary_renderer
 * @var bool $storage_unavailable
 * @var array<string, string> $task_request_urls
 * @var array<string, string> $task_urls
 * @var int|null $verified_branch_repository_count
 * @var bool $webhook_assistance_provider_capable
 * @var bool $webhook_assistance_site_ready
 * @var string $webhook_endpoint
 * @var \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls|null $webhook_management
 * @var string $webhook_operations_url
 * @var bool|null $webhook_over_limit
 * @var int $webhook_row_count
 * @var array<string, mixed>|null $webhook_setup
 * @var list<string> $webhook_site_reasons
 * @var array{tone: string, status: string, heading: string, description: string} $webhook_summary
 * @var array{reason: string, label: string, description: string, rejected_at: string, time_label: string}|null $webhook_last_rejected
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/*
 * One shared "delivery not ready" notice, printed at the top of every
 * repository integrations sub-panel while the site cannot receive webhook
 * deliveries. Severity is always warning (yellow) because Push-to-Deploy
 * cannot receive deliveries regardless of whether the blocker is a site
 * address requirement or a storage failure.
 */
$render_webhook_delivery_notice = static function () use ( $webhook_assistance_provider_capable, $webhook_assistance_site_ready, $webhook_site_reasons ): void {
	if ( ! $webhook_assistance_provider_capable || $webhook_assistance_site_ready ) {
		return;
	}
	$reason_html = trim( implode( ' ', $webhook_site_reasons ) );
	$args        = array(
		'classes'    => array( 'ran-booster-push-deploy__notice' ),
		'attributes' => array( 'data-ran-booster-assistance-site-notice' => true ),
	);
	if ( '' !== $reason_html ) {
		$args['title'] = __( 'Push-to-Deploy is not ready.', 'ran-booster' );
		\RAN\Admin\Component\AdminNotice::print( 'warning', '<p>' . wp_kses_post( $reason_html ) . '</p>', $args );
	} else {
		\RAN\Admin\Component\AdminNotice::print_text( 'warning', __( 'Push-to-Deploy is not ready.', 'ran-booster' ), $args );
	}
};

if ( ! empty( $provider['credential_kinds'] ) ) {
	?>
	<section class="ran-booster-provider-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-access-tokens-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<header class="ran-booster-provider-section__header">
			<h3 id="ran-booster-access-tokens-heading" class="ran-booster-section__title"><?php esc_html_e( 'Repository access', 'ran-booster' ); ?></h3>
			<p class="ran-booster-section__description"><?php echo esc_html( __( 'Saved credentials are used for repository access.', 'ran-booster' ) ); ?></p>
		</header>
		<div class="ran-booster-provider-section__body">
			<?php
			$status_summary_renderer->render(
				$credential_summary['tone'],
				$credential_summary['heading'],
				$credential_summary['description'],
				static function () use ( $credential_row_count, $credentials_url, $has_credential_settings, $credential_authority_held, $storage_unavailable, $render_add_profile_action ): void {
					if ( 0 === $credential_row_count && $has_credential_settings && $credential_authority_held ) {
						$render_add_profile_action( 'access', false );
					} elseif ( ! $storage_unavailable || 0 < $credential_row_count ) {
						?>
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $credentials_url ); ?>"><?php esc_html_e( 'Manage credentials', 'ran-booster' ); ?></a>
						<?php
					}
				},
				$credential_summary['status'],
				is_string( $credential_summary['description_html'] ?? null ) ? $credential_summary['description_html'] : null
			);
			$credential_affected_packages = is_array( $credential_summary['affected_packages'] ?? null ) ? $credential_summary['affected_packages'] : array();
			$credential_affected_omitted  = max( 0, (int) ( $credential_summary['affected_packages_omitted'] ?? 0 ) );
	if ( array() !== $credential_affected_packages ) {
		?>
				<div class="ran-booster-provider-expiry-packages" data-ran-booster-credential-expiry-packages>
					<p class="description"><strong><?php esc_html_e( 'Affected packages:', 'ran-booster' ); ?></strong></p>
					<ul class="ran-booster-credential-usage__list">
				<?php foreach ( $credential_affected_packages as $affected_package ) { ?>
							<li><?php $render_credential_package_item( $affected_package ); ?></li>
						<?php } ?>
				<?php if ( 0 < $credential_affected_omitted ) { ?>
							<?php /* translators: %d is the number of additional packages not listed. */ ?>
							<li><?php echo esc_html( sprintf( _n( '%d more package', '%d more packages', $credential_affected_omitted, 'ran-booster' ), $credential_affected_omitted ) ); ?></li>
						<?php } ?>
					</ul>
				</div>
				<?php
	}
	?>
		</div>
	</div></div></section>
	<?php
}

if ( null !== $public_lookup_profile ) {
	require __DIR__ . '/../provider-public-lookup-profile.php';
}

if ( ! $repository_integration_available ) {
	return;
}
?>
<section class="ran-booster-provider-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-integrations-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
	<header class="ran-booster-provider-section__header">
		<h3 id="ran-booster-repository-integrations-heading" class="ran-booster-section__title"><?php esc_html_e( 'Repository integrations', 'ran-booster' ); ?></h3>
	</header>
	<div class="ran-booster-provider-section__body">
		<div
			id="ran-booster-provider-tasks"
			class="ran-booster-provider-tasks"
			hx-target="#ran-booster-provider-task-panel"
			hx-select="#ran-booster-provider-task-panel"
			hx-swap="outerHTML transition:false show:none"
			hx-push-url="true"
			hx-history="false"
			hx-sync="this:replace"
		>
			<nav class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::STRIP_CLASS ); ?>" aria-label="<?php esc_attr_e( 'Repository integration views', 'ran-booster' ); ?>" hx-boost="true" data-ran-booster-ui-navigation="thin">
				<ul class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::LIST_CLASS ); ?>">
				<?php
				foreach ( array(
					'repositories'   => __( 'Repositories', 'ran-booster' ),
					'push-to-deploy' => __( 'Push-to-Deploy', 'ran-booster' ),
				) as $task => $label ) {
					?>
					<li><a id="ran-booster-provider-task-tab-<?php echo esc_attr( $task ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::TAB_CLASS ); ?><?php echo $provider_task === $task ? ' current' : ''; ?>" href="<?php echo esc_url( $task_urls[ $task ] ); ?>" hx-get="<?php echo esc_url( $task_request_urls[ $task ] ); ?>" data-ran-booster-provider-task="<?php echo esc_attr( $task ); ?>" aria-controls="ran-booster-provider-task-panel" <?php echo $provider_task === $task ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a></li>
				<?php } ?>
				</ul>
				<p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress hidden>
					<span class="spinner is-active" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php esc_html_e( 'Loading Git provider details…', 'ran-booster' ); ?></span>
				</p>
			</nav>
			<?php
			\RAN\Admin\Component\AdminNotice::print_text(
				'error',
				__( 'Booster could not load that Git provider view. The current view is unchanged; choose the task again to retry.', 'ran-booster' ),
				array(
					'classes'    => array( 'ran-booster-provider-task-error' ),
					'attributes' => array(
						'data-ran-booster-provider-task-error' => true,
						'tabindex' => '-1',
						'hidden'   => true,
					),
				)
			);
			if ( 'push-to-deploy' === $provider_task ) {
				?>
				<section id="ran-booster-provider-task-panel" class="ran-booster-provider-task-panel" data-ran-booster-provider-task="push-to-deploy" aria-labelledby="ran-booster-provider-task-tab-push-to-deploy">
				<?php if ( empty( $provider['capabilities']['webhooks'] ) ) { ?>
					<p><?php esc_html_e( 'Push-to-Deploy guidance is unavailable for this provider.', 'ran-booster' ); ?></p>
					<?php
				} else {
					$push_to_deploy_provider_label               = is_string( $provider['label'] ?? null ) ? $provider['label'] : '';
					$branch_repo_count                           = is_int( $branch_repository_count ?? null ) ? $branch_repository_count : 0;
					$verified_branch_repo_count                  = is_int( $verified_branch_repository_count ?? null ) ? $verified_branch_repository_count : 0;
					$automatic_packages                          = is_array( $automatic_branch_packages ?? null ) ? $automatic_branch_packages : array();
					$automatic_packages_omitted_count            = is_int( $automatic_branch_packages_omitted ?? null ) ? $automatic_branch_packages_omitted : 0;
					$secrets_over_limit                          = true === ( $webhook_over_limit ?? false );
					$push_readiness                              = \RAN\Admin\WebhookManagement\WebhookReadiness::push_readiness_summary(
						$webhook_assistance_provider_capable,
						$webhook_assistance_site_ready,
						$storage_unavailable,
						$ready_webhook_profile_count,
						$secrets_over_limit,
						$branch_repo_count,
						$verified_branch_repo_count
					);
					[ $receiver_row_state, $receiver_row_value ] = match ( true ) {
						! $webhook_assistance_provider_capable => array( 'is-pending', __( 'Readiness not assessed', 'ran-booster' ) ),
						$webhook_assistance_site_ready         => array( 'is-ok', __( 'Ready for public HTTPS delivery', 'ran-booster' ) ),
						default                                => array( 'is-warning', __( 'Not ready for Git provider delivery', 'ran-booster' ) ),
					};
					$secrets_row_state = match ( true ) {
						$secrets_over_limit              => 'is-error',
						0 < $ready_webhook_profile_count => 'is-ok',
						default                          => 'is-warning',
					};
					$secrets_row_value      = $secrets_over_limit
						? __( 'Deliveries refused: over the secret limit', 'ran-booster' )
						: sprintf( /* translators: %d is the number of locally ready signing profiles. */ _n( '%d ready locally', '%d ready locally', $ready_webhook_profile_count, 'ran-booster' ), $ready_webhook_profile_count );
					$branch_repos_row_state = match ( true ) {
						0 >= $branch_repo_count                           => 'is-neutral',
						$verified_branch_repo_count < $branch_repo_count  => 'is-warning',
						default                                           => 'is-ok',
					};
					$automatic_package_total = count( $automatic_packages ) + $automatic_packages_omitted_count;
					$automatic_row_state     = 0 < $automatic_package_total ? 'is-info' : 'is-neutral';
					$automatic_row_value     = 0 === $automatic_package_total
						? __( "None yet. Set a Branch package's Updates to Automatic.", 'ran-booster' )
						: sprintf( /* translators: %d is the number of Branch packages set to Automatic. */ _n( '%d package', '%d packages', $automatic_package_total, 'ran-booster' ), $automatic_package_total );
	?>
				<div class="ran-booster-provider-task-panel__heading">
					<div>
						<p class="ran-booster-section__description"><?php echo esc_html( sprintf( /* translators: %s is the repository provider name. */ __( 'Updates a Branch package on this site when you push to its branch on %s, via a webhook trigger.', 'ran-booster' ), $push_to_deploy_provider_label ) ); ?></p>
					</div>
				</div>
					<?php
					if ( is_array( $webhook_last_rejected ?? null )
						&& is_string( $webhook_last_rejected['reason'] ?? null )
						&& '' !== $webhook_last_rejected['reason']
						&& is_string( $webhook_last_rejected['rejected_at'] ?? null )
						&& '' !== $webhook_last_rejected['rejected_at']
					) {
						$rejected_description_html = is_string( $webhook_last_rejected['description_html'] ?? null ) && '' !== $webhook_last_rejected['description_html']
							? wp_kses( $webhook_last_rejected['description_html'], array( 'a' => array( 'href' => true ) ) )
							: esc_html( (string) ( $webhook_last_rejected['description'] ?? '' ) );
						$rejected_body             = '<p>' . $rejected_description_html . '</p><p>'
							. sprintf(
								/* translators: 1: closed webhook rejection reason code HTML element, 2: UTC timestamp HTML element. */
								esc_html__( 'Reason code: %1$s · Recorded %2$s', 'ran-booster' ),
								'<code>' . esc_html( $webhook_last_rejected['reason'] ) . '</code>',
								'<time datetime="' . esc_attr( $webhook_last_rejected['rejected_at'] ) . '">' . esc_html( (string) ( $webhook_last_rejected['time_label'] ?? $webhook_last_rejected['rejected_at'] ) ) . '</time>'
							) . '</p>';
						\RAN\Admin\Component\AdminNotice::print(
							'warning',
							$rejected_body,
							array(
								'title'      => sprintf(
									/* translators: %s: human-readable webhook intake rejection summary. */
									__( 'Last rejected webhook intake: %s', 'ran-booster' ),
									(string) ( $webhook_last_rejected['label'] ?? '' )
								),
								'classes'    => array( 'ran-booster-push-deploy__notice' ),
								'attributes' => array( 'data-ran-booster-webhook-last-rejected' => $webhook_last_rejected['reason'] ),
							)
						);
					}
					?>
					<div data-ran-booster-ui-disclosure="provider-push-readiness" data-ran-booster-ui-disclosure-density="compact">
						<details data-ran-booster-ui-disclosure-fallback class="ran-booster-provider-disclosure ran-booster-disclosure ran-booster-push-readiness-disclosure"<?php echo $push_readiness['open'] ? ' open' : ''; ?>>
							<summary>
								<span data-ran-booster-ui-disclosure-heading="h4"><?php esc_html_e( 'Readiness', 'ran-booster' ); ?></span>
								<span data-ran-booster-ui-disclosure-meta>
									<?php if ( ! in_array( $push_readiness['state'], array( 'set_up', 'neutral' ), true ) ) { ?>
										<span class="ran-booster-push-readiness-disclosure__summary"><?php echo esc_html( $push_readiness['summary'] ); ?></span>
									<?php } ?>
									<?php \RAN\Admin\Component\StatusBadge::print_intent( $push_readiness['badge'], $push_readiness['badge_intent'] ); ?>
								</span>
							</summary>
							<div data-ran-booster-ui-disclosure-content class="ran-booster-provider-disclosure__body ran-booster-disclosure__body ran-booster-readiness-disclosure__body">
								<ul class="ran-booster-readiness-list ran-booster-push-readiness__list">
									<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $receiver_row_state ); ?>">
										<?php \RAN\Admin\Component\NoticeIcon::print_state( $receiver_row_state ); ?>
										<strong><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></strong>
										<span class="ran-booster-push-readiness__value"><?php echo esc_html( $receiver_row_value ); ?></span>
									</li>
									<?php if ( ! $storage_unavailable ) { ?>
										<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $secrets_row_state ); ?>">
											<?php \RAN\Admin\Component\NoticeIcon::print_state( $secrets_row_state ); ?>
											<strong><?php esc_html_e( 'Webhook secrets', 'ran-booster' ); ?></strong>
											<span class="ran-booster-push-readiness__value"><?php echo esc_html( $secrets_row_value ); ?></span>
											<?php if ( $has_webhook_settings ) { ?>
												<div class="ran-booster-push-readiness__actions">
													<?php
													if ( 0 === $webhook_row_count && ! $secrets_over_limit && ! $credentials_read_only && $credential_authority_held ) {
														$readiness_create_webhook_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $provider['code'] ) );
														?>
														<a href="<?php echo esc_url( $add_webhook_url ); ?>" class="ran-booster-open-credential-modal" data-modal="webhook" data-nonce="<?php echo esc_attr( $readiness_create_webhook_nonce ); ?>"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></a>
													<?php } else { ?>
														<a href="<?php echo esc_url( $secrets_url ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
													<?php } ?>
												</div>
											<?php } ?>
										</li>
									<?php } ?>
									<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $branch_repos_row_state ); ?>">
										<?php \RAN\Admin\Component\NoticeIcon::print_state( $branch_repos_row_state ); ?>
										<strong><?php esc_html_e( 'A webhook on each Branch repository', 'ran-booster' ); ?></strong>
										<span class="ran-booster-push-readiness__value"><?php echo esc_html( $push_readiness['verified_label'] ); ?></span>
										<?php if ( 0 < $branch_repo_count ) { ?>
											<div class="ran-booster-push-readiness__actions"><a href="#ran-booster-receiver-setup"><?php esc_html_e( 'Set up a webhook', 'ran-booster' ); ?></a></div>
										<?php } ?>
									</li>
									<li class="ran-booster-readiness-item ran-booster-push-readiness__item <?php echo esc_attr( $automatic_row_state ); ?>">
										<?php \RAN\Admin\Component\NoticeIcon::print_state( $automatic_row_state ); ?>
										<strong><?php esc_html_e( 'Packages set to Automatic', 'ran-booster' ); ?></strong>
										<span class="ran-booster-push-readiness__value"><?php echo esc_html( $automatic_row_value ); ?></span>
										<?php if ( array() !== $automatic_packages || 0 < $automatic_packages_omitted_count ) { ?>
											<div class="ran-booster-push-readiness__actions">
												<ul class="ran-booster-push-readiness__packages">
													<?php foreach ( $automatic_packages as $automatic_package ) { ?>
														<li>
															<?php if ( '' !== $automatic_package['settings_url'] ) { ?>
																<a href="<?php echo esc_url( $automatic_package['settings_url'] ); ?>"><?php echo esc_html( $automatic_package['display_name'] ); ?></a>
															<?php } else { ?>
																<?php echo esc_html( $automatic_package['display_name'] ); ?>
															<?php } ?>
														</li>
													<?php } ?>
													<?php if ( 0 < $automatic_packages_omitted_count ) { ?>
														<?php /* translators: %d is the number of additional packages not listed. */ ?>
														<li><?php echo esc_html( sprintf( _n( '%d more package', '%d more packages', $automatic_packages_omitted_count, 'ran-booster' ), $automatic_packages_omitted_count ) ); ?></li>
													<?php } ?>
												</ul>
											</div>
										<?php } ?>
									</li>
								</ul>
							</div>
						</details>
					</div>
					<?php
					$receiver_rows = array_values(
						array_filter(
							$repository_table_rows,
							static fn ( array $receiver_row ): bool => '' !== ( is_string( $receiver_row['detail_url'] ?? null ) ? $receiver_row['detail_url'] : '' ) && empty( $receiver_row['historical'] ) && '' !== ( is_string( $receiver_row['repository_id'] ?? null ) ? $receiver_row['repository_id'] : '' )
						)
					);
					$receiver_tabs = array() !== $receiver_rows && null !== $webhook_management && $webhook_management->supports_provider( $provider['code'] );
					$receiver_form = array();
					parse_str( substr( (string) strstr( $overview_url, '?' ), 1 ), $receiver_form );
					unset( $receiver_form['repository'], $receiver_form['panel'] );
					?>
				<section id="ran-booster-receiver-setup" class="ran-booster-settings-section ran-booster-card ran-booster-provider-receiver" data-ran-booster-card="provider" data-ran-booster-receiver-setup><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
					<?php if ( $receiver_tabs ) { ?>
					<div class="ran-booster-provider-receiver__tabs" data-ran-booster-receiver-tabs data-ran-booster-receiver-tabs-label="<?php esc_attr_e( 'Webhook setup', 'ran-booster' ); ?>">
					<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated" data-ran-booster-receiver-panel-label="<?php esc_attr_e( 'Automated setup', 'ran-booster' ); ?>">
						<?php $render_webhook_delivery_notice(); ?>
						<p class="ran-booster-section__description"><?php esc_html_e( 'Booster can set up a Push-to-Deploy webhook for you. Choose a repository below to get started.', 'ran-booster' ); ?></p>
						<form class="ran-booster-provider-receiver__form" method="get" action="<?php echo esc_url( (string) strtok( $overview_url, '?' ) ); ?>">
							<?php
							foreach ( $receiver_form as $receiver_field => $receiver_value ) {
								if ( is_scalar( $receiver_value ) ) {
									?>
									<input type="hidden" name="<?php echo esc_attr( (string) $receiver_field ); ?>" value="<?php echo esc_attr( (string) $receiver_value ); ?>">
									<?php
								}
							}
							?>
							<input type="hidden" name="panel" value="repositories">
							<div class="ran-booster-provider-receiver__field">
								<label for="ran-booster-receiver-repository"><?php esc_html_e( 'Repository (required)', 'ran-booster' ); ?></label>
								<select id="ran-booster-receiver-repository" name="repository" required data-ran-booster-receiver-repository>
									<option value=""><?php esc_html_e( 'Choose a repository', 'ran-booster' ); ?></option>
									<?php
									foreach ( $receiver_rows as $receiver_row ) {
										$receiver_name = is_string( $receiver_row['repository'] ?? null ) ? $receiver_row['repository'] : '';
										$receiver_set  = false;
										$receiver_open = ! empty( $receiver_row['has_branch_consumer'] );
										foreach ( is_array( $receiver_row['details'] ?? null ) ? $receiver_row['details'] : array() as $receiver_detail ) {
											if ( is_array( $receiver_detail ) && 'core:webhook-recorded-status' === ( $receiver_detail['key'] ?? null ) ) {
												$receiver_set = true === ( $receiver_detail['recorded'] ?? false ) && false !== ( $receiver_detail['identified'] ?? true );
												break;
											}
										}
										?>
										<option value="<?php echo esc_attr( (string) $receiver_row['repository_id'] ); ?>" data-ran-booster-webhook-set="<?php echo $receiver_set ? 'true' : 'false'; ?>"<?php echo $receiver_open ? '' : ' disabled'; ?>>
											<?php
											if ( ! $receiver_open ) {
												/* translators: %s: repository name. */
												echo esc_html( sprintf( __( '%s — Push-to-Deploy ineligible', 'ran-booster' ), $receiver_name ) );
											} else {
												echo esc_html(
													$receiver_set
														/* translators: %s: repository name. */
														? sprintf( __( '%s — webhook set up', 'ran-booster' ), $receiver_name )
														: $receiver_name
												);
											}
											?>
										</option>
									<?php } ?>
								</select>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, false ) ); ?>" data-ran-booster-receiver-submit><?php esc_html_e( 'Manage webhook', 'ran-booster' ); ?></button>
							</div>
						</form>
					</div>
					<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual" data-ran-booster-receiver-panel-label="<?php esc_attr_e( 'Manual setup', 'ran-booster' ); ?>">
					<?php } else { ?>
					<div class="ran-booster-provider-receiver__panel">
						<?php $render_webhook_delivery_notice(); ?>
					<?php } ?>
				<p class="ran-booster-section__description"><?php esc_html_e( 'Generate a webhook for Push-to-Deploy manually using these values. Use a unique generated secret for each repository.', 'ran-booster' ); ?></p>
				<dl class="ran-booster-webhook-endpoint ran-booster-summary-grid">
					<div>
						<dt id="ran-booster-webhook-url-label"><?php esc_html_e( 'Payload URL', 'ran-booster' ); ?></dt>
						<dd><span class="ran-booster-webhook-url" data-copy-value-tools><input type="text" class="regular-text code" value="<?php echo esc_attr( $webhook_endpoint ); ?>" readonly aria-labelledby="ran-booster-webhook-url-label" data-copy-value>
							<?php
							$copy_label    = __( 'Copy payload URL', 'ran-booster' );
							$copy_disabled = '' === $webhook_endpoint;
							require __DIR__ . '/../copy-button.php';
							?>
							<span class="ran-booster-portability__password-status" data-copy-value-status data-copied-message="<?php esc_attr_e( 'Payload URL copied to the clipboard.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The payload URL is selected; use your browser copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span></span></dd>
					</div>
					<div><dt><?php esc_html_e( 'Content type', 'ran-booster' ); ?></dt><dd><code>application/json</code></dd></div>
					<?php if ( null !== $webhook_setup ) { ?>
						<div><dt><?php esc_html_e( 'Event', 'ran-booster' ); ?></dt><dd><?php echo esc_html( $webhook_setup['event'] ); ?></dd></div><?php } ?>
				</dl>
					<?php if ( null !== $webhook_setup ) { ?>
					<div data-ran-booster-ui-disclosure="provider-webhook-setup" data-ran-booster-ui-disclosure-density="compact">
					<details data-ran-booster-ui-disclosure-fallback class="ran-booster-provider-disclosure ran-booster-disclosure">
						<summary><?php esc_html_e( 'Detailed manual setup and troubleshooting', 'ran-booster' ); ?></summary>
						<div data-ran-booster-ui-disclosure-content class="ran-booster-provider-disclosure__body ran-booster-disclosure__body">
							<p><?php echo esc_html( $manual_setup_description ); ?></p>
							<ol><li><?php esc_html_e( 'Paste the payload URL and a matching webhook secret.', 'ran-booster' ); ?></li><li><?php esc_html_e( 'Keep SSL verification enabled and select the push event.', 'ran-booster' ); ?></li><li><?php esc_html_e( 'Trigger a delivery and confirm the Git provider records a successful response.', 'ran-booster' ); ?></li></ol>
							<p><?php esc_html_e( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', 'ran-booster' ); ?></p>
							<p><?php esc_html_e( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', 'ran-booster' ); ?></p>
							<p><a href="<?php echo esc_url( $webhook_operations_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the webhook operations guide', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
							<p><a href="<?php echo esc_url( $webhook_setup['documentation_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $provider_instructions_label ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
							<?php if ( $webhook_setup['documentation_url'] !== $webhook_setup['delivery_documentation_url'] ) { ?>
								<p><a href="<?php echo esc_url( $webhook_setup['delivery_documentation_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Delivery troubleshooting', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
							<?php } ?>
						</div>
					</details></div>
				<?php } else { ?>
					<p><?php esc_html_e( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', 'ran-booster' ); ?></p>
					<p><?php esc_html_e( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', 'ran-booster' ); ?></p>
					<p><a href="<?php echo esc_url( $webhook_operations_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the webhook operations guide', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
					<p><a href="<?php echo esc_url( $task_urls['repositories'] ); ?>" hx-get="<?php echo esc_url( $task_request_urls['repositories'] ); ?>" hx-boost="true"><?php esc_html_e( 'Manage repositories', 'ran-booster' ); ?></a></p>
				<?php } ?>
					</div>
					<?php if ( $receiver_tabs ) { ?>
					</div>
					<?php } ?>
				</div></div></section>
					<?php if ( $has_webhook_settings ) { ?>
						<section class="ran-booster-settings-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-webhook-secrets-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
							<header class="ran-booster-provider-section__header">
								<h4 id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title"><?php esc_html_e( 'Webhook secrets', 'ran-booster' ); ?></h4>
								<p class="ran-booster-section__description"><?php esc_html_e( 'Webhook secrets verify repository webhook deliveries.', 'ran-booster' ); ?></p>
							</header>
							<div class="ran-booster-provider-section__body">
								<?php
								$status_summary_renderer->render(
									$webhook_summary['tone'],
									$webhook_summary['heading'],
									$webhook_summary['description'],
									static function () use ( $secrets_url, $storage_unavailable, $webhook_row_count, $credential_authority_held, $render_add_profile_action ): void {
										if ( 0 === $webhook_row_count && $credential_authority_held ) {
											$render_add_profile_action( 'webhook', false );
										} elseif ( ! $storage_unavailable ) {
											?>
											<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $secrets_url ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
											<?php
										}
									},
									$webhook_summary['status'],
									is_string( $webhook_summary['description_html'] ?? null ) ? $webhook_summary['description_html'] : null
								);
						?>
							</div>
						</div></div></section>
					<?php } ?>
				<?php } ?>
				<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $activity_url ); ?>"><?php esc_html_e( 'View activity', 'ran-booster' ); ?></a></p>
			</section>
			<?php } else { ?>
			<section id="ran-booster-provider-task-panel" class="ran-booster-provider-task-panel" data-ran-booster-provider-task="repositories" aria-labelledby="ran-booster-managed-webhook-repositories-heading">
				<div class="ran-booster-provider-task-panel__heading">
					<div>
						<h4 id="ran-booster-managed-webhook-repositories-heading" class="ran-booster-section__title"><?php esc_html_e( 'Managed repositories', 'ran-booster' ); ?></h4>
						<p class="ran-booster-section__description"><?php echo esc_html( $repository_webhook_description ); ?></p>
					</div>
				</div>
				<?php
				foreach ( is_array( $repository_enrichment_warnings ?? null ) ? $repository_enrichment_warnings : array() as $enrichment_warning ) {
					\RAN\Admin\Component\AdminNotice::print(
						'warning',
						'<p>' . wp_kses_post( $enrichment_warning['message_html'] ) . '</p>',
						array(
							'classes'    => array( 'ran-booster-provider__notice' ),
							'attributes' => array( 'data-ran-booster-repository-enrichment-warning' => $enrichment_warning['step'] ),
						)
					);
				}
				$installation_troubleshooting_url = current_user_can( 'manage_options' )
					? \RAN\Admin\WebhookManagement\WebhookManagementAdminUrl::for_path( 'admin.php?page=ran-booster&tab=troubleshooting&panel=installation' )
					: null;
				if ( array() !== $repository_table_rows ) {
					if ( ! $repository_inventory_available ) {
						?>
						<p class="description"><?php echo wp_kses( \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( /* translators: 1: opening link tag to Installation troubleshooting; 2: closing link tag. */ __( '%1$sRepository inventory%2$s is unavailable; shown records may be incomplete.', 'ran-booster' ), $installation_troubleshooting_url, true, false ), array( 'a' => array( 'href' => true ) ) ); ?></p>
					<?php } ?>
				<div class="ran-booster-collection">
				<div class="ran-booster-provider-repository-tools ran-booster-collection__toolbar">
					<label class="screen-reader-text" for="ran-booster-provider-repository-search"><?php esc_html_e( 'Filter managed repositories', 'ran-booster' ); ?></label>
					<input id="ran-booster-provider-repository-search" type="search" placeholder="<?php esc_attr_e( 'Filter managed repositories…', 'ran-booster' ); ?>" data-ran-booster-provider-repository-filter>
					<span
						data-ran-booster-provider-repository-count
						aria-live="polite"
					>
						<?php echo esc_html( $repository_row_count_label ); ?>
					</span>
				</div>
					<?php $repository_table_renderer->render( 'ran-booster-managed-webhook-repositories-heading', $repository_table_rows ); ?>
				</div>
			<?php } elseif ( $repository_inventory_available ) { ?>
				<div class="ran-booster-provider-empty-actions">
					<p><?php echo esc_html( $empty_repository_description ); ?></p>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $install_plugin_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'blocks', '', 15 ); ?><span><?php esc_html_e( 'Install a plugin', 'ran-booster' ); ?></span></a>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $install_theme_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'site-frame', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Install a theme', 'ran-booster' ); ?></span></a>
				</div>
			<?php } else { ?>
				<p class="description"><?php echo wp_kses( \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( /* translators: 1: opening link tag to Installation troubleshooting; 2: closing link tag. */ __( '%1$sManaged repository status%2$s is temporarily unavailable.', 'ran-booster' ), $installation_troubleshooting_url, true, false ), array( 'a' => array( 'href' => true ) ) ); ?></p>
			<?php } ?>
			</section>
			<?php } ?>
		</div>
	</div>
</div></div></section>
