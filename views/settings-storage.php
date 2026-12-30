<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Renders the Settings -> General -> Secure credential storage disclosure card.
 *
 * Consumes the privileged Settings-only payload from Dashboard::get_settings(),
 * keeping background hosting mechanics in Popover hints and reserving warning
 * AdminNotice callouts for active risks and destructive recovery flows.
 *
 * @var array<string, mixed>|null $secrets_storage
 * @var array{key: string, message: string}|null $secrets_storage_error
 * @var string $credential_storage_documentation_url
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

$storage_constant             = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ? 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' : null;
$storage_status               = null === $secrets_storage ? '' : (string) ( $secrets_storage['status'] ?? '' );
$storage_reason_code          = null === $secrets_storage ? '' : (string) ( $secrets_storage['reason_code'] ?? '' );
$storage_candidate_path       = null === $secrets_storage ? null : ( $secrets_storage['candidate_path'] ?? null );
$storage_directory            = null === $secrets_storage
	? null
	: ( $secrets_storage['candidate_directory'] ?? ( is_string( $storage_candidate_path ) ? dirname( $storage_candidate_path ) : null ) );
$storage_status_labels        = array(
	'path_configured'         => __( 'Path configured', 'ran-booster' ),
	'storage_healthy'         => __( 'Healthy', 'ran-booster' ),
	'storage_needs_attention' => __( 'Storage needs attention', 'ran-booster' ),
	'setup_available'         => __( 'Setup available', 'ran-booster' ),
	'manual_required'         => __( 'Needs attention', 'ran-booster' ),
	'unsupported'             => __( 'Unavailable', 'ran-booster' ),
	'pending_verification'    => __( 'Verification pending', 'ran-booster' ),
);
$storage_status_intents       = array(
	'path_configured'         => 'none',
	'storage_healthy'         => 'stable',
	'storage_needs_attention' => 'medium',
	'setup_available'         => 'none',
	'manual_required'         => 'medium',
	'unsupported'             => 'high',
	'pending_verification'    => 'informational',
);
$storage_path_source          = null === $secrets_storage ? null : ( $secrets_storage['path_source'] ?? null );
$storage_path_source_labels   = array(
	'automatic' => __( 'Booster default', 'ran-booster' ),
	'manual'    => __( 'Configured path', 'ran-booster' ),
	'unknown'   => __( 'Unknown', 'ran-booster' ),
);
$storage_recovery             = null === $secrets_storage || ! is_array( $secrets_storage['recovery'] ?? null )
	? null
	: $secrets_storage['recovery'];
$storage_can_reset            = null !== $storage_recovery && true === ( $storage_recovery['can_reset'] ?? false );
$storage_file_mods_disabled   = null !== $secrets_storage && true === ( $secrets_storage['file_mods_disabled'] ?? false );
$storage_file_mods_cause      = null !== $secrets_storage && is_string( $secrets_storage['file_mods_disabled_cause'] ?? null )
	? trim( $secrets_storage['file_mods_disabled_cause'] )
	: '';
$storage_setup_unavailable    = $storage_file_mods_disabled && 'setup_available' === $storage_status && empty( $secrets_storage['can_provision'] );
$storage_recovery_state       = null !== $storage_recovery && is_string( $storage_recovery['state'] ?? null )
	? $storage_recovery['state']
	: '';
$storage_adopt_unavailable    = $storage_file_mods_disabled && 'available' === $storage_recovery_state && empty( $storage_recovery['can_adopt'] );
$storage_manual_reconnect     = 'manual_required' === $storage_recovery_state && is_array( $storage_recovery['config_alternatives'] ?? null );
$storage_reset_unavailable    = $storage_file_mods_disabled && 'reset_available' === $storage_recovery_state && ! $storage_can_reset;
$storage_is_reset             = $storage_can_reset || $storage_reset_unavailable;
$storage_is_key_reset         = $storage_is_reset
	&& ( 'database_key' === ( $storage_recovery['reset_scope'] ?? null )
		|| ( 'manual_required' === $storage_status && null === $storage_candidate_path && null === $storage_path_source ) );
$storage_custom_recovery_only = 'blocked' === $storage_recovery_state && 'automatic' !== $storage_path_source;
$storage_moved_site_recovery  = 'storage_needs_attention' === $storage_status
	&& 'storage_directory_unavailable' === $storage_reason_code
	&& null === $storage_recovery;
$storage_discarded_candidates = null === $secrets_storage || ! is_array( $secrets_storage['discarded_candidates'] ?? null )
	? array()
	: $secrets_storage['discarded_candidates'];
$storage_diagnostic_details   = null === $secrets_storage || ! is_array( $secrets_storage['diagnostic_details'] ?? null )
	? null
	: $secrets_storage['diagnostic_details'];
$storage_environment_context  = null === $secrets_storage || ! is_array( $secrets_storage['environment_context'] ?? null )
	? null
	: $secrets_storage['environment_context'];
$storage_env_context_html     = '';
if ( null !== $storage_environment_context && is_string( $storage_environment_context['php_process_identity'] ?? null ) ) {
	ob_start();
	?>
	<dl class="ran-booster-onboarding__storage-facts" data-ran-booster-storage-environment-context>
		<div class="ran-booster-onboarding__storage-fact--inline">
			<dt><?php esc_html_e( 'PHP process user', 'ran-booster' ); ?></dt>
			<dd><code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_environment_context['php_process_identity'] ); ?></code></dd>
		</div>
		<?php if ( is_string( $storage_environment_context['detected_webroot'] ?? null ) && '' !== $storage_environment_context['detected_webroot'] ) { ?>
			<div>
				<dt><?php echo esc_html( 'document_root' === ( $storage_environment_context['webroot_source'] ?? '' ) ? __( 'Detected webroot (DOCUMENT_ROOT)', 'ran-booster' ) : __( 'Detected WordPress root (ABSPATH)', 'ran-booster' ) ); ?></dt>
				<dd><code><?php echo esc_html( $storage_environment_context['detected_webroot'] ); ?></code></dd>
			</div>
		<?php } ?>
		<?php if ( is_string( $storage_environment_context['open_basedir'] ?? null ) && '' !== $storage_environment_context['open_basedir'] ) { ?>
			<div>
				<dt><?php esc_html_e( 'PHP open_basedir boundary', 'ran-booster' ); ?></dt>
				<dd><code><?php echo esc_html( $storage_environment_context['open_basedir'] ); ?></code></dd>
			</div>
		<?php } else { ?>
			<div class="ran-booster-onboarding__storage-fact--inline">
				<dt><?php esc_html_e( 'PHP open_basedir boundary', 'ran-booster' ); ?></dt>
				<dd><code class="ran-booster-onboarding__storage-inline"><?php esc_html_e( 'Not restricted', 'ran-booster' ); ?></code></dd>
			</div>
		<?php } ?>
	</dl>
	<?php
	$storage_env_context_html = (string) ob_get_clean();
}
$shows_storage_override = in_array( $storage_status, array( 'storage_needs_attention', 'manual_required' ), true )
	&& null === ( $secrets_storage['config_alternatives'] ?? null );
