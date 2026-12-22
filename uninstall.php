<?php
/**
 * Removes Booster's local data on Delete, or stops with a diagnostic code when that is not safe.
 *
 * @package RAN\Booster
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

try {
	require_once __DIR__ . '/autoload.php';
	$ran_booster_secrets = new \RAN\Secrets\SecretsFile(
		availability: \RAN\Secrets\SecretsRuntimeAvailability::for_confirmed_uninstall( __DIR__ . '/ran-booster.php' )
	);
	( new \RAN\Uninstall\LocalDataRemover(
		$ran_booster_secrets,
		new \RAN\Logging\TemporaryDebugCapture( $ran_booster_secrets->path() ),
		new \RAN\Secrets\WpConfigSecretsPathWriter()
	) )->remove();
} catch ( \Throwable $failure ) {
	$ran_booster_diagnostic = $failure instanceof \RAN\Secrets\SecretsStorageUnavailable
		? $failure->reason()
		: 'uninstall_failed';
	$ran_booster_guidance   = '';
	if ( get_class( $failure ) === \RuntimeException::class ) {
		$ran_booster_is_multisite  = is_multisite();
		$ran_booster_plugins_url   = ( $ran_booster_is_multisite ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' ) )
			? esc_url( $ran_booster_is_multisite ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) )
			: '';
		$ran_booster_plugins_open  = '' !== $ran_booster_plugins_url ? '<a href="' . $ran_booster_plugins_url . '">' : '';
		$ran_booster_plugins_close = '' !== $ran_booster_plugins_url ? '</a>' : '';
		switch ( $failure->getMessage() ) {
			case 'Booster has unfinished work that must be resolved before cleanup.':
				$ran_booster_diagnostic = 'uninstall_deployments_unfinished';
				$ran_booster_guidance   = sprintf(
					/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'Reactivate Booster in %1$sPlugins%2$s if needed and review unfinished deployments before retrying Delete.', 'ran-booster' ),
					$ran_booster_plugins_open,
					$ran_booster_plugins_close
				);
				break;
			case 'Booster could not verify recorded work before cleanup.':
				$ran_booster_diagnostic = 'uninstall_custody_unverified';
				$ran_booster_guidance   = sprintf(
					/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'Reactivate Booster in %1$sPlugins%2$s, then review Troubleshooting before retrying Delete.', 'ran-booster' ),
					$ran_booster_plugins_open,
					$ran_booster_plugins_close
				);
				break;
		}
	}
	\RAN\Logging\BoosterLogger::log_exception(
		'secrets or local data cleanup blocked uninstall',
		$failure,
		array(
			'diagnostic_id' => $ran_booster_diagnostic,
			'event'         => 'uninstall_failed',
			'operation'     => 'uninstall',
			'outcome_code'  => $ran_booster_diagnostic,
			'source'        => 'wordpress',
			'state'         => 'blocked',
			'step'          => 'cleanup',
		)
	);
	$ran_booster_die_message = sprintf(
		/* translators: 1: stable uninstall diagnostic code, 2: escaped recovery guidance. */
		esc_html__( 'Booster could not safely remove all of its local data. WordPress kept the plugin files. Diagnostic code: %1$s. Some local data may already have been removed. Resolve the reported problem before retrying Delete. Reactivating Booster does not restore removed data. %2$s', 'ran-booster' ),
		esc_html( $ran_booster_diagnostic ),
		$ran_booster_guidance
	);
	wp_die(
		wp_kses( $ran_booster_die_message, array( 'a' => array( 'href' => true ) ) ),
		esc_html__( 'Booster uninstall stopped', 'ran-booster' ),
		array( 'response' => 500 )
	);
}
