<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.

/**
 * General Settings form and scoped HTMX fragment view.
 *
 * @var array<string,array{value:bool|int,source:string,locked:bool,error:?string}> $general_settings
 * @var string $general_token
 * @var bool $general_saved Optional native save redirect flag.
 * @var ?string $general_feedback
 * @var array<string,string> $general_errors
 * @var array<string,string> $general_attempted
 * @var array{hidden:bool,eligible:bool,reason:string} $github_visibility
 * @var array<string,mixed> $core_update_status
 * @var ?string $core_update_check_error Optional Core update check failure message.
 * @var bool $check_available
 * @var ?string $native_update_url
 * @var bool $general_save_succeeded Optional enhanced-save result.
 * @var string $general_scope Optional fixed response scope.
 * @var array<string,string> $general_tokens Scoped persistence fences.
 * @var ?string $general_failed_scope Optional native failed operation scope.
 * @var bool $general_save_level_error Optional explicit save-level failure flag.
 * @var list<array{key:string,label:string,url:string,active:bool,provider:bool}> $general_navigation Optional confirmed navigation.
 * @var bool $development_site Whether the branch sources override is always on here.
 * @var string $site_address The address a saved source override is bound to.
 * @var array<string,array{plugin:int,theme:int}> $paused_counts Optional managed packages each source setting pauses.
 * @var bool $branch_sources_editable Optional whether the current account and site may change branch sources.
 * @var string $branch_sources_lock_reason Optional reason branch sources cannot be changed ('capabilities'|'file_mods_disabled'|'').
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

$field                    = static function ( string $key ) use ( $general_settings ): array {
	return $general_settings[ $key ] ?? array(
		'value'  => 0,
		'source' => 'default',
		'locked' => true,
		'error'  => 'unavailable',
	);
};
$numeric_error_messages   = array(
	'history_rows'       => __( 'Enter a whole number from 200 to 100,000.', 'ran-booster' ),
	'history_days'       => __( 'Enter a whole number from 1 to 365.', 'ran-booster' ),
	'max_download_bytes' => __( 'Enter a number from 1 to under 512 MiB.', 'ran-booster' ),
);
$numeric_fields           = array(
	'history_rows'       => array( 'ran-booster-history-rows', 'ran-booster-history-rows-error', 'ran-booster-history-help', __( 'Maximum records', 'ran-booster' ) ),
	'history_days'       => array( 'ran-booster-history-days', 'ran-booster-history-days-error', 'ran-booster-history-help', __( 'Retention days', 'ran-booster' ) ),
	'max_download_bytes' => array( 'ran-booster-max-download-mib', 'ran-booster-max-download-mib-error', 'ran-booster-max-download-mib-help', __( 'Maximum repository ZIP download (MiB)', 'ran-booster' ) ),
);
$field_error              = static function ( string $key ) use ( $general_errors, $field, $numeric_error_messages ): ?string {
	$value = $general_errors[ $key ] ?? $field( $key )['error'];
	if ( isset( $numeric_error_messages[ $key ] ) && __( 'Enter a valid value within the displayed limits.', 'ran-booster' ) === $value ) {
		return $numeric_error_messages[ $key ];
	}
	return match ( $value ) {
		'invalid_code' => __( 'The configured value is invalid. Correct the named constant; runtime safety restrictions still apply.', 'ran-booster' ),
		'invalid_saved' => __( 'The saved preference is invalid. Booster is using its safe fallback.', 'ran-booster' ),
		'unavailable' => __( 'This preference is currently unavailable.', 'ran-booster' ),
		'address_changed' => null,
		default => is_string( $value ) && '' !== $value ? $value : null,
	};
};
$render_numeric_indicator = static function ( string $key ) use ( $field_error, $numeric_fields ): void {
	$error = $field_error( $key );
	?>
	<p id="<?php echo esc_attr( $numeric_fields[ $key ][1] ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="<?php echo esc_attr( $key ); ?>"<?php echo null === $error ? ' hidden' : ''; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $error ?? '' ); ?></span></p>
	<?php
};
$render_reason       = static function ( string $id, string $intent, string $message ): void {
	\RAN\Admin\Component\AdminNotice::print_text(
		$intent,
		$message,
		array(
			'id'      => $id,
			'classes' => array( 'ran-booster-settings__reason' ),
		)
	);
};
$value               = static function ( string $key ) use ( $general_attempted, $field ): string {
	$attempted = $general_attempted[ $key ] ?? null;
	return is_string( $attempted ) ? $attempted : (string) $field( $key )['value'];
};
$group_icons         = array(
	'hide_github'                  => 'sliders',
	'self_update_discovery'        => 'sync',
	'security_advisories'          => 'checklist',
	'branch_sources'               => 'git-branch',
	'mutable_release_auto_updates' => 'tag',
	'deployment_failure_emails'    => 'broadcast',
	'history'                      => 'history',
	'download'                     => 'download',
);
$group_titles        = array(
	'hide_github'                  => __( 'Appearance', 'ran-booster' ),
	'self_update_discovery'        => __( 'Core updates', 'ran-booster' ),
	'security_advisories'          => __( 'Security advisories', 'ran-booster' ),
	'branch_sources'               => __( 'Branch sources', 'ran-booster' ),
	'mutable_release_auto_updates' => __( 'Mutable release auto-updates', 'ran-booster' ),
	'deployment_failure_emails'    => __( 'Notifications', 'ran-booster' ),
	'history'                      => __( 'History', 'ran-booster' ),
	'download'                     => __( 'Download limits', 'ran-booster' ),
);
$source_labels       = array(
	'default' => __( 'Booster default', 'ran-booster' ),
	'saved'   => __( 'Saved for this site', 'ran-booster' ),
	'code'    => __( 'Set in configuration', 'ran-booster' ),
);
$configuration_value = static function ( bool|int $value ): string {
	return is_bool( $value ) ? ( $value ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ) ) : (string) $value;
};
/** @param array<string,string> $constants */
$render_configuration = static function ( array $constants ) use ( $field, $source_labels, $configuration_value ): void {
	$configuration_id = 'ran-booster-configuration-' . str_replace( '_', '-', (string) array_key_first( $constants ) );
	?>
	<div class="ran-booster-settings__configuration" data-ran-booster-ui-disclosure="settings-configuration" data-ran-booster-ui-disclosure-density="compact" data-ran-booster-configuration-id="<?php echo esc_attr( $configuration_id ); ?>">
	<details id="<?php echo esc_attr( $configuration_id ); ?>" class="ran-booster-disclosure ran-booster-settings__configuration" data-ran-booster-ui-disclosure-fallback>
		<summary id="<?php echo esc_attr( $configuration_id . '-summary' ); ?>"><?php esc_html_e( 'Configuration constants', 'ran-booster' ); ?></summary>
		<div class="ran-booster-disclosure__body" data-ran-booster-ui-disclosure-content>
			<?php foreach ( $constants as $setting_key => $configuration_constant ) { ?>
				<?php $setting_field = $field( $setting_key ); ?>
				<?php if ( 'max_download_bytes' === $setting_key && 'invalid_code' === ( $setting_field['error'] ?? null ) ) { ?>
					<p><code><?php echo esc_html( $configuration_constant ); ?></code>: <?php echo esc_html( $source_labels[ $setting_field['source'] ] ?? __( 'Unknown source', 'ran-booster' ) ); ?> — <?php esc_html_e( 'Invalid; archive downloads blocked', 'ran-booster' ); ?></p>
				<?php } else { ?>
					<p><code><?php echo esc_html( $configuration_constant ); ?></code>: <?php echo esc_html( $source_labels[ $setting_field['source'] ] ?? __( 'Unknown source', 'ran-booster' ) ); ?> — <code><?php echo esc_html( $configuration_value( $setting_field['value'] ) ); ?></code></p>
				<?php } ?>
			<?php } ?>
		</div>
	</details>
	</div>
	<?php
};
$visibility_reasons     = array(
	'no_other_provider'         => __( 'Another active non-GitHub provider is required before this can be hidden.', 'ran-booster' ),
	'active_github_replacement' => __( 'GitHub remains visible while a plugin other than Booster provides it.', 'ran-booster' ),
	'github_management_present' => __( 'GitHub remains visible while this site manages GitHub packages.', 'ran-booster' ),
	'provider_registry_unknown' => __( 'GitHub remains visible until provider availability is known.', 'ran-booster' ),
);
$hide                   = $field( 'hide_github' );
$discovery              = $field( 'self_update_discovery' );
$hide_locked            = true === $hide['locked'] || ! $github_visibility['eligible'];
$hide_confirmed         = $github_visibility['eligible'] && (bool) $hide['value'];
$hide_display_value     = $github_visibility['eligible'] && '1' === ( $general_attempted['hide_github'] ?? ( $hide['value'] ? '1' : '0' ) );
$download_field         = $field( 'max_download_bytes' );
$download_code_invalid  = 'invalid_code' === ( $download_field['error'] ?? null );
$download_bytes         = (int) $download_field['value'];
$mib_value              = static function ( int $bytes ): string {
	$whole     = intdiv( $bytes, 1048576 );
	$remainder = $bytes % 1048576;
	if ( 0 === $remainder ) {
		return (string) $whole;
	}
	$fraction = '';
	for ( $index = 0; $index < 20 && 0 !== $remainder; ++$index ) {
		$remainder *= 10;
		$fraction  .= (string) intdiv( $remainder, 1048576 );
		$remainder %= 1048576;
	}
	return $whole . '.' . $fraction;
};
$download_mib_value     = $download_code_invalid
	? ''
	: ( is_string( $general_attempted['max_download_bytes'] ?? null )
		? $general_attempted['max_download_bytes']
		: $mib_value( $download_bytes ) );
