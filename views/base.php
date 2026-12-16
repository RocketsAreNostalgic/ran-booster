<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by Dashboard::render().
 *
 * @var string $view
 * @var string $tab_view
 * @var string $provider_view
 * @var array{label:string} $provider
 * @var string $overview_url
 * @var array<string, mixed>|null $plugin_headers
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$footer_plugin_headers     = isset( $plugin_headers ) && is_array( $plugin_headers )
	? $plugin_headers
	: get_file_data(
		dirname( __DIR__ ) . '/ran-booster.php',
		array(
			'author'     => 'Author',
			'author_uri' => 'Author URI',
			'version'    => 'Version',
		),
		'plugin'
	);
$footer_plugin_author      = is_string( $footer_plugin_headers['author'] ?? null )
	? trim( $footer_plugin_headers['author'] )
	: '';
$footer_plugin_author_url  = is_string( $footer_plugin_headers['author_uri'] ?? null )
	? trim( $footer_plugin_headers['author_uri'] )
	: '';
$footer_plugin_version     = is_string( $footer_plugin_headers['version'] ?? null )
	? trim( $footer_plugin_headers['version'] )
	: '';
$footer_plugin_author_link = esc_url( $footer_plugin_author_url );
$admin_page_modifier       = match ( $view ) {
	'extensions'      => ' ran-booster-admin--extensions ran-booster-admin--wide-collection',
	'packages/index'  => ' ran-booster-admin--packages ran-booster-admin--wide-collection',
	'packages/create',
	'packages/edit'   => ' ran-booster-admin--packages',
	default           => '',
};
$ran_admin_shell_navigation = array();
$package_type               = isset( $package_view ) ? $package_view->get_type() : '';
$admin_url                  = is_multisite()
	? network_admin_url( 'admin.php' )
	: admin_url( 'admin.php' );
$package_navigation         = array(
	array(
		'label'   => __( 'Plugins', 'ran-booster' ),
		'url'     => $admin_url . '?page=ran-booster-plugins',
		'current' => 'plugin' === $package_type,
	),
	array(
		'label'   => __( 'Themes', 'ran-booster' ),
		'url'     => $admin_url . '?page=ran-booster-themes',
		'current' => 'theme' === $package_type,
	),
);

if ( isset( $tabs ) && is_array( $tabs ) ) {
	foreach ( $tabs as $admin_tab ) {
		if ( 'troubleshooting' === ( $admin_tab['key'] ?? null ) ) {
			continue;
		}
		if ( 'portability' === ( $admin_tab['key'] ?? null ) ) {
			foreach ( $package_navigation as $package_tab ) {
				$ran_admin_shell_navigation[] = $package_tab;
			}
			continue;
		}

		$ran_admin_shell_navigation[] = array(
			'label'   => $admin_tab['label'] ?? '',
			'url'     => $admin_tab['url'] ?? '',
			'current' => ! empty( $admin_tab['active'] ),
		);
	}
}

$ran_admin_shell = array(
	'name'             => __( 'Booster', 'ran-booster' ),
	'color_scheme'     => 'inverse',
	'home_url'         => $admin_url . '?page=ran-booster',
	'strapline'        => __( 'Rockets Are Nostalgic', 'ran-booster' ),
	'logo'             => array(
		'url'    => plugins_url( 'assets/booster-nozzle-10364e-cream-transparent.svg', dirname( __DIR__ ) . '/ran-booster.php' ),
		'width'  => 32,
		'height' => 32,
	),
	'navigation_label' => __( 'Booster sections', 'ran-booster' ),
	'navigation'       => $ran_admin_shell_navigation,
);

$ran_admin_shell['navigation_variant'] = 'thick';

