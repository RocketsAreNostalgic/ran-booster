<?php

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
		switch ( $failure->getMessage() ) {
			case 'Booster has unfinished work that must be resolved before cleanup.':
				$ran_booster_diagnostic = 'uninstall_deployments_unfinished';
				$ran_booster_guidance   = esc_html__( 'Reactivate Booster if needed and review unfinished deployments before retrying Delete.', 'ran-booster' );
				break;
			case 'Booster could not verify recorded work before cleanup.':
				$ran_booster_diagnostic      = 'uninstall_custody_unverified';
				$ran_booster_is_multisite    = function_exists( 'is_multisite' ) && is_multisite();
				$ran_booster_can_plugins     = function_exists( 'current_user_can' )
					&& ( $ran_booster_is_multisite ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' ) );
				$ran_booster_plugins_url_raw = $ran_booster_can_plugins && function_exists( 'wp_kses' )
					? ( $ran_booster_is_multisite
						? ( function_exists( 'network_admin_url' ) ? network_admin_url( 'plugins.php' ) : '' )
						: ( function_exists( 'admin_url' ) ? admin_url( 'plugins.php' ) : '' ) )
					: '';
				$ran_booster_plugins_url     = '' !== $ran_booster_plugins_url_raw && function_exists( 'esc_url' )
					? esc_url( $ran_booster_plugins_url_raw )
					: '';
				$ran_booster_guidance        = sprintf(
					/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'Reactivate Booster in %1$sPlugins%2$s, then review Troubleshooting before retrying Delete.', 'ran-booster' ),
					'' !== $ran_booster_plugins_url ? '<a href="' . $ran_booster_plugins_url . '">' : '',
					'' !== $ran_booster_plugins_url ? '</a>' : ''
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
		function_exists( 'wp_kses' )
			? wp_kses( $ran_booster_die_message, array( 'a' => array( 'href' => true ) ) )
			: esc_html( $ran_booster_die_message ),
		esc_html__( 'Booster uninstall stopped', 'ran-booster' ),
		array( 'response' => 500 )
	);
}