$branch_ceiling         = $download_code_invalid
	? null
	: ( $download_bytes <= intdiv( PHP_INT_MAX, 4 ) ? $download_bytes * 4 : null );
$branch_ceiling_mib     = null === $branch_ceiling ? null : $mib_value( $branch_ceiling );
$status_mode            = is_string( $core_update_status['effective_mode'] ?? null ) ? $core_update_status['effective_mode'] : 'disabled';
$status_reason          = is_string( $core_update_status['reason'] ?? null ) ? $core_update_status['reason'] : '';
$status_intent          = 'enabled' !== $status_mode && ! in_array( $status_reason, array( 'source_checkout', 'configuration_disabled', 'preference_disabled' ), true ) ? 'warning' : 'info';
$update_reasons         = array(
	'source_checkout'                   => __( 'This development copy cannot receive Core updates.', 'ran-booster' ),
	'release_marker_missing_or_invalid' => __( 'This installation cannot verify its release information.', 'ran-booster' ),
	'configuration_disabled'            => __( 'Your site configuration has turned Core updates off. This setting cannot be changed here.', 'ran-booster' ),
	'configuration_invalid'             => __( 'Your site’s Core updates configuration is invalid. Correct it before checking.', 'ran-booster' ),
	'preference_disabled'               => __( 'Core updates are turned off. Enable the switch to turn them on.', 'ran-booster' ),
);
$installed_version      = is_string( $core_update_status['installed_version'] ?? null ) ? $core_update_status['installed_version'] : null;
$offered_version        = is_string( $core_update_status['offered_version'] ?? null ) ? $core_update_status['offered_version'] : null;
$success_at             = $core_update_status['last_successful_check'] ?? null;
$success_html           = is_int( $success_at ) ? \RAN\Admin\PackageStatusProjection::site_time_html( $success_at ) : '';
$success_html           = '' !== $success_html ? $success_html : esc_html__( 'Unknown', 'ran-booster' );
$general_save_succeeded = $general_save_succeeded ?? null;
$general_failed_scope   = $general_failed_scope ?? null;
$general_scope          = $general_scope ?? 'all';
$general_tokens         = $general_tokens ?? array();
$general_error_notice   = false === $general_save_succeeded || 'all' === $general_failed_scope;
$global_failure         = 'all' === $general_scope && null !== $general_feedback && in_array( $general_failed_scope, array( null, 'all' ), true ) && ( false === $general_save_succeeded || 'all' === $general_failed_scope );
$is_htmx_fragment       = \RAN\Admin\Interaction\AdminHttpTransport::is_htmx_request() || null !== $general_save_succeeded || 'all' !== $general_scope;
$first_invalid_numeric  = null;
if ( ! $is_htmx_fragment ) {
	foreach ( array_keys( $numeric_fields ) as $numeric_key ) {
		if ( ! $field( $numeric_key )['locked'] && array_key_exists( $numeric_key, $general_errors ) && null !== $field_error( $numeric_key ) ) {
			$first_invalid_numeric = $numeric_key;
			break;
		}
	}
}
$general_save_level_error = true === ( $general_save_level_error ?? false );
$general_feedback_warning = true === ( $general_feedback_warning ?? false );
$numeric_baseline         = array();
foreach ( array( 'history_rows', 'history_days', 'max_download_bytes' ) as $numeric_key ) {
	if ( ! $field( $numeric_key )['locked'] ) {
		$numeric_baseline[] = array( 'ran_booster[preferences][' . ( 'max_download_bytes' === $numeric_key ? 'max_download_mib' : $numeric_key ) . ']', 'max_download_bytes' === $numeric_key ? $mib_value( $download_bytes ) : (string) $field( $numeric_key )['value'] );
	}
}
$general_admin_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
/** @param string $scope Fixed Core-owned preference group. */
$open_scope = static function ( string $scope ) use ( $general_admin_url, $general_tokens, $general_feedback, $general_feedback_warning, $general_save_succeeded, $general_failed_scope, $general_save_level_error, $general_scope, $github_visibility, $field, $field_error, $general_errors, $global_failure, $mib_value, $download_bytes, $download_code_invalid, $numeric_baseline, $numeric_fields ): void {
	$failed     = ( $general_scope === $scope && false === $general_save_succeeded ) || $general_failed_scope === $scope;
	$is_numeric = 'numeric' === $scope;
	$fields     = match ( $scope ) {
		'hide_github' => array( 'hide_github' => array( 'ran-booster-hide-github-error', __( 'Hide GitHub UI', 'ran-booster' ) ) ),
		'self_update_discovery' => array( 'self_update_discovery' => array( 'ran-booster-self-update-discovery-error', __( 'Check for Core updates', 'ran-booster' ) ) ),
		'security_advisories' => array( 'security_advisories' => array( 'ran-booster-security-advisories-error', __( 'Check for RAN Booster security advisories', 'ran-booster' ) ) ),
		'branch_sources' => array( 'branch_sources' => array( 'ran-booster-branch-sources-error', __( 'Allow branch sources', 'ran-booster' ) ) ),
		'mutable_release_auto_updates' => array( 'mutable_release_auto_updates' => array( 'ran-booster-mutable-release-auto-updates-error', __( 'Allow automatic updates from mutable releases', 'ran-booster' ) ) ),
		'deployment_failure_emails' => array( 'deployment_failure_emails' => array( 'ran-booster-deployment-failure-emails-error', __( 'Deployment failure email notifications', 'ran-booster' ) ) ),
		default => array(),
	};
	$numeric_error_items       = array();
	$numeric_has_request_error = false;
	$has_save_level_error      = false;
	$field_summary_only        = false;
	if ( $is_numeric ) {
		foreach ( $numeric_fields as $field_key => $presentation ) {
			$message = $field_error( $field_key );
			if ( null !== $message ) {
				$numeric_error_items[]     = array(
					'input_id' => $presentation[0],
					'label'    => $presentation[3],
					'message'  => $message,
				);
				$numeric_has_request_error = $numeric_has_request_error || array_key_exists( $field_key, $general_errors );
			}
		}
		$numeric_summary      = count( $numeric_error_items ) > 1;
		$generic_field_notice = __( 'Settings were not saved. Check the fields or reload the page and try again.', 'ran-booster' );
		$has_save_level_error = $failed && ( $general_save_level_error || ! $numeric_has_request_error || ! in_array( $general_feedback, array( null, '', $generic_field_notice ), true ) );
		$field_summary_only   = $numeric_summary && ! $has_save_level_error;
		$has_error            = $numeric_summary || $has_save_level_error;
		$notice_primary       = $failed && '' !== (string) ( $general_feedback ?? '' )
			? (string) $general_feedback
			: ( $numeric_summary ? __( 'Review the highlighted fields before saving.', 'ran-booster' ) : '' );
	} else {
		$numeric_summary = false;
		$has_error       = $failed;
		foreach ( $fields as $field_key => $_presentation ) {
			$has_error = $has_error || null !== $field_error( $field_key );
		}
		$notice_primary = $failed ? ( $general_feedback ?? '' ) : '';
	}
	$settings_url = $general_admin_url . '?page=ran-booster-settings';
	$form_action  = $is_numeric
		? $settings_url
		: $settings_url . '#ran-booster-general-' . $scope;
	?>
	<div id="ran-booster-general-<?php echo esc_attr( $scope ); ?>" data-ran-booster-general-scope="<?php echo esc_attr( $scope ); ?>"<?php echo ! empty( $general_save_succeeded ) ? ' data-ran-booster-general-saved' : ''; ?>>
	<?php
	if ( 'self_update_discovery' === $scope ) {
		?>
		<form id="ran-booster-check-core-updates" method="post" action="<?php echo esc_url( $settings_url ); ?>" data-ran-booster-submit-busy><?php \RAN\Admin\Component\NonceField::print( 'ran-booster-check-core-updates' ); ?><input type="hidden" name="ran_booster[action]" value="check-core-updates"><span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span></form><?php } ?>
	<form method="post" action="<?php echo esc_url( $form_action ); ?>" class="ran-booster-settings__general-form"<?php echo $is_numeric ? ' novalidate' : ''; ?> data-ran-booster-general-form data-ran-booster-settings-scope="<?php echo esc_attr( $scope ); ?>" data-ran-booster-confirmed="<?php echo esc_attr( $is_numeric ? '' : ( $field( $scope )['value'] && ( 'hide_github' !== $scope || $github_visibility['eligible'] ) ? '1' : '0' ) ); ?>" data-ran-booster-baseline="<?php echo esc_attr( (string) wp_json_encode( $numeric_baseline ) ); ?>" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-general-<?php echo esc_attr( $scope ); ?>-error" hx-post="<?php echo esc_url( $settings_url ); ?>" hx-target="#ran-booster-general-<?php echo esc_attr( $scope ); ?>" hx-swap="outerHTML show:none" hx-sync="this:drop" hx-request='{"timeout":30000}'>
		<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-general-settings' ); ?>
		<input type="hidden" name="ran_booster[action]" value="save-general-settings">
		<input type="hidden" name="ran_booster[scope]" value="<?php echo esc_attr( $scope ); ?>">
		<input type="hidden" name="ran_booster[token]" value="<?php echo esc_attr( $general_tokens[ $scope ] ?? '' ); ?>">
		<?php
		$scope_error_detail = '';
		if ( $failed ) {
			$current_detail = $field( $scope )['value'] ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' );
			if ( $is_numeric ) {
				$current_detail = $download_code_invalid
					? sprintf(
						/* translators: 1: saved maximum records, 2: saved retention days. */
						__( 'Maximum records: %1$s; Retention days: %2$s; Download limit: unavailable (invalid constant).', 'ran-booster' ),
						(string) $field( 'history_rows' )['value'],
						(string) $field( 'history_days' )['value']
					)
					: sprintf(
						/* translators: 1: saved maximum records, 2: saved retention days, 3: saved download limit in MiB. */
						__( 'Maximum records: %1$s; Retention days: %2$s; Download limit: %3$s MiB.', 'ran-booster' ),
						(string) $field( 'history_rows' )['value'],
						(string) $field( 'history_days' )['value'],
						$mib_value( $download_bytes )
					);
			}
			$scope_error_detail = esc_html__( 'Current saved value:', 'ran-booster' ) . ' ' . esc_html( $current_detail );
		}
		$scope_error_body = '<p data-ran-booster-ui-notice-primary>' . esc_html( $notice_primary ) . '</p>'
			. '<p data-ran-booster-ui-notice-detail' . ( $failed ? '' : ' hidden' ) . '>'
			. $scope_error_detail
			. '</p>';
		if ( $numeric_summary ) {
			$scope_error_body .= '<ul data-ran-booster-field-error-summary' . ( $numeric_has_request_error ? ' data-ran-booster-ui-notice-request-field' : '' ) . '>';
			foreach ( $numeric_error_items as $error_item ) {
				$scope_error_body .= '<li data-field-id="' . esc_attr( $error_item['input_id'] ) . '"><a href="#' . esc_attr( $error_item['input_id'] ) . '">' . esc_html( $error_item['label'] . ': ' . $error_item['message'] ) . '</a></li>';
			}
			$scope_error_body .= '</ul>';
		}
		foreach ( $fields as $field_key => $presentation ) {
			if ( null !== $field_error( $field_key ) ) {
				$scope_error_body .= '<p id="' . esc_attr( $presentation[0] ) . '" data-ran-booster-ui-notice-field' . ( array_key_exists( $field_key, $general_errors ) ? ' data-ran-booster-ui-notice-request-field' : '' ) . '>' . esc_html( $presentation[1] . ': ' . $field_error( $field_key ) ) . '</p>';
			}
		}
		$scope_warning = $failed && $general_feedback_warning;
		\RAN\Admin\Component\AdminNotice::print(
			$scope_warning ? 'warning' : 'error',
			$scope_error_body,
			array(
				'id'         => 'ran-booster-general-' . $scope . '-error',
				'attributes' => array(
					'data-ran-booster-admin-mutation-error' => true,
					'data-ran-booster-general-failed'     => $failed,
					'data-ran-booster-general-warning'    => $scope_warning,
					'data-ran-booster-save-level-error'   => $has_save_level_error,
					'data-ran-booster-field-summary-only' => $field_summary_only,
					'data-feedback-key'                   => $failed && ! $field_summary_only ? 'general_settings_' . $scope : null,
					'role'                                => $has_error && $failed && ! $global_failure ? ( $scope_warning ? 'status' : 'alert' ) : null,
					'tabindex'                            => $has_error && $failed && ! $global_failure ? '-1' : null,
					'hidden'                              => ! $has_error,
				),
			)
		);
		?>
	<?php
};
?>
<?php if ( 'all' === $general_scope ) { ?>
	<div id="ran-booster-general-region" class="ran-booster-settings__general"<?php echo ! empty( $general_save_succeeded ) ? ' data-ran-booster-general-saved' : ''; ?>>
	<?php ob_start(); ?>
		<?php
		if ( ! empty( $general_saved ) && null === $general_feedback ) {
			echo \RAN\Admin\Feedback\FeedbackFlash::container( \RAN\Admin\Feedback\FeedbackFlash::item( 'general_saved', 'success', __( 'Settings saved.', 'ran-booster' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- item() escapes every value in the static fallback.
		} elseif ( null !== $general_feedback && in_array( $general_failed_scope, array( null, 'all' ), true ) ) {
			if ( $general_error_notice ) {
				\RAN\Admin\Component\AdminNotice::print(
					$general_feedback_warning ? 'warning' : 'error',
					'<p data-ran-booster-ui-notice-primary>' . esc_html( $general_feedback ) . '</p>',
					array(
						'id'          => 'ran-booster-general-error',
						'notice_type' => $general_feedback_warning ? 'warning' : 'info',
						'attributes'  => array(
							'data-ran-booster-admin-mutation-error' => true,
							'data-feedback-key' => 'general_settings_all',
							'role'              => $general_feedback_warning ? 'status' : 'alert',
							'tabindex'          => '-1',
						),
					)
				);
			} else {
				wp_admin_notice(
					'<div data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>' . esc_html( $general_feedback ) . '</p></div>',
					array(
						'type'               => 'info',
						'id'                 => 'ran-booster-general-error',
						'additional_classes' => array( 'inline' ),
						'attributes'         => array( 'data-ran-booster-admin-mutation-error' ),
						'paragraph_wrap'     => false,
					)
				);
			}
		}
		?>
		<noscript><p><?php esc_html_e( 'JavaScript is unavailable. Use Save setting beside each switch, and Save changes for numeric settings. Each save reloads Settings; save one group before editing another.', 'ran-booster' ); ?></p></noscript>
<?php } ?>
<?php if ( 'all' === $general_scope || 'hide_github' === $general_scope ) { ?>
	<?php $open_scope( 'hide_github' ); ?>
			<fieldset class="ran-booster-settings__group">
				<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons['hide_github'], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles['hide_github'] ); ?></span></span></legend>
				<?php
				if ( ! $hide_locked ) {
					?>
					<input type="hidden" name="ran_booster[preferences][hide_github]" value="0"><?php } ?>
						<label id="ran-booster-hide-github-label" class="ran-booster-settings__switch-label" for="ran-booster-hide-github"><?php esc_html_e( 'Hide GitHub UI', 'ran-booster' ); ?></label>
						<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="general-preference"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="ran-booster-hide-github" type="checkbox" role="switch" aria-labelledby="ran-booster-hide-github-label" aria-describedby="ran-booster-hide-github-help<?php echo null === $field_error( 'hide_github' ) ? '' : ' ran-booster-hide-github-error'; ?>" name="ran_booster[preferences][hide_github]" value="1"<?php checked( true, $hide_display_value ); ?><?php disabled( $hide_locked ); ?><?php echo null === $field_error( 'hide_github' ) ? '' : ' aria-invalid="true"'; ?>><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>
						<?php
						\RAN\Admin\Component\StatusBadge::print_intent(
							$hide_confirmed ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ),
							$hide_confirmed ? 'stable' : 'none',
							array(
								'data-ran-booster-toggle-status' => '',
								'role' => 'status',
							)
						);
						?>
																																																																																																			</div>
				<?php
				$render_reason( 'ran-booster-hide-github-help', 'info', ( $source_labels[ $hide['source'] ] ?? __( 'Unknown source', 'ran-booster' ) ) . '. ' . ( $visibility_reasons[ $github_visibility['reason'] ] ?? ( $github_visibility['hidden'] ? __( 'GitHub navigation is currently hidden.', 'ran-booster' ) : __( 'GitHub navigation remains available.', 'ran-booster' ) ) ) );
				$render_configuration( array( 'hide_github' => 'RAN_BOOSTER_HIDE_GITHUB_UI' ) );
				?>
			</fieldset>
<div class="ran-booster-settings__toggle-actions">
	<button id="ran-booster-save-hide_github" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save<?php disabled( $hide_locked ); ?>><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
</div>
	<?php if ( isset( $general_navigation ) ) { ?>
<template data-ran-booster-general-navigation>
		<?php foreach ( $general_navigation as $general_tab ) { ?>
			<?php
			if ( 'troubleshooting' === $general_tab['key'] ) {
				continue;
			}
			?>
			<?php if ( 'portability' === $general_tab['key'] ) { ?>
		<a class="ran-section-navigation__link" href="<?php echo esc_url( $general_admin_url . '?page=ran-booster-plugins' ); ?>"><?php esc_html_e( 'Plugins', 'ran-booster' ); ?></a>
		<a class="ran-section-navigation__link" href="<?php echo esc_url( $general_admin_url . '?page=ran-booster-themes' ); ?>"><?php esc_html_e( 'Themes', 'ran-booster' ); ?></a>
	<?php } else { ?>
		<a class="ran-section-navigation__link" href="<?php echo esc_url( $general_tab['url'] ); ?>"><?php echo esc_html( $general_tab['label'] ); ?></a>
	<?php } ?>
	<?php } ?>
</template>
	<?php } ?>
</form></div>
<?php } ?>
<?php if ( 'all' === $general_scope || 'self_update_discovery' === $general_scope ) { ?>

	<?php $open_scope( 'self_update_discovery' ); ?>
			<fieldset class="ran-booster-settings__group">
				<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons['self_update_discovery'], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles['self_update_discovery'] ); ?></span></span></legend>
				<?php
				if ( ! $discovery['locked'] ) {
					?>
					<input type="hidden" name="ran_booster[preferences][self_update_discovery]" value="0"><?php } ?>
				<div class="ran-booster-settings__update-controls">
					<div><label id="ran-booster-self-update-discovery-label" class="ran-booster-settings__switch-label" for="ran-booster-self-update-discovery"><?php esc_html_e( 'Check for Core updates', 'ran-booster' ); ?></label>
					<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="general-preference"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="ran-booster-self-update-discovery" type="checkbox" role="switch" aria-labelledby="ran-booster-self-update-discovery-label" aria-describedby="ran-booster-self-update-discovery-help<?php echo null === $field_error( 'self_update_discovery' ) ? '' : ' ran-booster-self-update-discovery-error'; ?>" name="ran_booster[preferences][self_update_discovery]" value="1"<?php checked( '1', $general_attempted['self_update_discovery'] ?? ( $discovery['value'] ? '1' : '0' ) ); ?><?php disabled( $discovery['locked'] ); ?><?php echo null === $field_error( 'self_update_discovery' ) ? '' : ' aria-invalid="true"'; ?>><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>
					<?php
					\RAN\Admin\Component\StatusBadge::print_intent(
						$discovery['value'] ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ),
						$discovery['value'] ? 'stable' : 'none',
						array(
							'data-ran-booster-toggle-status' => '',
							'role' => 'status',
						)
					);
					?>
					</div></div>
				</div>
				<?php $render_reason( 'ran-booster-self-update-discovery-help', $status_intent, 'enabled' === $status_mode ? __( 'Core updates are enabled.', 'ran-booster' ) : ( $update_reasons[ $status_reason ] ?? __( 'Core updates are currently unavailable.', 'ran-booster' ) ) ); ?>
				<?php if ( is_string( $core_update_check_error ?? null ) && '' !== $core_update_check_error ) { ?>
					<?php
					\RAN\Admin\Component\AdminNotice::print_text(
						'error',
						$core_update_check_error,
						array(
							'id'         => 'ran-booster-check-core-updates-error',
							'attributes' => array(
								'data-feedback-key' => 'core_updates_check_failed',
								'role'              => 'alert',
								'tabindex'          => '-1',
							),
						)
					);
					?>
				<?php } ?>
				<div class="ran-booster-settings__update-summary">
					<dl class="ran-booster-settings__update-facts">
						<div><dt><?php esc_html_e( 'Installed version', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( $installed_version ?? __( 'Unknown', 'ran-booster' ) ); ?></code></dd></div>
						<div><dt><?php esc_html_e( 'Available version', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( $offered_version ?? __( 'No newer offer', 'ran-booster' ) ); ?></code></dd></div>
						<div><dt><?php esc_html_e( 'Latest check result', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( $core_update_status['last_check_outcome'] ?? __( 'No completed check recorded', 'ran-booster' ) ); ?></code></dd></div>
					</dl>
					<button form="ran-booster-check-core-updates" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Checking…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Checking for Core updates. This can take a few seconds.', 'ran-booster' ); ?>"<?php echo $check_available ? '' : ( 'enabled' === $status_mode ? ' aria-describedby="ran-booster-check-updates-unavailable"' : ' aria-describedby="ran-booster-self-update-discovery-help"' ); ?><?php disabled( ! $check_available ); ?>><?php esc_html_e( 'Check for updates', 'ran-booster' ); ?></button>
				</div>

				<?php if ( ! $check_available && 'enabled' === $status_mode ) { ?>
					<p id="ran-booster-check-updates-unavailable" class="description"><?php esc_html_e( 'Checking is unavailable for this site or your account.', 'ran-booster' ); ?></p>
				<?php } ?>
				<?php if ( is_int( $success_at ) || is_string( $core_update_status['last_check_code'] ?? null ) ) { ?>
					<dl class="ran-booster-settings__update-facts ran-booster-settings__update-facts--detail">
						<?php if ( is_int( $success_at ) ) { ?>
							<div><dt><?php esc_html_e( 'Last successful check', 'ran-booster' ); ?></dt><dd><?php echo $success_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() or esc_html__() escapes every value. ?></dd></div>
						<?php } ?>
						<?php if ( is_string( $core_update_status['last_check_code'] ?? null ) ) { ?>
							<div><dt><?php esc_html_e( 'Check diagnostic code', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( $core_update_status['last_check_code'] ); ?></code></dd></div>
						<?php } ?>
					</dl>
				<?php } ?>
				<?php
				if ( null !== $native_update_url && '' !== $native_update_url ) {
					?>
					<p><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $native_update_url ); ?>"><?php esc_html_e( 'Update now', 'ran-booster' ); ?></a></p><?php } ?>
				<?php $render_configuration( array( 'self_update_discovery' => 'RAN_BOOSTER_SELF_UPDATE_MODE' ) ); ?>
			</fieldset>
<div class="ran-booster-settings__toggle-actions">
	<button id="ran-booster-save-self_update_discovery" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save<?php disabled( $discovery['locked'] ); ?>><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
</div>
</form></div>
<?php } ?>
<?php
if ( 'all' === $general_scope || 'security_advisories' === $general_scope ) {
	$advisories           = $field( 'security_advisories' );
	$advisories_waiting   = 'code' !== $advisories['source'] && true === $advisories['value'] && 'enabled' !== $status_mode;
	$advisories_described = implode(
		' ',
		array_filter(
			array(
				$advisories_waiting ? 'ran-booster-security-advisories-status' : '',
				'ran-booster-security-advisories-help',
				null === $field_error( 'security_advisories' ) ? '' : 'ran-booster-security-advisories-error',
			)
		)
	);
	$open_scope( 'security_advisories' );
	?>
	<fieldset class="ran-booster-settings__group">
		<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons['security_advisories'], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles['security_advisories'] ); ?></span></span></legend>
		<?php
		if ( ! $advisories['locked'] ) {
			?>
			<input type="hidden" name="ran_booster[preferences][security_advisories]" value="0"><?php } ?>
		<label id="ran-booster-security-advisories-label" class="ran-booster-settings__switch-label" for="ran-booster-security-advisories"><?php esc_html_e( 'Check for RAN Booster security advisories', 'ran-booster' ); ?></label>
		<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="general-preference"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="ran-booster-security-advisories" type="checkbox" role="switch" aria-labelledby="ran-booster-security-advisories-label" aria-describedby="<?php echo esc_attr( $advisories_described ); ?>" name="ran_booster[preferences][security_advisories]" value="1"<?php checked( '1', $general_attempted['security_advisories'] ?? ( $advisories['value'] ? '1' : '0' ) ); ?><?php disabled( $advisories['locked'] ); ?><?php echo null === $field_error( 'security_advisories' ) ? '' : ' aria-invalid="true"'; ?>><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>
		<?php
		\RAN\Admin\Component\StatusBadge::print_intent(
			$advisories['value'] ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ),
			$advisories['value'] ? 'stable' : 'none',
			array(
				'data-ran-booster-toggle-status' => '',
				'role'                           => 'status',
			)
		);
		?>
		</div>
		<?php
		if ( $advisories_waiting ) {
			$render_reason( 'ran-booster-security-advisories-status', 'info', __( 'Advisory checks wait until Core update checks are active on this installation.', 'ran-booster' ) );
		}
		?>
		<p id="ran-booster-security-advisories-help" class="description"><?php esc_html_e( 'Checks GitHub every 12–24 hours for signed RAN Booster security and compatibility notices.', 'ran-booster' ); ?></p>
		<p id="ran-booster-security-advisories-disclosure" class="description"><?php esc_html_e( "When Core update checks are active, Booster fetches a static, Ed25519-signed advisories.json file from RocketsAreNostalgic/ran-booster-advisories on GitHub every 12–24 hours (sending only User-Agent: RAN-Booster/<version>, with no site URL, installation ID, credentials, or usage statistics; GitHub processes the HTTPS request under GitHub's privacy policy and provides no IP or access logs to Rockets Are Nostalgic). Advisory checks carry security and compatibility notices only, are a best-effort informational convenience provided AS-IS under GPL-2.0 rather than a real-time monitoring service or SLA, and do not replace testing updates or subscribing to GitHub Security Advisories. Disable anytime in Booster → Settings or with define( 'RAN_BOOSTER_ADVISORIES', false ); in wp-config.php.", 'ran-booster' ); ?></p>
		<p id="ran-booster-security-advisories-transparency" class="description"><?php esc_html_e( 'Booster sends no usage statistics today. If optional usage statistics are offered in a future release, they will always be off by default and require explicit opt-in.', 'ran-booster' ); ?></p>
		<?php $render_configuration( array( 'security_advisories' => 'RAN_BOOSTER_ADVISORIES' ) ); ?>
	</fieldset>
	<div class="ran-booster-settings__toggle-actions">
		<button id="ran-booster-save-security_advisories" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save<?php disabled( $advisories['locked'] ); ?>><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
	</div>
	</form></div>
	<?php
}
?>
<?php
$source_scopes = array_filter(
	array(
		'branch_sources'               => array(
			__( 'Allow branch sources', 'ran-booster' ),
			__( 'Branch sources are always enabled in development.', 'ran-booster' ),
			null,
		),
		'mutable_release_auto_updates' => array(
			__( 'Allow automatic updates from mutable releases', 'ran-booster' ),
			null,
			__( 'Off by default. Turn on only if you accept unattended WordPress auto-updates from releases whose assets can be replaced in place or lack a published digest; turning this on also waives exact-commit and provenance/attestation checks for automatic updates.', 'ran-booster' ),
		),
	),
	static fn ( string $scope ): bool => 'all' === $general_scope || $scope === $general_scope,
	ARRAY_FILTER_USE_KEY
);
foreach ( $source_scopes as $source_scope => list( $source_label, $source_development, $source_static_help ) ) {
	$source             = $field( $source_scope );
	$source_id          = 'ran-booster-' . str_replace( '_', '-', $source_scope );
	$source_lock_reason = is_string( $branch_sources_lock_reason ?? null ) ? $branch_sources_lock_reason : '';
	$source_editable    = isset( $branch_sources_editable ) ? true === $branch_sources_editable : '' === $source_lock_reason;
	$source_locked      = true === $source['locked'] || ! $source_editable;
	$forced_in_dev      = $development_site && null !== $source_development;
	$source_help        = match ( true ) {
		$forced_in_dev => $source_development,
		'code' === $source['source'] => $source_labels['code'] . '.',
		'address_changed' === $source['error'] => __( 'Turned off: the site address changed.', 'ran-booster' ),
		true === $source['value'] => sprintf( /* translators: %s: site address. */ __( 'On for %s', 'ran-booster' ), $site_address ),
		default => null,
	};
	$source_unavailable = ! $source['locked'] && ! $source_editable
		? ( 'mutable_release_auto_updates' === $source_scope
			? ( 'file_mods_disabled' === $source_lock_reason
				? __( 'This site does not allow file changes, so automatic updates for mutable releases cannot be changed here.', 'ran-booster' )
				: __( 'Changing automatic updates for mutable releases requires permission to update plugins and themes.', 'ran-booster' ) )
			: ( 'file_mods_disabled' === $source_lock_reason
				? __( 'This site does not allow file changes, so branch sources cannot be changed here.', 'ran-booster' )
				: __( 'Changing branch sources requires permission to update plugins and themes.', 'ran-booster' ) ) )
		: null;
	$source_help_intent = ! $forced_in_dev && 'code' !== $source['source'] && 'address_changed' === $source['error'] ? 'warning' : 'info';
	$source_described   = implode( ' ', array_filter( array( null === $source_static_help ? '' : $source_id . '-description', null === $source_help ? '' : $source_id . '-help', null === $source_unavailable ? '' : $source_id . '-unavailable', null === $field_error( $source_scope ) ? '' : $source_id . '-error' ) ) );
	$open_scope( $source_scope );
	?>
	<fieldset class="ran-booster-settings__group">
		<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons[ $source_scope ], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles[ $source_scope ] ); ?></span></span></legend>
	<?php
	if ( ! $source_locked ) {
		?>
		<input type="hidden" name="ran_booster[preferences][<?php echo esc_attr( $source_scope ); ?>]" value="0"><?php } ?>
		<label id="<?php echo esc_attr( $source_id ); ?>-label" class="ran-booster-settings__switch-label" for="<?php echo esc_attr( $source_id ); ?>"><?php echo esc_html( $source_label ); ?></label>
		<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="general-preference"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="<?php echo esc_attr( $source_id ); ?>" type="checkbox" role="switch" aria-labelledby="<?php echo esc_attr( $source_id ); ?>-label"<?php echo '' === $source_described ? '' : ' aria-describedby="' . esc_attr( $source_described ) . '"'; ?> name="ran_booster[preferences][<?php echo esc_attr( $source_scope ); ?>]" value="1"<?php checked( '1', $general_attempted[ $source_scope ] ?? ( $source['value'] ? '1' : '0' ) ); ?><?php disabled( $source_locked ); ?><?php echo null === $field_error( $source_scope ) ? '' : ' aria-invalid="true"'; ?>><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>
		<?php
		\RAN\Admin\Component\StatusBadge::print_intent(
			$source['value'] ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ),
			$source['value'] ? 'stable' : 'none',
			array(
				'data-ran-booster-toggle-status' => '',
				'role'                           => 'status',
			)
		);
		?>
		</div>
		<?php if ( null !== $source_static_help ) { ?>
			<p id="<?php echo esc_attr( $source_id . '-description' ); ?>" class="description"><?php echo esc_html( $source_static_help ); ?></p>
		<?php } ?>
		<?php if ( null !== $source_help ) { ?>
			<?php $render_reason( $source_id . '-help', $source_help_intent, $source_help ); ?>
		<?php } ?>
		<?php if ( null !== $source_unavailable ) { ?>
			<p id="<?php echo esc_attr( $source_id . '-unavailable' ); ?>" class="description"><?php echo esc_html( $source_unavailable ); ?></p>
		<?php } ?>
		<?php
		$paused_parts = array();
		foreach ( array( 'plugin', 'theme' ) as $paused_type ) {
			$paused_count = (int) ( $paused_counts[ $source_scope ][ $paused_type ] ?? 0 );
			if ( $paused_count > 0 ) {
				/* translators: %d: number of paused plugins or themes. */
				$paused_label   = 'plugin' === $paused_type ? _n( '%d plugin', '%d plugins', $paused_count, 'ran-booster' ) : _n( '%d theme', '%d themes', $paused_count, 'ran-booster' );
				$paused_parts[] = '<a href="' . esc_url( $general_admin_url . '?page=ran-booster-' . $paused_type . 's&attention=paused' ) . '">' . esc_html( sprintf( $paused_label, $paused_count ) ) . '</a>';
			}
		}
		if ( array() !== $paused_parts ) {
			?>
		<p class="description"><?php echo wp_kses_post( sprintf( /* translators: %s: linked numbers of paused plugins and themes. */ __( 'Paused: %s', 'ran-booster' ), implode( ', ', $paused_parts ) ) ); ?></p>
		<?php } ?>
		<?php $render_configuration( array( $source_scope => 'RAN_BOOSTER_ALLOW_' . strtoupper( $source_scope ) ) ); ?>
	</fieldset>
	<div class="ran-booster-settings__toggle-actions">
		<button id="ran-booster-save-<?php echo esc_attr( $source_scope ); ?>" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save<?php disabled( $source_locked ); ?>><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
	</div>
	</form></div>
	<?php
}
if ( 'all' === $general_scope || 'deployment_failure_emails' === $general_scope ) {
	$failure_emails = $field( 'deployment_failure_emails' );
	$open_scope( 'deployment_failure_emails' );
	?>
	<fieldset class="ran-booster-settings__group">
		<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons['deployment_failure_emails'], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles['deployment_failure_emails'] ); ?></span></span></legend>
	<?php
	if ( ! $failure_emails['locked'] ) {
		?>
		<input type="hidden" name="ran_booster[preferences][deployment_failure_emails]" value="0"><?php } ?>
		<label id="ran-booster-deployment-failure-emails-label" class="ran-booster-settings__switch-label" for="ran-booster-deployment-failure-emails"><?php esc_html_e( 'Deployment failure email notifications', 'ran-booster' ); ?></label>
		<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="general-preference"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="ran-booster-deployment-failure-emails" type="checkbox" role="switch" aria-labelledby="ran-booster-deployment-failure-emails-label" aria-describedby="ran-booster-deployment-failure-emails-help<?php echo null === $field_error( 'deployment_failure_emails' ) ? '' : ' ran-booster-deployment-failure-emails-error'; ?>" name="ran_booster[preferences][deployment_failure_emails]" value="1"<?php checked( '1', $general_attempted['deployment_failure_emails'] ?? ( $failure_emails['value'] ? '1' : '0' ) ); ?><?php disabled( $failure_emails['locked'] ); ?><?php echo null === $field_error( 'deployment_failure_emails' ) ? '' : ' aria-invalid="true"'; ?>><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>
		<?php
		\RAN\Admin\Component\StatusBadge::print_intent(
			$failure_emails['value'] ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ),
			$failure_emails['value'] ? 'stable' : 'none',
			array(
				'data-ran-booster-toggle-status' => '',
				'role'                           => 'status',
			)
		);
		?>
		</div>
		<p id="ran-booster-deployment-failure-emails-help" class="description"><?php esc_html_e( 'Email the site administrator when an unattended webhook or bulk update fails. Admin notices remain active.', 'ran-booster' ); ?></p>
		<?php $render_configuration( array( 'deployment_failure_emails' => 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ) ); ?>
	</fieldset>
	<div class="ran-booster-settings__toggle-actions">
		<button id="ran-booster-save-deployment_failure_emails" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save<?php disabled( $failure_emails['locked'] ); ?>><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
	</div>
	</form></div>
	<?php
}
if ( 'all' === $general_scope ) {
	$card_body        = (string) ob_get_clean();
	$card_id          = 'ran-booster-general-heading';
	$card_modifier    = 'ran-booster-settings__preferences';
	$card_title       = '<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'sliders', 'ran-booster-icon--muted', 16 ) . '<span>' . esc_html__( 'General preferences', 'ran-booster' ) . '</span></span>';
	$card_description = esc_html( implode( ' · ', array( $group_titles['hide_github'], $group_titles['self_update_discovery'], $group_titles['security_advisories'], $group_titles['branch_sources'], $group_titles['mutable_release_auto_updates'], $group_titles['deployment_failure_emails'] ) ) );
	$card_badge       = '';
	$card_open        = true;
	$card_body_class  = '';
	$card_attributes  = array();
	require __DIR__ . '/settings-card.php';
	ob_start();
}
?>
<?php if ( 'all' === $general_scope || 'numeric' === $general_scope ) { ?>
	<?php $open_scope( 'numeric' ); ?>
			<fieldset class="ran-booster-settings__group">
				<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons['history'], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles['history'] ); ?></span></span></legend>
				<div class="ran-booster-settings__history-fields">
					<div class="ran-booster-settings-field">
				<p><label for="ran-booster-history-rows"><?php esc_html_e( 'Maximum records', 'ran-booster' ); ?></label><br><input id="ran-booster-history-rows" type="number" min="200" max="100000" step="1" name="ran_booster[preferences][history_rows]" value="<?php echo esc_attr( $value( 'history_rows' ) ); ?>" data-error-target="ran-booster-history-rows-error" data-error-message="<?php echo esc_attr( $numeric_error_messages['history_rows'] ); ?>" data-field-label="<?php echo esc_attr( $numeric_fields['history_rows'][3] ); ?>" aria-describedby="<?php echo esc_attr( null === $field_error( 'history_rows' ) ? 'ran-booster-history-help' : 'ran-booster-history-rows-error ran-booster-history-help' ); ?>"<?php disabled( $field( 'history_rows' )['locked'] ); ?><?php echo null === $field_error( 'history_rows' ) ? '' : ' aria-invalid="true"'; ?><?php echo 'history_rows' === $first_invalid_numeric ? ' autofocus' : ''; ?>></p>
						<?php $render_numeric_indicator( 'history_rows' ); ?>
					</div>
					<div class="ran-booster-settings-field">
				<p><label for="ran-booster-history-days"><?php esc_html_e( 'Retention days', 'ran-booster' ); ?></label><br><input id="ran-booster-history-days" type="number" min="1" max="365" step="1" name="ran_booster[preferences][history_days]" value="<?php echo esc_attr( $value( 'history_days' ) ); ?>" data-error-target="ran-booster-history-days-error" data-error-message="<?php echo esc_attr( $numeric_error_messages['history_days'] ); ?>" data-field-label="<?php echo esc_attr( $numeric_fields['history_days'][3] ); ?>" aria-describedby="<?php echo esc_attr( null === $field_error( 'history_days' ) ? 'ran-booster-history-help' : 'ran-booster-history-days-error ran-booster-history-help' ); ?>"<?php disabled( $field( 'history_days' )['locked'] ); ?><?php echo null === $field_error( 'history_days' ) ? '' : ' aria-invalid="true"'; ?><?php echo 'history_days' === $first_invalid_numeric ? ' autofocus' : ''; ?>></p>
						<?php $render_numeric_indicator( 'history_days' ); ?>
					</div>
				</div>
				<p id="ran-booster-history-help" class="description"><?php esc_html_e( 'Lowering these values does not immediately delete protected records. Pruned records cannot be recovered.', 'ran-booster' ); ?></p>
				<?php
				$render_configuration(
					array(
						'history_rows' => 'RAN_BOOSTER_HISTORY_ROWS',
						'history_days' => 'RAN_BOOSTER_HISTORY_DAYS',
					)
				);
				?>
			</fieldset>
			<fieldset class="ran-booster-settings__group ran-booster-settings-field">
				<legend><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $group_icons['download'], 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $group_titles['download'] ); ?></span></span></legend>
					<p><label for="ran-booster-max-download-mib"><?php esc_html_e( 'Maximum repository ZIP download (MiB)', 'ran-booster' ); ?></label><br><input id="ran-booster-max-download-mib" type="number" min="1" max="511.99999904632568359375" step="any" inputmode="decimal" name="ran_booster[preferences][max_download_mib]" value="<?php echo esc_attr( $download_mib_value ); ?>" data-error-target="ran-booster-max-download-mib-error" data-error-message="<?php echo esc_attr( $numeric_error_messages['max_download_bytes'] ); ?>" data-field-label="<?php echo esc_attr( $numeric_fields['max_download_bytes'][3] ); ?>" aria-describedby="<?php echo esc_attr( null === $field_error( 'max_download_bytes' ) ? 'ran-booster-max-download-mib-help' : 'ran-booster-max-download-mib-error ran-booster-max-download-mib-help' ); ?>"<?php disabled( $field( 'max_download_bytes' )['locked'] ); ?><?php echo null === $field_error( 'max_download_bytes' ) ? '' : ' aria-invalid="true"'; ?><?php echo 'max_download_bytes' === $first_invalid_numeric ? ' autofocus' : ''; ?>></p>
					<?php $render_numeric_indicator( 'max_download_bytes' ); ?>
					<div class="ran-booster-popover-anchor">
						<p id="ran-booster-max-download-mib-help" class="description"><?php esc_html_e( 'Limits the compressed repository ZIP.', 'ran-booster' ); ?></p>
						<?php
						if ( null !== $branch_ceiling ) {
							/* translators: 1: derived branch expansion ceiling in MiB, 2: exact ceiling in bytes. */
							$branch_ceiling_text = sprintf( __( 'Branch packages have a separate expanded-content ceiling of %1$s MiB (%2$s bytes; 4× the download limit).', 'ran-booster' ), $branch_ceiling_mib, number_format_i18n( $branch_ceiling ) );
							\RAN\Admin\Component\Popover::print( __( 'About branch package limits', 'ran-booster' ), '<p>' . esc_html( $branch_ceiling_text ) . '</p>' );
						}
						?>
					</div>
					<?php if ( ! $download_code_invalid && null === $branch_ceiling ) { ?>
					<p class="description"><?php esc_html_e( 'The derived branch expansion ceiling cannot be calculated on this host.', 'ran-booster' ); ?></p>
					<?php } ?>
				<?php $render_configuration( array( 'max_download_bytes' => 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ) ); ?>
			</fieldset><div class="ran-booster-settings__save-actions ran-booster-settings__card-footer" data-ran-booster-card-footer><button id="ran-booster-save-numeric-bottom" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"<?php disabled( array() === $numeric_baseline ); ?>><?php esc_html_e( 'Save changes', 'ran-booster' ); ?></button><span class="screen-reader-text" data-ran-booster-unsaved><?php esc_html_e( 'No pending numeric changes.', 'ran-booster' ); ?></span></div>
</form></div>
<?php } ?>
<?php
if ( 'all' === $general_scope ) {
	$card_body        = (string) ob_get_clean();
	$card_id          = 'ran-booster-limits-heading';
	$card_modifier    = 'ran-booster-settings__limits';
	$card_title       = '<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'history', 'ran-booster-icon--muted', 16 ) . '<span>' . esc_html__( 'History and download limits', 'ran-booster' ) . '</span></span>';
	$card_description = esc_html( implode( ' · ', array( $group_titles['history'], $group_titles['download'] ) ) );
	$card_badge       = '';
	$card_open        = true;
	$card_body_class  = 'ran-booster-settings__card-body--footed';
	$card_attributes  = array();
	require __DIR__ . '/settings-card.php';
	?>
	</div>
	<?php
}