if ( in_array( $view, array( 'packages/create', 'packages/edit', 'packages/recovery' ), true ) && isset( $package_view, $package_return_list ) ) {
	$parent_url                           = add_query_arg( array( 'page' => $package_view->get_page_slug() ) + array_map( 'rawurlencode', $package_return_list ), $admin_url );
	$ran_admin_shell['breadcrumbs_label'] = __( 'Breadcrumbs', 'ran-booster' );
	if ( 'packages/create' === $view ) {
		/* translators: %s is plugin or theme. */
		$package_heading = sprintf( __( 'Install %s', 'ran-booster' ), $package_view->get_singular_label() );
	} elseif ( 'packages/recovery' === $view ) {
		$package_heading = is_string( $recovery_name ?? null ) ? trim( $recovery_name ) : '';
	} else {
		$package_heading = isset( $package ) && $package instanceof \RAN\Package ? trim( $package->get_display_name() ) : '';
	}
	if ( '' === $package_heading ) {
		$package_heading = $package_view->get_singular_label();
	}
	$ran_admin_shell['breadcrumbs'] = array(
		array(
			'label' => $package_view->get_plural_label(),
			'url'   => $parent_url,
		),
		array( 'label' => $package_heading ),
	);
} elseif ( 'index' === $view && 'provider.php' === ( $tab_view ?? '' ) && in_array( $provider_view ?? '', \RAN\Admin\AdminRoutes::PROVIDER_MANAGEMENT_VIEWS, true ) && isset( $provider, $overview_url ) ) {
	$ran_admin_shell['breadcrumbs_label'] = __( 'Breadcrumbs', 'ran-booster' );
	$ran_admin_shell['breadcrumbs']       = array(
		array(
			'label' => $provider['label'],
			'url'   => $overview_url,
		),
		array( 'label' => 'credentials' === $provider_view ? __( 'Credentials', 'ran-booster' ) : __( 'Webhook secrets', 'ran-booster' ) ),
	);
} elseif ( 'index' === $view && 'provider.php' === ( $tab_view ?? '' ) && 'overview' === ( $provider_view ?? '' ) && '' !== ( $requested_repository_id ?? '' ) && isset( $provider, $overview_url, $repository_list_url ) ) {
	$repository_crumb                     = is_array( $selected_repository_row ?? null ) && is_string( $selected_repository_row['repository'] ?? null ) ? trim( $selected_repository_row['repository'] ) : '';
	$ran_admin_shell['breadcrumbs_label'] = __( 'Breadcrumbs', 'ran-booster' );
	$ran_admin_shell['breadcrumbs']       = array(
		array(
			'label' => $provider['label'],
			'url'   => $overview_url,
		),
		array(
			'label' => __( 'Repositories', 'ran-booster' ),
			'url'   => $repository_list_url,
		),
		array( 'label' => '' !== $repository_crumb ? $repository_crumb : __( 'Repository unavailable', 'ran-booster' ) ),
	);
}

echo '<div class="ran-admin-shell-notices"><hr class="wp-header-end"></div>';
require __DIR__ . '/generated/ran-admin-shell.php';