$has_storage_details    = in_array( $storage_status, array( 'path_configured', 'storage_healthy', 'storage_needs_attention' ), true );
$storage_cli_cron_risk  = in_array( $storage_status, array( 'storage_healthy', 'path_configured' ), true )
	&& 'unknown' === $storage_path_source;

$storage_site_origin_mismatch     = null !== $secrets_storage && true === ( $secrets_storage['site_origin_mismatch'] ?? false );
$storage_can_confirm_origin       = null !== $secrets_storage && true === ( $secrets_storage['can_confirm_site_origin'] ?? false );
$storage_confirm_unavailable      = $storage_file_mods_disabled && $storage_site_origin_mismatch && ! $storage_can_confirm_origin;
$storage_manual_override_docs_url = str_replace( '#ran-booster-credential-storage', '#ran-booster-manual-storage-override', $credential_storage_documentation_url );
// The Card rests closed only while storage is healthy and nothing needs a decision; every other state, and any recovery route, server-cron path warning, site-address mismatch, or action failure, opens it.
$has_storage_action_error    = is_array( $secrets_storage_error ?? null )
	&& is_string( $secrets_storage_error['key'] ?? null )
	&& is_string( $secrets_storage_error['message'] ?? null );
$storage_card_open           = 'storage_healthy' !== $storage_status || null !== $storage_recovery || $has_storage_action_error || $storage_cli_cron_risk || $storage_site_origin_mismatch;
$storage_inline_code_allowed = array( 'code' => array( 'class' => true ) );
$storage_inline_code         = static fn ( string $text ): string => '<code class="ran-booster-onboarding__storage-inline">' . esc_html( $text ) . '</code>';
$storage_code_html           = static fn ( string $template, string ...$codes ): string => wp_kses(
	vsprintf( esc_html( $template ), array_map( $storage_inline_code, $codes ) ),
	$storage_inline_code_allowed
);
$storage_echo_code           = static function ( string $template, string ...$codes ) use ( $storage_inline_code, $storage_inline_code_allowed ): void {
	echo wp_kses( vsprintf( esc_html( $template ), array_map( $storage_inline_code, $codes ) ), $storage_inline_code_allowed );
};
$storage_self_config_warning = __( 'When you configure storage yourself, you are responsible for keeping it private: choose a directory outside every web-served path (including aliases) and verify it stays private.', 'ran-booster' );
/* translators: 1: DOCUMENT_ROOT server key, 2: ABSPATH constant, 3: directory constant name, 4: wp-config.php filename. */
$storage_automatic_placement_html  = '<p>' . $storage_code_html( __( 'Automatic placement supports standard hosting layouts outside %1$s, %2$s, and standard webroot names (public_html, htdocs, www, httpdocs, public, web, html). On custom-named nested virtual hosts, set %3$s explicitly in %4$s.', 'ran-booster' ), 'DOCUMENT_ROOT', 'ABSPATH', 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php' ) . '</p>';
$storage_print_automatic_placement = static function () use ( $storage_automatic_placement_html ): void {
	echo '<div class="ran-booster-popover-anchor ran-booster-onboarding__storage-guidance" data-ran-booster-storage-placement-guidance>';
	echo '<p class="description">' . esc_html__( 'Placed automatically for standard hosting layouts.', 'ran-booster' ) . '</p>';
	\RAN\Admin\Component\Popover::print( __( 'About automatic placement', 'ran-booster' ), $storage_automatic_placement_html );
	echo '</div>';
};

?>
	<?php
	if ( null !== $secrets_storage ) {
		$storage_status_label = $storage_status_labels[ $storage_status ] ?? __( 'Status unknown', 'ran-booster' );
		ob_start();
		?>
			<?php if ( $has_storage_action_error ) { ?>
				<?php
				\RAN\Admin\Component\AdminNotice::print_text(
					'error',
					$secrets_storage_error['message'],
					array(
						'id'         => 'ran-booster-storage-error',
						'attributes' => array(
							'data-feedback-key' => $secrets_storage_error['key'],
							'role'              => 'alert',
							'tabindex'          => '-1',
						),
					)
				);
				?>
			<?php } ?>
			<?php if ( '' !== $storage_reason_code && in_array( $storage_status, array( 'storage_needs_attention', 'manual_required', 'unsupported' ), true ) ) { ?>
				<p class="description"><strong><?php esc_html_e( 'Diagnostic code:', 'ran-booster' ); ?></strong> <code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_reason_code ); ?></code></p>
			<?php } ?>
			<?php if ( null !== $storage_diagnostic_details && in_array( $storage_status, array( 'storage_needs_attention', 'manual_required', 'unsupported' ), true ) ) { ?>
				<dl class="ran-booster-onboarding__storage-facts" data-ran-booster-storage-diagnostic-details>
					<?php if ( is_string( $storage_diagnostic_details['cause_summary'] ?? null ) && '' !== $storage_diagnostic_details['cause_summary'] ) { ?>
						<div>
							<dt><?php esc_html_e( 'Detected cause', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( $storage_diagnostic_details['cause_summary'] ); ?></dd>
						</div>
					<?php } ?>
					<?php if ( is_string( $storage_diagnostic_details['rule_code'] ?? null ) && '' !== $storage_diagnostic_details['rule_code'] ) { ?>
						<div class="ran-booster-onboarding__storage-fact--inline">
							<dt><?php esc_html_e( 'Failing rule', 'ran-booster' ); ?></dt>
							<dd><code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_diagnostic_details['rule_code'] ); ?></code></dd>
						</div>
					<?php } ?>
					<?php if ( is_string( $storage_diagnostic_details['ownership_summary'] ?? null ) && '' !== $storage_diagnostic_details['ownership_summary'] ) { ?>
						<div class="ran-booster-onboarding__storage-fact--inline">
							<dt><?php esc_html_e( 'UID mismatch', 'ran-booster' ); ?></dt>
							<dd><code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_diagnostic_details['ownership_summary'] ); ?></code></dd>
						</div>
					<?php } ?>
					<?php if ( is_string( $storage_diagnostic_details['component'] ?? null ) && '' !== $storage_diagnostic_details['component'] ) { ?>
						<div>
							<dt><?php esc_html_e( 'Blocking component', 'ran-booster' ); ?></dt>
							<dd><code><?php echo esc_html( $storage_diagnostic_details['component'] ); ?></code></dd>
						</div>
					<?php } ?>
					<?php if ( is_string( $storage_diagnostic_details['open_basedir'] ?? null ) && '' !== $storage_diagnostic_details['open_basedir'] ) { ?>
						<div>
							<dt><?php esc_html_e( 'Active open_basedir', 'ran-booster' ); ?></dt>
							<dd><code><?php echo esc_html( $storage_diagnostic_details['open_basedir'] ); ?></code></dd>
						</div>
					<?php } ?>
				</dl>
			<?php } ?>

			<?php if ( $shows_storage_override || ( null !== $secrets_storage['config_alternatives'] && 'setup_available' !== $storage_status ) || 'manual' === $storage_path_source ) { ?>
				<p class="description"><?php echo esc_html( $storage_self_config_warning ); ?></p>
			<?php } ?>

			<?php if ( $storage_setup_unavailable || $storage_adopt_unavailable || $storage_reset_unavailable || $storage_confirm_unavailable ) { ?>
				<p id="ran-booster-storage-file-mods-reason" class="description" data-ran-booster-storage-file-mods-reason><?php esc_html_e( 'This site does not allow file changes, so Booster cannot change its secure storage.', 'ran-booster' ); ?><?php echo '' !== $storage_file_mods_cause ? ' ' . esc_html( $storage_file_mods_cause ) : ''; ?></p>
			<?php } ?>

			<?php if ( $secrets_storage['can_provision'] ) { ?>
				<form class="ran-booster-onboarding__storage-actions ran-booster-popover-anchor" method="post" action="<?php echo esc_url( $secrets_storage['action_url'] ); ?>" data-ran-booster-submit-busy>
					<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-create-secure-storage' ); ?>
					<input type="hidden" name="ran_booster[action]" value="create-secure-storage">
					<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Setting up…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Setting up default secure storage. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Set up default storage', 'ran-booster' ); ?></button>
					<?php
					/* translators: %s: wp-config.php filename. */
					\RAN\Admin\Component\Popover::print( __( 'About default storage setup', 'ran-booster' ), '<p>' . $storage_code_html( __( 'Booster checks a private location and, if it is safe, updates %s. The encrypted file and its separate database key are created when you save the first credential.', 'ran-booster' ), 'wp-config.php' ) . '</p>' . $storage_automatic_placement_html );
					?>
					<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				</form>
			<?php } elseif ( $storage_setup_unavailable ) { ?>
				<p class="ran-booster-onboarding__storage-actions">
					<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="ran-booster-storage-file-mods-reason"><?php esc_html_e( 'Set up default storage', 'ran-booster' ); ?></button>
				</p>
			<?php } ?>

			<?php if ( null !== $storage_recovery ) { ?>
				<div class="ran-booster-onboarding__storage-recovery">
						<h4>
							<?php
							echo esc_html(
								match ( true ) {
									$storage_is_key_reset         => __( 'Reset database encryption key', 'ran-booster' ),
									$storage_is_reset             => __( 'Start over with empty credential storage', 'ran-booster' ),
									$storage_custom_recovery_only => __( 'Storage recovery required', 'ran-booster' ),
									default                       => __( 'Existing Booster storage found', 'ran-booster' ),
								}
							);
							?>
						</h4>
						<p><?php echo esc_html( $storage_recovery['message'] ); ?></p>
						<?php if ( $storage_recovery['can_adopt'] || $storage_adopt_unavailable || $storage_manual_reconnect ) { ?>
							<?php if ( null !== ( $storage_recovery['candidate_directory'] ?? null ) ) { ?>
								<p class="description"><strong><?php esc_html_e( 'Verified storage directory:', 'ran-booster' ); ?></strong> <code><?php echo esc_html( $storage_recovery['candidate_directory'] ); ?></code></p>
							<?php } ?>
							<?php
							\RAN\Admin\Component\AdminNotice::print(
								'warning',
								/* translators: %s: encrypted secrets file name. */
								'<p>' . $storage_code_html( __( 'Verify this folder is not shared with a live or sibling site on this server (such as after copying a live database to staging) before reconnecting. Reconnecting a shared %s file means editing, rotating, or deleting credentials here changes the other site’s secrets.', 'ran-booster' ), 'ran-booster-store.json' ) . '</p>',
								array(
									'id'         => 'ran-booster-storage-shared-path-warning',
									'title'      => __( 'Check for a shared staging or live storage path before reconnecting', 'ran-booster' ),
									'attributes' => array(
										'data-ran-booster-storage-shared-path-warning' => 'reconnect',
									),
								)
							);
							?>
							<?php if ( $storage_recovery['can_adopt'] ) { ?>
								<form class="ran-booster-onboarding__storage-actions ran-booster-popover-anchor" method="post" action="<?php echo esc_url( $secrets_storage['action_url'] ); ?>" data-ran-booster-submit-busy>
									<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-adopt-secure-storage' ); ?>
									<input type="hidden" name="ran_booster[action]" value="adopt-secure-storage">
									<input type="hidden" name="ran_booster[recovery_token]" value="<?php echo esc_attr( $storage_recovery['token'] ); ?>">
									<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" aria-describedby="ran-booster-storage-shared-path-warning" data-ran-booster-busy-label="<?php esc_attr_e( 'Reconnecting…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Reconnecting existing secure storage. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Reconnect existing storage', 'ran-booster' ); ?></button>
									<?php
									/* translators: %s: wp-config.php filename. */
									\RAN\Admin\Component\Popover::print( __( 'What this check proves', 'ran-booster' ), '<p>' . $storage_code_html( __( 'This proves decryption, canonical storage and the current registered Git provider credential shape. It does not contact a Git provider or prove that a credential is still active. Reconnecting changes only Booster’s owned %s pointer; it does not move or delete files.', 'ran-booster' ), 'wp-config.php' ) . '</p>' );
									?>
									<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
								</form>
							<?php } elseif ( $storage_adopt_unavailable ) { ?>
								<p class="ran-booster-onboarding__storage-actions">
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" disabled aria-disabled="true" aria-describedby="ran-booster-storage-file-mods-reason"><?php esc_html_e( 'Reconnect existing storage', 'ran-booster' ); ?></button>
								</p>
							<?php } else { ?>
								<?php /* translators: %s: wp-config.php filename. */ ?>
								<p><?php $storage_echo_code( __( 'Update the constant in %s to reconnect this verified storage path:', 'ran-booster' ), 'wp-config.php' ); ?></p>
								<?php
								$snippet_value      = (string) $storage_recovery['config_alternatives']['define'];
								$snippet_label      = __( 'Reconnect wp-config.php line', 'ran-booster' );
								$snippet_copy_label = __( 'Copy reconnect wp-config.php line', 'ran-booster' );
								include __DIR__ . '/copy-setup-snippet.php';
								?>
								<?php if ( '' !== (string) ( $storage_recovery['config_alternatives']['wp_cli'] ?? '' ) ) { ?>
									<p><?php esc_html_e( 'Or run this WP-CLI command:', 'ran-booster' ); ?></p>
									<?php
									$snippet_value      = (string) $storage_recovery['config_alternatives']['wp_cli'];
									$snippet_label      = __( 'Reconnect WP-CLI command', 'ran-booster' );
									$snippet_copy_label = __( 'Copy reconnect WP-CLI command', 'ran-booster' );
									include __DIR__ . '/copy-setup-snippet.php';
									?>
								<?php } ?>
							<?php } ?>
						<?php } elseif ( $storage_can_reset || $storage_reset_unavailable ) { ?>
							<?php
							$storage_reset_button_label = $storage_is_key_reset
								? __( 'Reset database key', 'ran-booster' )
								: __( 'Reset credential storage', 'ran-booster' );
							?>
							<?php if ( $storage_is_key_reset ) { ?>
								<p>
									<strong><?php esc_html_e( 'Permanent reset:', 'ran-booster' ); ?></strong>
									<?php
									/* translators: %s: database encryption key option name. */
									$storage_echo_code( __( 'Removes only the %s database option on this site without touching files on disk. On a staging copy, the source site’s files stay untouched and this site can create fresh isolated storage. Any encrypted file relying on this key becomes unreadable here.', 'ran-booster' ), 'ran_booster_secrets_key_v1' );
									?>
								</p>
							<?php } else { ?>
								<?php
								\RAN\Admin\Component\AdminNotice::print(
									'warning',
									/* translators: 1: directory constant name, 2: wp-config.php filename, 3: encrypted secrets file name. */
									'<p>' . $storage_code_html( __( 'Verify that %1$s is not shared with another site on this server (such as a live site after copying %2$s to staging). Confirming reset can delete %3$s on disk and erase the other site’s credentials.', 'ran-booster' ), 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php', 'ran-booster-store.json' ) . '</p>',
									array(
										'id'         => 'ran-booster-storage-shared-path-warning',
										'title'      => __( 'Check for a shared staging or live storage path before resetting', 'ran-booster' ),
										'attributes' => array(
											'data-ran-booster-storage-shared-path-warning' => 'reset',
										),
									)
								);
								?>
								<p>
									<strong><?php esc_html_e( 'Permanent reset:', 'ran-booster' ); ?></strong>
									<?php
									/* translators: %s: encrypted secrets file name. */
									$storage_echo_code( __( 'Restore the matching %s and database key from the same backup first if available. Resetting abandons every repository credential and webhook secret that cannot be recovered from that pair.', 'ran-booster' ), 'ran-booster-store.json' );
									?>
								</p>
							<?php } ?>
							<div class="ran-booster-popover-anchor ran-booster-onboarding__storage-guidance">
								<p class="description"><?php esc_html_e( 'A Transporter Blueprint is not a complete credential backup and never contains webhook secrets.', 'ran-booster' ); ?></p>
								<?php \RAN\Admin\Component\Popover::print( __( 'What a Blueprint transfers', 'ran-booster' ), '<p>' . esc_html__( 'A Blueprint may transfer selected repository credentials for applicable package rows, including explicit credential-only recovery for an already-managed package, but it never contains webhook secrets.', 'ran-booster' ) . '</p>' ); ?>
							</div>
							<?php if ( $storage_can_reset ) { ?>
								<?php
								$storage_reset_action    = $storage_is_key_reset ? 'reset-database-key' : 'reset-empty-storage';
								$storage_reset_nonce     = $storage_is_key_reset ? 'ran-booster-reset-database-key' : 'ran-booster-reset-empty-storage';
								$storage_reset_phrase    = (string) $storage_recovery['reset_confirmation'];
								$storage_reset_has_error = 'storage_reset_request_invalid' === $storage_reason_code;
								if ( $storage_is_key_reset ) {
									/* translators: %s is the exact confirmation phrase the administrator must type. */
									$storage_reset_error_message = sprintf( __( 'Type %s exactly to confirm resetting the database key.', 'ran-booster' ), $storage_reset_phrase );
									$storage_reset_busy_message  = __( 'Resetting database encryption key. This can take a few seconds.', 'ran-booster' );
								} else {
									/* translators: %s is the exact confirmation phrase the administrator must type. */
									$storage_reset_error_message = sprintf( __( 'Type %s exactly to confirm resetting credential storage.', 'ran-booster' ), $storage_reset_phrase );
									$storage_reset_busy_message  = __( 'Resetting credential storage. This can take a few seconds.', 'ran-booster' );
								}
								$storage_reset_describedby = $storage_reset_has_error
									? 'ran-booster-reset-confirmation-error ran-booster-reset-confirmation-help'
									: 'ran-booster-reset-confirmation-help';
								?>
								<form class="ran-booster-onboarding__storage-actions ran-booster-settings-field" method="post" action="<?php echo esc_url( $secrets_storage['action_url'] ); ?>" novalidate data-ran-booster-storage-reset-form data-ran-booster-submit-busy>
									<?php \RAN\Admin\Component\NonceField::print( $storage_reset_nonce ); ?>
									<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $storage_reset_action ); ?>">
									<label for="ran-booster-reset-confirmation">
										<?php
										// translators: %s is the exact confirmation phrase the administrator must type.
										echo esc_html( sprintf( __( 'Type %s to confirm (required)', 'ran-booster' ), $storage_reset_phrase ) );
										?>
									</label>
									<input id="ran-booster-reset-confirmation" type="text" name="ran_booster[reset_confirmation]" required autocomplete="off" pattern="<?php echo esc_attr( $storage_reset_phrase ); ?>" data-ran-booster-reset-confirmation="<?php echo esc_attr( $storage_reset_phrase ); ?>" data-error-target="ran-booster-reset-confirmation-error" data-error-message="<?php echo esc_attr( $storage_reset_error_message ); ?>" aria-describedby="<?php echo esc_attr( $storage_reset_describedby ); ?>"<?php echo $storage_reset_has_error ? ' aria-invalid="true" autofocus' : ''; ?>>
									<p id="ran-booster-reset-confirmation-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="reset_confirmation"<?php echo $storage_reset_has_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $storage_reset_has_error ? $storage_reset_error_message : '' ); ?></span></p>
									<p id="ran-booster-reset-confirmation-help" class="description"><?php esc_html_e( 'Match uppercase letters and spaces exactly.', 'ran-booster' ); ?></p>
									<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"<?php echo ! $storage_is_key_reset ? ' aria-describedby="ran-booster-storage-shared-path-warning"' : ''; ?> data-ran-booster-busy-label="<?php esc_attr_e( 'Resetting…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( $storage_reset_busy_message ); ?>"><?php echo esc_html( $storage_reset_button_label ); ?></button>
									<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
								</form>
							<?php } else { ?>
								<p class="ran-booster-onboarding__storage-actions">
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="ran-booster-storage-file-mods-reason"><?php echo esc_html( $storage_reset_button_label ); ?></button>
								</p>
							<?php } ?>
						<?php } elseif ( ! $storage_custom_recovery_only ) { ?>
							<p class="description"><?php esc_html_e( 'Automatic reconnection remains disabled. Booster will not bypass private-path checks or rewrite an operator-managed storage definition.', 'ran-booster' ); ?></p>
						<?php } ?>
					</div>
				<?php } elseif ( $storage_moved_site_recovery ) { ?>
					<div class="ran-booster-onboarding__storage-recovery" data-ran-booster-storage-moved-site-guidance>
						<h4><?php esc_html_e( 'Moved or copied site recovery', 'ran-booster' ); ?></h4>
						<p><?php esc_html_e( 'If this site was moved or copied to a new server without its outside-webroot storage directory, Booster keeps automatic reset disabled to protect existing credentials. Choose one recovery path:', 'ran-booster' ); ?></p>
						<p>
							<strong><?php esc_html_e( 'Keep existing credentials:', 'ran-booster' ); ?></strong>
							<?php
							/* translators: 1: encrypted secrets file name, 2: lock file name, 3: wp-config.php filename. */
							$storage_echo_code( __( 'Restore the backed-up %1$s and %2$s files into a private 0700 directory owned by PHP on the new server (mode 0600 on both files), then update the constant in %3$s to match.', 'ran-booster' ), 'ran-booster-store.json', 'ran-booster-store.json.lock', 'wp-config.php' );
							?>
						</p>
						<p>
							<strong><?php esc_html_e( 'Start fresh on this server:', 'ran-booster' ); ?></strong>
							<?php
							echo wp_kses(
								sprintf(
									/* translators: 1: directory constant name, 2: wp-config.php filename, 3: Reset database key button label. */
									esc_html__( 'Remove any %1$s definition from %2$s and reload this screen so it can offer %3$s (when a database key is present) or fresh storage setup.', 'ran-booster' ),
									$storage_inline_code( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ),
									$storage_inline_code( 'wp-config.php' ),
									'<strong>' . esc_html__( 'Reset database key', 'ran-booster' ) . '</strong>'
								),
								array(
									'code'   => array( 'class' => true ),
									'strong' => array(),
								)
							);
							?>
						</p>
					</div>
				<?php } ?>

				<?php if ( $shows_storage_override ) { ?>
					<?php ob_start(); ?>
							<?php /* translators: %s: encrypted secrets file name. */ ?>
							<p><?php $storage_echo_code( __( 'Use a durable absolute path. Create a real directory owned by the PHP process user with mode 0700. Booster manages %s and its lock inside it; if the file already exists, it must be owned by PHP with mode 0600.', 'ran-booster' ), 'ran-booster-store.json' ); ?></p>
							<?php if ( '' !== $storage_env_context_html ) { ?>
								<?php echo $storage_env_context_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built above from privileged Settings context. ?>
							<?php } ?>
							<?php $storage_print_automatic_placement(); ?>
							<?php /* translators: %s: wp-config.php filename. */ ?>
							<p><?php $storage_echo_code( __( 'Define this directory constant in %s before WordPress loads plugins. Replace the example path with your verified private directory:', 'ran-booster' ), 'wp-config.php' ); ?></p>
							<?php
							$snippet_value      = 'define( \'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\', \'/absolute/private/path\' );';
							$snippet_label      = __( 'Example wp-config.php line', 'ran-booster' );
							$snippet_copy_label = __( 'Copy example wp-config.php line', 'ran-booster' );
							include __DIR__ . '/copy-setup-snippet.php';
							?>
							<p><?php esc_html_e( 'Or update the same constant with WP-CLI:', 'ran-booster' ); ?></p>
							<?php
							$snippet_value      = 'wp config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR \'/absolute/private/path\' --type=constant';
							$snippet_label      = __( 'Example WP-CLI command', 'ran-booster' );
							$snippet_copy_label = __( 'Copy example WP-CLI command', 'ran-booster' );
							include __DIR__ . '/copy-setup-snippet.php';
							?>
							<?php /* translators: %s: wp-config.php filename. */ ?>
							<p><?php $storage_echo_code( __( 'For environment-managed hosting, replace the existing definition with this %s bridge. An environment variable by itself is not read by Booster:', 'ran-booster' ), 'wp-config.php' ); ?></p>
							<?php
							$snippet_value      = '$ran_booster_secrets_dir = getenv( \'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\' );
if ( is_string( $ran_booster_secrets_dir ) && \'\' !== trim( $ran_booster_secrets_dir ) ) {
	define( \'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\', $ran_booster_secrets_dir );
}';
							$snippet_label      = __( 'Environment-managed wp-config.php bridge', 'ran-booster' );
							$snippet_copy_label = __( 'Copy environment-managed wp-config.php bridge', 'ran-booster' );
							include __DIR__ . '/copy-setup-snippet.php';
							?>
							<div class="ran-booster-popover-anchor ran-booster-onboarding__storage-guidance">
								<?php /* translators: 1: wp-cron.php filename, 2: wp-config.php filename. */ ?>
								<p class="description"><?php $storage_echo_code( __( 'If you run %1$s from server cron, define a literal path near the top of %2$s.', 'ran-booster' ), 'wp-cron.php', 'wp-config.php' ); ?></p>
								<?php
								/* translators: 1: wp-cron.php filename, 2: getenv() call, 3: require keyword. */
								\RAN\Admin\Component\Popover::print( __( 'Why wp-config.php placement matters', 'ran-booster' ), '<p>' . $storage_code_html( __( 'When server mapping is unavailable — such as a server cron job running %1$s directly with PHP without a document root — Booster refuses a %2$s path, imported setting, or computed definition. Write a literal path near the top of the loaded configuration, before any %3$s, computed definition, or custom PHP.', 'ran-booster' ), 'wp-cron.php', 'getenv()', 'require' ) . '</p>' );
								?>
							</div>
							<p><?php esc_html_e( 'If you are replacing a Booster-written setting, remove the existing definition and its “RAN Booster encrypted secrets storage.” comment before adding your own verified path.', 'ran-booster' ); ?></p>
							<?php if ( $storage_is_key_reset ) { ?>
								<?php /* translators: %s: encrypted secrets file name. */ ?>
								<p><?php $storage_echo_code( __( 'If you want to keep existing credentials from a full backup, point this constant at this site’s own copy of the matching %s and lock file; otherwise use Reset database key above to start fresh with isolated storage.', 'ran-booster' ), 'ran-booster-store.json' ); ?></p>
							<?php } else { ?>
								<p><?php esc_html_e( 'If credentials already exist, move the secrets file together with its matching database key; do not copy or reset only one half.', 'ran-booster' ); ?></p>
							<?php } ?>
					<?php
					\RAN\Admin\Component\AdminDisclosure::print(
						'settings-storage',
						'storage_needs_attention' === $storage_status ? __( 'Use a different storage location', 'ran-booster' ) : __( 'Set a storage location manually', 'ran-booster' ),
						(string) ob_get_clean(),
						array(
							'open'    => true,
							'classes' => array( 'ran-booster-onboarding__storage-manual' ),
						)
					);
					?>
			<?php } ?>

			<?php if ( null !== $secrets_storage['config_alternatives'] ) { ?>
				<?php ob_start(); ?>
						<?php if ( 'setup_available' === $storage_status ) { ?>
							<p class="description"><?php echo esc_html( $storage_self_config_warning ); ?></p>
						<?php } ?>
						<p><?php echo esc_html( $secrets_storage['manual_preflight'] ); ?></p>
						<?php /* translators: %s: encrypted secrets file name. */ ?>
						<p><?php $storage_echo_code( __( 'Use an absolute private directory on durable local storage. It must be owned by PHP, readable and writable by PHP, and mode 0700; Booster manages %s within it.', 'ran-booster' ), 'ran-booster-store.json' ); ?></p>
						<?php if ( '' !== $storage_env_context_html ) { ?>
							<?php echo $storage_env_context_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built above from privileged Settings context. ?>
						<?php } ?>
						<?php if ( ! $secrets_storage['can_provision'] ) { ?>
							<?php $storage_print_automatic_placement(); ?>
						<?php } ?>
						<ol>
							<li>
								<p><?php esc_html_e( 'Create the owner-only private directories:', 'ran-booster' ); ?></p>
								<?php foreach ( $secrets_storage['directory_commands'] as $command_index => $command ) { ?>
									<?php
										$snippet_value = $command;
										/* translators: %d: directory command number. */
										$snippet_label = sprintf( __( 'Directory command %d', 'ran-booster' ), $command_index + 1 );
										/* translators: %d: directory command number. */
										$snippet_copy_label = sprintf( __( 'Copy directory command %d', 'ran-booster' ), $command_index + 1 );
										include __DIR__ . '/copy-setup-snippet.php';
									?>
								<?php } ?>
							</li>
							<li>
								<p><?php esc_html_e( 'Then choose one configuration method, not both:', 'ran-booster' ); ?></p>
								<ul>
									<li>
										<?php /* translators: %s: wp-config.php filename. */ ?>
										<?php $storage_echo_code( __( 'Add this line to %s:', 'ran-booster' ), 'wp-config.php' ); ?>
										<?php
											$snippet_value      = $secrets_storage['config_alternatives']['define'];
											$snippet_label      = __( 'wp-config.php line', 'ran-booster' );
											$snippet_copy_label = __( 'Copy wp-config.php line', 'ran-booster' );
											include __DIR__ . '/copy-setup-snippet.php';
										?>
									</li>
									<?php if ( '' !== $secrets_storage['config_alternatives']['wp_cli'] ) { ?>
										<li>
											<?php esc_html_e( 'Or run this WP-CLI command:', 'ran-booster' ); ?>
											<?php
													$snippet_value      = $secrets_storage['config_alternatives']['wp_cli'];
													$snippet_label      = __( 'WP-CLI command', 'ran-booster' );
													$snippet_copy_label = __( 'Copy WP-CLI command', 'ran-booster' );
													include __DIR__ . '/copy-setup-snippet.php';
											?>
										</li>
									<?php } ?>
								</ul>
							</li>
						</ol>
				<?php
				\RAN\Admin\Component\AdminDisclosure::print(
					'settings-storage',
					$secrets_storage['can_provision'] ? __( 'Custom setup instructions', 'ran-booster' ) : __( 'Manual setup instructions', 'ran-booster' ),
					(string) ob_get_clean(),
					array(
						'open'    => 'manual_required' === $storage_status,
						'classes' => array( 'ran-booster-onboarding__storage-manual' ),
					)
				);
				?>
			<?php } ?>

			<?php if ( array() !== $storage_discarded_candidates ) { ?>
				<?php ob_start(); ?>
					<h4><?php esc_html_e( 'Automatic locations considered and discarded', 'ran-booster' ); ?></h4>
					<p class="description"><?php esc_html_e( 'This check is read-only; Booster did not create files in these locations.', 'ran-booster' ); ?></p>
					<?php if ( '' !== $storage_env_context_html ) { ?>
						<?php echo $storage_env_context_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built above from privileged Settings context. ?>
					<?php } ?>
					<ul>
						<?php foreach ( $storage_discarded_candidates as $discarded_candidate ) { ?>
							<?php if ( is_array( $discarded_candidate ) && is_string( $discarded_candidate['directory'] ?? null ) && is_string( $discarded_candidate['code'] ?? null ) && is_string( $discarded_candidate['reason'] ?? null ) ) { ?>
								<li>
									<code><?php echo esc_html( $discarded_candidate['directory'] ); ?></code>
									<p class="description"><strong><?php esc_html_e( 'Reason:', 'ran-booster' ); ?></strong> <?php echo esc_html( $discarded_candidate['reason'] ); ?> <code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $discarded_candidate['code'] ); ?></code></p>
									<?php if ( is_string( $discarded_candidate['component'] ?? null ) ) { ?>
										<p class="description"><strong><?php esc_html_e( 'Blocking component:', 'ran-booster' ); ?></strong> <code><?php echo esc_html( $discarded_candidate['component'] ); ?></code></p>
									<?php } ?>
								</li>
							<?php } ?>
						<?php } ?>
					</ul>
				<?php
				\RAN\Admin\Component\AdminDisclosure::print(
					'settings-storage',
					__( 'Why automatic setup is unavailable', 'ran-booster' ),
					(string) ob_get_clean(),
					array( 'classes' => array( 'ran-booster-onboarding__storage-discarded' ) )
				);
				?>
			<?php } ?>

			<?php if ( $storage_site_origin_mismatch ) { ?>
				<?php
				$storage_origin_copy = \RAN\Admin\SecretsStorageSetupPresenter::site_origin_warning_copy();
				\RAN\Admin\Component\AdminNotice::print(
					'warning',
					'<p>' . esc_html( $storage_origin_copy['body'] ) . '</p>',
					array(
						'id'         => 'ran-booster-storage-site-origin-warning',
						'title'      => $storage_origin_copy['title'],
						'actions'    => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $storage_manual_override_docs_url ) . '">' . esc_html__( 'How to use a separate storage folder', 'ran-booster' ) . '</a>',
						'attributes' => array( 'data-ran-booster-storage-site-origin-warning' => 'settings' ),
					)
				);
				?>
				<?php if ( $storage_can_confirm_origin ) { ?>
					<form class="ran-booster-onboarding__storage-actions" method="post" action="<?php echo esc_url( $secrets_storage['action_url'] ); ?>" data-ran-booster-submit-busy>
						<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-confirm-storage-site-origin' ); ?>
						<input type="hidden" name="ran_booster[action]" value="confirm-storage-site-origin">
						<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" aria-describedby="ran-booster-storage-site-origin-warning" data-ran-booster-busy-label="<?php esc_attr_e( 'Confirming…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Confirming this site address for credential storage.', 'ran-booster' ); ?>"><?php esc_html_e( 'This storage belongs to this site', 'ran-booster' ); ?></button>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
					</form>
				<?php } elseif ( $storage_confirm_unavailable ) { ?>
					<p class="ran-booster-onboarding__storage-actions"><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="ran-booster-storage-file-mods-reason"><?php esc_html_e( 'This storage belongs to this site', 'ran-booster' ); ?></button></p>
				<?php } ?>
			<?php } ?>

			<?php if ( $has_storage_details ) { ?>
				<?php if ( $storage_cli_cron_risk ) { ?>
					<?php
					\RAN\Admin\Component\AdminNotice::print(
						'warning',
						/* translators: 1: directory constant name, 2: wp-config.php filename, 3: getenv() call, 4: require keyword, 5: wp-cron.php filename. */
						'<p>' . $storage_code_html( __( 'Booster can’t confirm how %1$s is set in %2$s (for example, via %3$s or after a %4$s, computed definition, or custom PHP). Web requests still work, but server cron running %5$s directly with PHP will refuse this path and skip private package updates. Define a literal path near the top of %2$s before any %4$s or custom PHP.', 'ran-booster' ), 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php', 'getenv()', 'require', 'wp-cron.php' ) . '</p>',
						array(
							'id'         => 'ran-booster-storage-cli-cron-warning',
							'title'      => __( 'Some server cron jobs will refuse this storage path', 'ran-booster' ),
							'attributes' => array(
								'data-ran-booster-storage-cli-cron-warning' => true,
							),
						)
					);
					?>
				<?php } ?>
				<dl class="ran-booster-onboarding__storage-facts">
					<div class="ran-booster-onboarding__storage-fact--inline"><dt><?php esc_html_e( 'Configuration constant', 'ran-booster' ); ?></dt><dd>
					<?php
					if ( null !== $storage_constant ) {
						?>
						<code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_constant ); ?></code>
						<?php
					} else {
						?>
						<code class="ran-booster-onboarding__storage-inline"><?php esc_html_e( 'Not configured', 'ran-booster' ); ?></code>
						<?php
					}
					?>
					</dd></div>
					<?php if ( null !== $secrets_storage['candidate_path'] ) { ?>
						<?php if ( is_string( $storage_path_source ) && isset( $storage_path_source_labels[ $storage_path_source ] ) ) { ?>
							<div class="ran-booster-onboarding__storage-fact--inline">
								<dt><?php esc_html_e( 'Path selection', 'ran-booster' ); ?></dt>
								<dd><code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_path_source_labels[ $storage_path_source ] ); ?></code></dd>
							</div>
						<?php } ?>
						<?php if ( null !== $storage_directory ) { ?>
							<div>
								<dt><?php esc_html_e( 'Storage directory', 'ran-booster' ); ?></dt>
								<dd>
								<?php
								$copy_value = $storage_directory;
								$copy_label = __( 'Copy storage directory', 'ran-booster' );
								include __DIR__ . '/copy-displayed-value.php';
								?>
								</dd>
							</div>
						<?php } ?>
						<div>
							<dt><?php esc_html_e( 'Storage file', 'ran-booster' ); ?></dt>
							<dd>
							<?php
							$copy_value = $secrets_storage['candidate_path'];
							$copy_label = __( 'Copy storage file', 'ran-booster' );
							include __DIR__ . '/copy-displayed-value.php';
							if ( 'path_configured' === $storage_status ) {
								?>
								<p class="description ran-booster-onboarding__storage-facts-note"><?php esc_html_e( 'The encrypted file and its separate database key are created when you save the first credential.', 'ran-booster' ); ?></p>
								<?php
							} elseif ( 'storage_healthy' === $storage_status ) {
								?>
								<p class="description ran-booster-onboarding__storage-facts-note"><?php esc_html_e( 'Credentials are encrypted in this file; the key is stored separately.', 'ran-booster' ); ?></p>
								<?php
							}
							?>
							</dd>
						</div>

					<?php } ?>
				</dl>
				<?php if ( ! $shows_storage_override && 'automatic' === $storage_path_source ) { ?>
					<?php $storage_print_automatic_placement(); ?>
				<?php } ?>
				<?php if ( null === $storage_recovery && ! $storage_site_origin_mismatch ) { ?>
					<?php if ( 'storage_directory_unusable' === $storage_reason_code ) { ?>
						<?php
						\RAN\Admin\Component\AdminNotice::print(
							'warning',
							/* translators: 1: wp-config.php filename, 2: encrypted secrets file name. */
							'<p>' . $storage_code_html( __( 'Before deleting Booster, verify that no other site on this server (such as a cloned staging or live copy) shares this folder in %1$s. Deleting Booster also deletes %2$s, so give a shared site its own folder first.', 'ran-booster' ), 'wp-config.php', 'ran-booster-store.json' ) . '</p>',
							array(
								'id'         => 'ran-booster-storage-shared-path-warning',
								'title'      => __( 'Check for a shared staging or live storage path before deleting Booster', 'ran-booster' ),
								'attributes' => array(
									'data-ran-booster-storage-shared-path-warning' => 'delete',
								),
							)
						);
						?>
					<?php } elseif ( 'storage_healthy' === $storage_status ) { ?>
						<p id="ran-booster-storage-shared-path-warning" class="description ran-booster-onboarding__storage-delete-note" data-ran-booster-storage-shared-path-warning="delete">
							<strong><?php esc_html_e( 'Before deleting Booster:', 'ran-booster' ); ?></strong>
							<?php
							/* translators: 1: wp-config.php filename, 2: encrypted secrets file name. */
							$storage_echo_code( __( 'check that no other site on this server (such as a cloned staging or live copy) shares this folder in %1$s. Deleting Booster also deletes %2$s, so give a shared site its own folder first.', 'ran-booster' ), 'wp-config.php', 'ran-booster-store.json' );
							?>
						</p>
					<?php } ?>
				<?php } ?>
			<?php } ?>
			<p class="ran-booster-onboarding__storage-documentation">
				<a href="<?php echo esc_url( $credential_storage_documentation_url ); ?>"><?php esc_html_e( 'Learn how Booster manages credentials and keys', 'ran-booster' ); ?></a>
				<?php if ( 'setup_available' !== $storage_status ) { ?>
					<span aria-hidden="true"> · </span><a href="<?php echo esc_url( $storage_manual_override_docs_url ); ?>"><?php esc_html_e( 'Manual storage override', 'ran-booster' ); ?></a>
				<?php } ?>
			</p>
		<?php
		\RAN\Admin\Component\AdminDisclosure::print_card(
			'settings-card',
			'<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'lock', 'ran-booster-icon--muted', 16 ) . '<span>' . esc_html__( 'Secure credential storage', 'ran-booster' ) . '</span></span>',
			(string) ob_get_clean(),
			array(
				'description_html' => $has_storage_action_error
					? esc_html__( 'Review the message below to finish setting up secure credential storage.', 'ran-booster' )
					: esc_html( $secrets_storage['message'] ),
				'meta_html'        => \RAN\Admin\Component\StatusBadge::for_intent( (string) $storage_status_label, (string) ( $storage_status_intents[ $storage_status ] ?? 'none' ), array( 'data-ran-booster-storage-status' => (string) $storage_status ) ),
				'id'               => 'ran-booster-storage',
				'classes'          => array( 'ran-booster-settings__card', 'ran-booster-settings__card--storage' ),
				'attributes'       => array( 'data-ran-booster-storage-reason' => $storage_reason_code ),
				'open'             => $storage_card_open,
				'body_classes'     => array( 'ran-booster-settings__card-body' ),
			)
		);
	}
	?>