?><div class="wrap ran-booster-admin<?php echo esc_attr( $admin_page_modifier ); ?>" data-ran-booster-shell-navigation>
	<?php
	\RAN\Admin\BoosterNoticeScope::render_shell_notices();
	\RAN\Admin\Feedback\FeedbackFlash::render();
	?>
	<div id="ran-booster-core-development-notice-slot">
		<?php
		if ( empty( $onboarding_local_development_notice ) && isset( $core_self_update_development_notice ) ) {
			$core_self_update_development_notice->render_shell_inline();
		}
		?>
	</div>
	<?php if ( 'packages/edit' === $view ) { ?>
	<div id="ran-booster-package-edit-region">
	<?php } ?>
	<?php if ( ! in_array( $view, array( 'packages/index', 'packages/recovery' ), true ) ) { ?>
		<?php
		$credential_form_error   = null;
		$deployment_action_error = null;
		if ( 'index' === $view && 'provider.php' === ( $tab_view ?? null ) && empty( $route_not_found ) && ! isset( $add_on_tab )
			&& ! empty( $has_credential_settings ) && ! empty( $credential_form['open'] ) && ! empty( $credential_form['draft'] ) && isset( $messages ) && is_array( $messages ) ) {
			foreach ( $messages as $notice_index => $notice ) {
				if ( 'ran_booster_credentials_error' === ( $notice['code'] ?? null ) && 'error' === ( $notice['type'] ?? null ) && is_string( $notice['message'] ?? null ) ) {
					$credential_form_error                = $notice['message'];
					$messages[ $notice_index ]['message'] = null;
					break;
				}
			}
		} elseif ( 'index' === $view && 'troubleshooting.php' === ( $tab_view ?? null ) && empty( $route_not_found ) && ! isset( $add_on_tab ) && isset( $messages ) && is_array( $messages ) ) {
			if ( 'logging' === ( $troubleshooting_panel ?? null ) ) {
				foreach ( $messages as $notice_index => $notice ) {
					if ( 'ran_booster_debug_capture_unavailable' === ( $notice['code'] ?? null ) && 'error' === ( $notice['type'] ?? null ) && is_string( $notice['message'] ?? null ) ) {
						$debug_capture_error                  = $notice['message'];
						$messages[ $notice_index ]['message'] = null;
						break;
					}
				}
			} elseif ( 'activity' === ( $troubleshooting_panel ?? null ) && isset( $deployment_activity ) && is_array( $deployment_activity ) ) {
				$activity_mode      = 'detail' === ( $deployment_activity['mode'] ?? 'list' ) ? 'detail' : 'list';
				$activity_items     = is_array( $deployment_activity['items'] ?? null ) ? $deployment_activity['items'] : array();
				$detail_attempt     = ( $deployment_activity['detail'] ?? null ) instanceof \RAN\Deployment\DeploymentAttempt ? $deployment_activity['detail'] : null;
				$has_activity_match = static function ( string $action, ?int $attempt_id ) use ( $activity_mode, $activity_items, $detail_attempt ): bool {
					if ( 'list' === $activity_mode ) {
						foreach ( $activity_items as $item ) {
							if ( 'request-deployment-runner' === $action && 'queued' === ( $item['state'] ?? null ) ) {
								return true;
							}
							if ( 'reconcile-deployment-worker' === $action && null !== $attempt_id && 'activity' !== ( $item['record_source'] ?? '' )
								&& 'running' === ( $item['state'] ?? null ) && (int) ( $item['id'] ?? 0 ) === $attempt_id ) {
								return true;
							}
						}
						return false;
					}
					if ( null === $detail_attempt || null === $attempt_id ) {
						return false;
					}
					$detail_data = $detail_attempt->safe_data();
					if ( (int) $detail_data['id'] !== $attempt_id ) {
						return false;
					}
					return ( 'resolve-needs-attention' === $action && $detail_attempt->requires_operator_resolution() )
						|| ( 'reconcile-deployment-worker' === $action && 'running' === \RAN\Deployment\DeploymentOutcome::display_state( $detail_data['state'], $detail_data['outcome_code'] ) );
				};
				foreach ( $messages as $notice_index => $notice ) {
					if ( 'ran_booster_deployment_action_unavailable' !== ( $notice['code'] ?? null ) || 'error' !== ( $notice['type'] ?? null ) || ! is_string( $notice['message'] ?? null ) ) {
						continue;
					}
					$notice_data    = is_array( $notice['data'] ?? null ) ? $notice['data'] : array();
					$notice_action  = is_string( $notice_data['action'] ?? null ) ? $notice_data['action'] : '';
					$notice_attempt = is_int( $notice_data['attempt_id'] ?? null ) ? $notice_data['attempt_id'] : null;
					if ( $has_activity_match( $notice_action, $notice_attempt ) ) {
						$deployment_action_error              = array(
							'action'     => $notice_action,
							'attempt_id' => $notice_attempt,
							'feedback'   => is_string( $notice['feedback'] ?? null ) ? $notice['feedback'] : 'deployment_action_failed',
							'message'    => $notice['message'],
						);
						$messages[ $notice_index ]['message'] = null;
						break;
					}
				}
			}
		}
		?>
		<?php require __DIR__ . '/notices.php'; ?>
	<?php } ?>

	<?php
	\RAN\Admin\Component\AdminNotice::print(
		'error',
		'<p data-ran-booster-ui-notice-primary></p>',
		array(
			'id'             => 'ran-booster-package-mutation-error',
			'actions_hidden' => true,
			'attributes'     => array(
				'data-ran-booster-admin-mutation-error' => true,
				'tabindex'                              => '-1',
				'hidden'                                => true,
			),
		)
	);
	?>

	<?php require __DIR__ . '/' . $view . '.php'; ?>
	<?php if ( 'packages/edit' === $view ) { ?>
	</div>
	<?php } ?>

	<hr>

	<div class="ran-booster-footer">
		<p>
			<?php
			/* translators: %s: current year. */
			echo esc_html( sprintf( __( 'Copyright © %s', 'ran-booster' ), wp_date( 'Y' ) ) );
			?>
			<?php if ( '' !== $footer_plugin_author && '' !== $footer_plugin_author_link ) { ?>
				<a href="<?php echo esc_url( $footer_plugin_author_link ); ?>"><?php echo esc_html( $footer_plugin_author ); ?></a>
			<?php } else { ?>
				<?php echo esc_html( $footer_plugin_author ); ?>
			<?php } ?>
			<?php if ( '' !== $footer_plugin_version ) { ?>
				| <?php /* translators: %s: installed Booster version. */ ?>
				<?php echo esc_html( sprintf( __( 'Booster %s', 'ran-booster' ), $footer_plugin_version ) ); ?>
			<?php } ?>
		</p>
	</div>
</div>
<?php
// The feedback host and intent-changing notices share this one icon template.
\RAN\Admin\Component\NoticeIcon::print_template();
