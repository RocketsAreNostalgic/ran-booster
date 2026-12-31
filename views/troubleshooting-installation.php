<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * Troubleshooting Installation panel: read-only Environment, Booster, Secure storage & database,
 * Managed Plugins & Themes, and Providers and extensions entries.
 *
 * @var array<string, mixed> $troubleshooting
 * @var array<string, mixed> $core_self_update
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}
$installation        = is_array( $troubleshooting['installation_details'] ?? null ) ? $troubleshooting['installation_details'] : array();
$environment         = is_array( $troubleshooting['environment'] ?? null ) ? $troubleshooting['environment'] : array();
$environment_summary = array_intersect_key( $environment, array_flip( array( 'WordPress', 'PHP', 'Database' ) ) );
$environment_details = array_diff_key( $environment, $environment_summary );
$booster             = is_array( $troubleshooting['booster'] ?? null ) ? $troubleshooting['booster'] : array();
$core_self_update    = isset( $core_self_update ) && is_array( $core_self_update )
	? $core_self_update
	: ( is_array( $troubleshooting['core_self_update'] ?? null ) ? $troubleshooting['core_self_update'] : array() );
$storage             = is_array( $troubleshooting['storage'] ?? null ) ? $troubleshooting['storage'] : array();
$storage_statuses    = array(
	'healthy'     => array( __( 'Healthy', 'ran-booster' ), 'stable', 0 ),
	'configured'  => array( __( 'Path configured', 'ran-booster' ), 'none', 1 ),
	'actionable'  => array( __( 'Needs attention', 'ran-booster' ), 'medium', 2 ),
	'unknown'     => array( __( 'Not checked', 'ran-booster' ), 'none', 1 ),
	'unavailable' => array( __( 'Unavailable', 'ran-booster' ), 'high', 3 ),
);
$storage_state       = is_string( $storage['state'] ?? null ) && isset( $storage_statuses[ $storage['state'] ] ) ? $storage['state'] : 'unknown';
$storage_reason_code = is_string( $storage['reason_code'] ?? null ) ? $storage['reason_code'] : '';
$storage_status      = $storage_statuses[ $storage_state ];
$storage_labels      = array(
	'configuration'       => __( 'Configuration constant', 'ran-booster' ),
	'path_source'         => __( 'Path selection', 'ran-booster' ),
	'configured_location' => __( 'Storage directory', 'ran-booster' ),
	'storage_file'        => __( 'Storage file', 'ran-booster' ),
);
$components          = is_array( $troubleshooting['components'] ?? null ) ? $troubleshooting['components'] : array();
$database_status     = is_array( $troubleshooting['database'] ?? null ) ? $troubleshooting['database'] : null;
$package_inventory   = is_array( $troubleshooting['package_inventory'] ?? null ) ? $troubleshooting['package_inventory'] : null;
$admin_base          = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
$wp_plugins_url      = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
$can_manage_options  = current_user_can( 'manage_options' );
$can_manage_plugins  = is_multisite() ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
$diagnostics_url     = $admin_base . '?page=ran-booster&tab=troubleshooting&panel=diagnostics';
$logging_url         = $admin_base . '?page=ran-booster&tab=troubleshooting&panel=logging';
$storage_docs_url    = $admin_base . '?page=ran-booster&tab=documentation#ran-booster-credential-storage';
$requirements_url    = $admin_base . '?page=ran-booster&tab=documentation#ran-booster-requirements';
$plugins_list_url    = $admin_base . '?page=ran-booster-plugins';
$themes_list_url     = $admin_base . '?page=ran-booster-themes';
?>
<section id="ran-booster-installation-details" aria-labelledby="ran-booster-installation-heading">
<div class="ran-booster-troubleshooting__panel-header">
	<h3 id="ran-booster-installation-heading" class="ran-booster-section__title ran-booster-section__title--ruled"><?php esc_html_e( 'Installation', 'ran-booster' ); ?></h3>
</div>
<?php
$render_installation_entry = static function ( string $title_html, string $description_html, string $badge_html, string $body_html, string $id = '', bool $open = false ): void {
	$shared = array(
		'heading_tag'      => 'h4',
		'description_html' => $description_html,
		'id'               => $id,
		'classes'          => array( 'ran-booster-troubleshooting__installation-entry' ),
	);
	if ( '' === trim( $body_html ) ) {
		echo \RAN\Admin\Component\AdminDisclosure::static_card( $title_html, $shared + array( 'badge_html' => $badge_html ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static_card() escapes owned attributes and slots are escaped by callers.
		return;
	}
	\RAN\Admin\Component\AdminDisclosure::print_card(
		'installation-section',
		$title_html,
		$body_html,
		$shared + array(
			'meta_html'    => $badge_html,
			'open'         => $open,
			'body_classes' => array( 'ran-booster-troubleshooting__disclosure-body' ),
		)
	);
};

// 1. Environment.
ob_start();
if ( array() === $environment ) {
	esc_html_e( 'Environment information is unavailable.', 'ran-booster' );
} else {
	$environment_separator = '';
	foreach ( $environment_summary as $label => $value ) {
		echo esc_html( $environment_separator ) . esc_html( $label ) . ' <code>' . esc_html( $value ) . '</code>';
		$environment_separator = ' · ';
	}
}
$entry_description = (string) ob_get_clean();
ob_start();
if ( array() !== $environment_details ) {
	?>
		<dl class="ran-booster-troubleshooting__fields-list">
		<?php foreach ( $environment_details as $label => $value ) { ?>
			<div><dt><?php echo esc_html( $label ); ?></dt><dd><code><?php echo esc_html( $value ); ?></code></dd></div><?php } ?>
		</dl>
	<?php
}
$render_installation_entry( esc_html__( 'Environment', 'ran-booster' ), $entry_description, '', (string) ob_get_clean(), 'ran-booster-installation-environment', false );

// 2. Booster (version, API versions, runtime mode, and folded Core updates).
$self_update_mode    = $core_self_update['effective_mode'] ?? null;
$self_update_reason  = $core_self_update['reason'] ?? 'release_marker_missing_or_invalid';
$updater_state       = $core_self_update['updater_state'] ?? null;
$self_update_message = match ( true ) {
	array() === $core_self_update                    => __( 'Core updates status is unavailable.', 'ran-booster' ),
	'configuration_disabled' === $self_update_reason => __( 'Turned off programmatically in site configuration.', 'ran-booster' ),
	'preference_disabled' === $self_update_reason    => __( 'Core updates are turned off in Settings.', 'ran-booster' ),
	'enabled' === $self_update_mode && in_array( $updater_state, array( 'unavailable', 'blocked' ), true ) => __( 'Booster could not check for Core updates. The installed version will keep working, and Booster will retry automatically.', 'ran-booster' ),
	'enabled' === $self_update_mode                  => __( 'Booster can check for Core updates. Installing an update remains a manual action.', 'ran-booster' ),
	'configuration_invalid' === $self_update_reason  => __( 'Core updates are off because this installation has an invalid Core updates configuration. Booster will not check for or replace itself.', 'ran-booster' ),
	'disabled' === $self_update_mode                 => __( 'Core updates are off for this source installation. Booster will not check for or replace itself.', 'ran-booster' ),
	default                                          => __( 'Core updates status is unavailable.', 'ran-booster' ),
};
$self_update_label = match ( $self_update_mode ) {
	'enabled' => __( 'Checks enabled', 'ran-booster' ),
	'disabled' => __( 'Checks disabled', 'ran-booster' ),
	default => __( 'Status unavailable', 'ran-booster' ),
};
$core_fields       = is_array( $installation[ __( 'Core updates', 'ran-booster' ) ] ?? null )
	? $installation[ __( 'Core updates', 'ran-booster' ) ]
	: array();
$installed_version = is_string( $core_self_update['installed_version'] ?? null ) && '' !== $core_self_update['installed_version']
	? $core_self_update['installed_version']
	: ( is_string( $core_fields[ __( 'Installed version', 'ran-booster' ) ] ?? null ) ? $core_fields[ __( 'Installed version', 'ran-booster' ) ] : '' );
$booster_rows      = array();
if ( '' !== $installed_version ) {
	$booster_rows[ __( 'Installed version', 'ran-booster' ) ] = $installed_version;
}
$booster_key_labels = array(
	'RAN_BOOSTER_RUNTIME_MODE'                  => __( 'Runtime mode', 'ran-booster' ),
	'RAN_BOOSTER_PROVIDER_API_VERSION'          => __( 'Provider API', 'ran-booster' ),
	'RAN_BOOSTER_ADDON_API_VERSION'             => __( 'Add-on API', 'ran-booster' ),
	'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => __( 'Admin Interaction API', 'ran-booster' ),
	'RAN_BOOSTER_PORTABILITY_API_VERSION'       => __( 'Portability API', 'ran-booster' ),
);
foreach ( $booster_key_labels as $booster_key => $booster_label ) {
	$booster_value = $booster[ $booster_key ] ?? null;
	if ( is_string( $booster_value ) && '' !== $booster_value ) {
		$booster_rows[ $booster_label ] = $booster_value;
	}
}
$core_update_fields = $core_fields;
unset( $core_update_fields[ __( 'Installed version', 'ran-booster' ) ] );
$has_known_version = '' !== $installed_version
	&& ! in_array( $installed_version, array( 'Unknown', 'Unavailable', __( 'Unknown', 'ran-booster' ), __( 'Unavailable', 'ran-booster' ) ), true );
$entry_description = $has_known_version
	? esc_html__( 'Version', 'ran-booster' ) . ' <code>' . esc_html( $installed_version ) . '</code> · ' . esc_html( $self_update_message )
	: esc_html( $self_update_message );
ob_start();
if ( array() !== $booster_rows ) {
	?>
	<dl class="ran-booster-troubleshooting__fields-list">
	<?php foreach ( $booster_rows as $field_label => $field_value ) { ?>
		<div><dt><?php echo esc_html( $field_label ); ?></dt><dd><code><?php echo esc_html( $field_value ); ?></code></dd></div><?php } ?>
	</dl>
	<?php
}
if ( array() !== $core_update_fields || 'preference_disabled' === $self_update_reason ) {
	$self_update_message_html = 'preference_disabled' === $self_update_reason
		? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
			/* translators: 1: opening link tag to Settings, or nothing; 2: closing link tag, or nothing. */
			__( 'Core updates are turned off in %1$sSettings%2$s.', 'ran-booster' ),
			current_user_can( 'manage_options' ) ? $admin_base . '?page=ran-booster-settings#ran-booster-general-self_update_discovery' : null,
			true,
			false
		)
		: esc_html( $self_update_message );
	?>
	<div class="ran-booster-troubleshooting__subsection">
		<div class="ran-booster-troubleshooting__subsection-header">
			<h5 class="ran-booster-troubleshooting__subsection-title"><?php esc_html_e( 'Core updates', 'ran-booster' ); ?></h5>
		</div>
		<p><?php echo wp_kses( $self_update_message_html, array( 'a' => array( 'href' => true ) ) ); ?></p>
		<?php if ( array() !== $core_update_fields ) { ?>
		<dl class="ran-booster-troubleshooting__fields-list">
			<?php foreach ( $core_update_fields as $field_label => $field_value ) { ?>
			<div><dt><?php echo esc_html( $field_label ); ?></dt><dd><code><?php echo esc_html( $field_value ); ?></code></dd></div><?php } ?>
		</dl>
		<?php } ?>
	</div>
	<?php
}
$render_installation_entry(
	esc_html__( 'Booster', 'ran-booster' ),
	$entry_description,
	\RAN\Admin\Component\StatusBadge::for_intent( (string) $self_update_label, 'enabled' === $self_update_mode ? 'stable' : 'none' ),
	(string) ob_get_clean(),
	'ran-booster-installation-booster',
	false
);

// 3. Secure storage & database (unified credential storage + database storage with worst-case rollup).
$storage_message          = is_string( $storage['message'] ?? null ) && '' !== $storage['message']
	? $storage['message']
	: __( 'Storage status is unavailable.', 'ran-booster' );
$database_state           = null !== $database_status && is_string( $database_status['state'] ?? null ) ? $database_status['state'] : 'unknown';
$database_badges          = array(
	'ready'              => array( __( 'Ready', 'ran-booster' ), 'stable', 0 ),
	'unsupported'        => array( __( 'Paused', 'ran-booster' ), 'high', 3 ),
	'schema_unavailable' => array( __( 'Paused', 'ran-booster' ), 'high', 3 ),
);
$database_badge           = $database_badges[ $database_state ] ?? array( __( 'Unknown', 'ran-booster' ), 'none', 1 );
$database_message         = null !== $database_status && is_string( $database_status['message'] ?? null ) && '' !== $database_status['message']
	? $database_status['message']
	: __( 'Database storage status is unavailable.', 'ran-booster' );
$database_steps           = null !== $database_status && is_array( $database_status['steps'] ?? null ) ? $database_status['steps'] : array();
$storage_needs_attention  = $storage_status[2] >= 2;
$database_needs_attention = null !== $database_status && 'ready' !== $database_state;
list( $unified_storage_badge, $unified_storage_summary ) = match ( true ) {
	null === $database_status               => array( array( $storage_status[0], $storage_status[1] ), $storage_message ),
	$database_badge[2] > $storage_status[2] => array( array( $database_badge[0], $database_badge[1] ), $database_message ),
	$storage_status[2] > $database_badge[2] => array( array( $storage_status[0], $storage_status[1] ), $storage_message ),
	$storage_status[2] >= 3                 => array( array( __( 'Needs attention', 'ran-booster' ), 'high' ), $storage_message . ' ' . $database_message ),
	default                                 => array( array( $storage_status[0], $storage_status[1] ), $storage_message . ' ' . $database_message ),
};
$entry_description = esc_html( $unified_storage_summary );
ob_start();
?>
	<div id="ran-booster-installation-credential-storage" class="ran-booster-troubleshooting__subsection">
		<div class="ran-booster-troubleshooting__subsection-header">
			<h5 class="ran-booster-troubleshooting__subsection-title"><?php esc_html_e( 'Credential storage', 'ran-booster' ); ?></h5>
			<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $storage_status[0], (string) $storage_status[1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
		</div>
		<?php if ( null !== $database_status ) { ?>
			<p><?php echo esc_html( $storage_message ); ?></p>
		<?php } ?>
		<?php
		$storage_location_kind  = $storage['location_kind'] ?? ( $troubleshooting['storage_location_kind'] ?? null );
		$storage_location_label = \RAN\Troubleshooting\InstallationFacts::storage_location_kind_label(
			is_string( $storage_location_kind ) ? $storage_location_kind : null,
			true
		);
		?>
		<?php if ( null !== $storage_location_label || ( ! empty( $storage['details'] ) && is_array( $storage['details'] ) ) ) { ?>
		<dl class="ran-booster-onboarding__storage-facts">
			<?php if ( null !== $storage_location_label ) { ?>
				<div class="ran-booster-onboarding__storage-fact--inline"><dt><?php esc_html_e( 'Storage location', 'ran-booster' ); ?></dt><dd><code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $storage_location_label ); ?></code></dd></div>
			<?php } ?>
			<?php
			if ( ! empty( $storage['details'] ) && is_array( $storage['details'] ) ) {
				$source_labels = array(
					'automatic' => __( 'Booster default', 'ran-booster' ),
					'manual'    => __( 'Configured path', 'ran-booster' ),
					'unknown'   => __( 'Unknown', 'ran-booster' ),
				);
				foreach ( $storage_labels as $key => $label ) {
					$value = $storage['details'][ $key ] ?? null;
					if ( 'path_source' === $key ) {
						$value = $source_labels[ $value ?? '' ] ?? null;
					}
					if ( ! is_string( $value ) || '' === $value ) {
						continue;
					}
					?>
				<div<?php echo in_array( $key, array( 'configured_location', 'storage_file' ), true ) ? '' : ' class="ran-booster-onboarding__storage-fact--inline"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?>><dt><?php echo esc_html( $label ); ?></dt><dd><?php if ( in_array( $key, array( 'configured_location', 'storage_file' ), true ) ) { ?>
						<?php
						$copy_value = $value;
						$copy_label = 'configured_location' === $key ? __( 'Copy storage directory', 'ran-booster' ) : __( 'Copy storage file', 'ran-booster' );
						include __DIR__ . '/copy-displayed-value.php';
						?>
				<?php } else { ?>
					<code class="ran-booster-onboarding__storage-inline"><?php echo esc_html( $value ); ?></code>
				<?php } ?></dd></div>
					<?php
				}
			}
			?>
		</dl>
		<?php } ?>
		<?php if ( empty( $storage['details'] ) || ! is_array( $storage['details'] ) ) { ?>
			<p><?php esc_html_e( 'Storage details are unavailable for this request.', 'ran-booster' ); ?></p>
		<?php } ?>
		<?php if ( 'unavailable' === $storage_state && 'storage_status_unavailable' === $storage_reason_code ) { ?>
			<p>
				<?php
				$storage_unavailable_next_step = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
					/* translators: 1: opening link tag to Troubleshooting -> Logging, or nothing; 2: closing link tag, or nothing. */
					__( 'Turn on %1$slogging%2$s, then reload this page to record why. Also check that the web server can read the folder set in RAN_BOOSTER_ENCRYPTED_SECRETS_DIR in wp-config.php.', 'ran-booster' ),
					$can_manage_options ? $logging_url : null,
					true,
					false
				);
				$storage_unavailable_next_step = str_replace(
					array( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'wp-config.php' ),
					array( '<code>RAN_BOOSTER_ENCRYPTED_SECRETS_DIR</code>', '<code>wp-config.php</code>' ),
					$storage_unavailable_next_step
				);
				echo wp_kses(
					$storage_unavailable_next_step,
					array(
						'a'    => array( 'href' => true ),
						'code' => array(),
					)
				);
				?>
			</p>
			<?php if ( $can_manage_options ) { ?>
				<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $storage_docs_url ); ?>"><?php esc_html_e( 'Read credential storage documentation', 'ran-booster' ); ?></a></p>
			<?php } ?>
		<?php } elseif ( 'unavailable' === $storage_state ) { ?>
			<?php if ( $can_manage_options ) { ?>
				<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $storage_docs_url ); ?>"><?php esc_html_e( 'Read credential storage documentation', 'ran-booster' ); ?></a></p>
			<?php } ?>
		<?php } elseif ( 'unknown' === $storage_state ) { ?>
			<p><?php esc_html_e( 'Booster checks credential storage only for people who can manage plugins, and your account can\'t.', 'ran-booster' ); ?></p>
			<?php if ( $can_manage_options ) { ?>
				<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $storage_docs_url ); ?>"><?php esc_html_e( 'Read credential storage documentation', 'ran-booster' ); ?></a></p>
			<?php } ?>
		<?php } elseif ( $can_manage_options ) { ?>
			<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $admin_base . '?page=ran-booster-settings#ran-booster-storage' ); ?>"><?php esc_html_e( 'Open secure credential storage settings', 'ran-booster' ); ?></a></p>
		<?php } ?>
	</div>
	<?php if ( null !== $database_status ) { ?>
	<div id="ran-booster-installation-database" class="ran-booster-troubleshooting__subsection">
		<div class="ran-booster-troubleshooting__subsection-header">
			<h5 class="ran-booster-troubleshooting__subsection-title"><?php esc_html_e( 'Database storage', 'ran-booster' ); ?></h5>
			<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $database_badge[0], (string) $database_badge[1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
		</div>
		<p><?php echo esc_html( $database_message ); ?></p>
		<dl class="ran-booster-troubleshooting__fields-list">
			<div><dt><?php esc_html_e( 'Database version', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( is_string( $environment['Database'] ?? null ) ? $environment['Database'] : __( 'Unknown', 'ran-booster' ) ); ?></code></dd></div>
			<div><dt><?php esc_html_e( 'Installed schema', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( is_string( $database_status['schema_version'] ?? null ) ? $database_status['schema_version'] : __( 'Unavailable', 'ran-booster' ) ); ?></code></dd></div>
			<div><dt><?php esc_html_e( 'Expected schema', 'ran-booster' ); ?></dt><dd><code><?php echo esc_html( is_string( $database_status['expected_schema_version'] ?? null ) ? $database_status['expected_schema_version'] : __( 'Unavailable', 'ran-booster' ) ); ?></code></dd></div>
		</dl>
		<?php if ( array() !== $database_steps ) { ?>
			<p><strong><?php esc_html_e( 'Steps to fix:', 'ran-booster' ); ?></strong></p>
			<ol>
				<?php foreach ( $database_steps as $database_step ) { ?>
					<?php if ( is_string( $database_step ) && '' !== $database_step ) { ?>
						<li><?php echo esc_html( $database_step ); ?></li>
					<?php } ?>
				<?php } ?>
			</ol>
		<?php } ?>
		<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $diagnostics_url ); ?>"><?php esc_html_e( 'Open Diagnostics', 'ran-booster' ); ?></a> · <a href="<?php echo esc_url( $requirements_url ); ?>"><?php esc_html_e( 'Read database requirements', 'ran-booster' ); ?></a></p>
	</div>
	<?php } ?>
<?php
$render_installation_entry(
	esc_html__( 'Secure storage & database', 'ran-booster' ),
	$entry_description,
	\RAN\Admin\Component\StatusBadge::for_intent( (string) $unified_storage_badge[0], (string) $unified_storage_badge[1] ),
	(string) ob_get_clean(),
	'ran-booster-installation-storage',
	$storage_needs_attention || $database_needs_attention || 'unknown' === $storage_state
);

// 4. Managed Plugins & Themes.
if ( null !== $package_inventory ) {
	$inventory_state   = is_string( $package_inventory['state'] ?? null ) ? $package_inventory['state'] : 'unavailable';
	$inventory_badges  = array(
		'ready'       => array( __( 'Available', 'ran-booster' ), 'stable' ),
		'incomplete'  => array( __( 'Incomplete', 'ran-booster' ), 'high' ),
		'unavailable' => array( __( 'Needs attention', 'ran-booster' ), 'high' ),
	);
	$inventory_badge   = $inventory_badges[ $inventory_state ] ?? $inventory_badges['unavailable'];
	$inventory_steps   = is_array( $package_inventory['steps'] ?? null ) ? $package_inventory['steps'] : array();
	$entry_description = esc_html( is_string( $package_inventory['message'] ?? null ) ? $package_inventory['message'] : __( 'Managed Plugins & Themes status is unavailable.', 'ran-booster' ) );
	ob_start();
	?>
	<?php if ( array() !== $inventory_steps ) { ?>
		<p><strong><?php esc_html_e( 'Steps to fix:', 'ran-booster' ); ?></strong></p>
		<ol>
			<?php foreach ( $inventory_steps as $inventory_step ) { ?>
				<?php if ( is_string( $inventory_step ) && '' !== $inventory_step ) { ?>
					<li><?php echo esc_html( $inventory_step ); ?></li>
				<?php } ?>
			<?php } ?>
		</ol>
	<?php } else { ?>
		<p><?php esc_html_e( 'If Overview reports incomplete package records, open Managed plugins and Managed themes to inspect any saved record with invalid settings.', 'ran-booster' ); ?></p>
	<?php } ?>
	<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $plugins_list_url ); ?>"><?php esc_html_e( 'Managed plugins', 'ran-booster' ); ?></a> · <a href="<?php echo esc_url( $themes_list_url ); ?>"><?php esc_html_e( 'Managed themes', 'ran-booster' ); ?></a> · <a href="<?php echo esc_url( $diagnostics_url ); ?>"><?php esc_html_e( 'Open Diagnostics', 'ran-booster' ); ?></a></p>
	<?php
	$render_installation_entry(
		esc_html__( 'Managed Plugins & Themes', 'ran-booster' ),
		$entry_description,
		\RAN\Admin\Component\StatusBadge::for_intent( (string) $inventory_badge[0], (string) $inventory_badge[1] ),
		(string) ob_get_clean(),
		'ran-booster-installation-package-inventory',
		'ready' !== $inventory_state
	);
}
?>
</section>
<section aria-labelledby="ran-booster-components-heading">
<h3 id="ran-booster-components-heading" class="ran-booster-section__title ran-booster-section__title--ruled"><?php esc_html_e( 'Providers and extensions', 'ran-booster' ); ?></h3>
<?php if ( ! empty( $troubleshooting['components_truncated'] ) ) { ?>
<p><?php esc_html_e( 'Only the first 32 components are shown. Additional components are omitted.', 'ran-booster' ); ?></p>
	<?php
}
if ( array() === $components ) {
	?>
<p><?php esc_html_e( 'Provider and extension information is unavailable.', 'ran-booster' ); ?></p>
	<?php
}
$basic_labels = array( 'Installed', 'Active', 'Version', 'Admission', 'Selection', 'Availability', 'Supplier' );
foreach ( $components as $component ) {
	$component_name         = $component['Name'] ?? __( 'Unknown', 'ran-booster' );
	$technical_fields       = array_diff_key( $component, array_flip( array_merge( $basic_labels, array( 'Name', 'Capabilities', 'Plugin Name' ) ) ) );
	$has_capabilities       = is_string( $component['Capabilities'] ?? null ) && '' !== $component['Capabilities'];
	$is_github              = ( $component['Provider'] ?? '' ) === 'gh';
	$is_bundled_github      = $is_github && 'Add-on' !== ( $component['Supplier'] ?? null );
	$is_installed_extension = 'Yes' === ( $component['Installed'] ?? null ) && ! $is_bundled_github;
	$installed_plugin_name  = is_string( $component['Plugin Name'] ?? null ) && '' !== trim( $component['Plugin Name'] )
		? trim( $component['Plugin Name'] )
		: $component_name;
	$extension_plugins_url  = $is_installed_extension && $can_manage_plugins
		? add_query_arg( 's', rawurlencode( $installed_plugin_name ), $wp_plugins_url )
		: null;
	$active                 = $component['Active'] ?? null;
	$is_unavailable         = 'Unavailable' === ( $component['Availability'] ?? null );
	$component_status       = match ( true ) {
		$is_unavailable                                                                                => __( 'Unavailable', 'ran-booster' ),
		'No' === $active                                                                               => __( 'Inactive', 'ran-booster' ),
		'Yes' === $active || ( isset( $component['Provider'] ) && 'Admitted' === ( $component['Admission'] ?? null ) ) => __( 'Active', 'ran-booster' ),
		default                                                                                        => __( 'Unknown', 'ran-booster' ),
	};
	$badge_intent = match ( true ) {
		$is_unavailable                                     => 'high',
		__( 'Active', 'ran-booster' ) === $component_status => 'stable',
		default                                             => 'none',
	};
	$version = $component['Version'] ?? null;
	$source  = null;
	if ( $is_github && is_string( $troubleshooting['github_supplier'] ?? null ) ) {
		$source = $troubleshooting['github_supplier'];
	} elseif ( ! isset( $component['Provider'] ) && 'Yes' === ( $component['Installed'] ?? null ) ) {
		$source = __( 'Installed extension', 'ran-booster' );
	} elseif ( isset( $component['Provider'] ) && 'Yes' === $active && isset( $component['Name'] ) ) {
		$source = sprintf( /* translators: %s: selected provider plugin name. */ __( 'Provider extension: %s', 'ran-booster' ), $component['Name'] );
	} elseif ( $is_github ) {
		$source = __( 'Included with Booster', 'ran-booster' );
	}
	$recovery_steps = array();
	if ( $is_unavailable ) {
		$supplier_label = is_string( $component['Supplier'] ?? null ) ? $component['Supplier'] : '';
		$recovery_steps = match ( $supplier_label ) {
			'More than one add-on' => array(
				__( 'Deactivate conflicting GitHub provider add-ons in WordPress Plugins so only one provider supplies GitHub.', 'ran-booster' ),
				__( 'Reload Troubleshooting to confirm GitHub reports Active.', 'ran-booster' ),
				__( 'Open Diagnostics in Troubleshooting and run a check to verify GitHub connectivity.', 'ran-booster' ),
			),
			'Add-on failed to load' => array(
				__( 'Check the active GitHub provider add-on in WordPress Plugins for compatibility errors or deactivation notices.', 'ran-booster' ),
				__( 'Deactivate or update the failing add-on to restore Booster’s bundled GitHub provider or a compatible replacement.', 'ran-booster' ),
				__( 'Reload Troubleshooting and run Diagnostics to confirm GitHub is Active.', 'ran-booster' ),
			),
			'Included module failed to load' => array(
				__( 'Verify Booster’s installed plugin files are intact or reinstall a verified Booster release archive.', 'ran-booster' ),
				__( 'Check PHP error logs or WordPress Site Health for startup errors affecting Booster.', 'ran-booster' ),
				__( 'Reload Troubleshooting and run Diagnostics to confirm GitHub is Active.', 'ran-booster' ),
			),
			default => array(
				__( 'Check the provider plugin in WordPress Plugins to confirm it is installed, active, and compatible with this Booster Provider API version.', 'ran-booster' ),
				__( 'Reload Troubleshooting to confirm the provider reports Active.', 'ran-booster' ),
				__( 'Open Diagnostics in Troubleshooting and run a check to verify provider readiness.', 'ran-booster' ),
			),
		};
	}
	// The dot is decorative, so the heading is announced as the name and version.
	$version_markup = is_string( $version ) && '' !== $version
		? ' <span class="ran-booster-troubleshooting__version-separator" aria-hidden="true">•</span> <code class="ran-booster-troubleshooting__version">' . esc_html( $version ) . '</code>'
		: '';
	ob_start();
	if ( array() !== $recovery_steps ) {
		$recovery_links = array_filter(
			array(
				$can_manage_plugins ? '<a href="' . esc_url( $wp_plugins_url ) . '">' . esc_html__( 'Open WordPress Plugins', 'ran-booster' ) . '</a>' : '',
				$can_manage_options ? '<a href="' . esc_url( $diagnostics_url ) . '">' . esc_html__( 'Open Diagnostics', 'ran-booster' ) . '</a>' : '',
			)
		);
		?>
	<p><strong><?php esc_html_e( 'Steps to fix:', 'ran-booster' ); ?></strong></p>
	<ol>
		<?php foreach ( $recovery_steps as $recovery_step ) { ?>
			<li><?php echo esc_html( $recovery_step ); ?></li>
		<?php } ?>
	</ol>
		<?php if ( array() !== $recovery_links ) { ?>
	<p class="ran-booster-standalone-link-row"><?php echo wp_kses( implode( ' · ', $recovery_links ), array( 'a' => array( 'href' => true ) ) ); ?></p>
		<?php } ?>
		<?php
	}
	if ( array() !== $technical_fields || $has_capabilities ) {
		?>
<dl class="ran-booster-troubleshooting__fields-list">
		<?php
		foreach ( $technical_fields as $label => $value ) {
			?>
		<div><dt><?php echo esc_html( 'Implementation' === $label ? __( 'Implementation fingerprint', 'ran-booster' ) : $label ); ?></dt><dd><code><?php echo esc_html( $value ); ?></code></dd></div>
		<?php } ?>
		<?php if ( $has_capabilities ) { ?>
		<div><dt><?php esc_html_e( 'Implemented capabilities', 'ran-booster' ); ?></dt><dd>
			<?php
			foreach ( explode( ', ', $component['Capabilities'] ) as $index => $capability ) {
				echo 0 === $index ? '' : ', ';
				echo '<code>' . esc_html( $capability ) . '</code>';
			}
			?>
		</dd></div>
	<?php } ?>
</dl>
		<?php
	}
	if ( 'Yes' === $active && ! $is_unavailable && null !== $extension_plugins_url ) {
		?>
<p class="ran-booster-standalone-link-row"><a href="<?php echo esc_url( $extension_plugins_url ); ?>"><?php esc_html_e( 'Manage plugin', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $component_name ); ?></span></a></p>
		<?php
	}
	$entry_body        = (string) ob_get_clean();
	$is_inactive_entry = $is_installed_extension && 'No' === $active && '' === trim( $entry_body );
	$entry_description = match ( true ) {
		$is_inactive_entry && null !== $extension_plugins_url => sprintf(
			/* translators: 1: opening link tag to WordPress Plugins; 2: closing link tag with screen-reader extension name. */
			esc_html__( 'Installed extension · Activate in %1$sPlugins%2$s to view details.', 'ran-booster' ),
			'<a href="' . esc_url( $extension_plugins_url ) . '">',
			'<span class="screen-reader-text">: ' . esc_html( $component_name ) . '</span></a>'
		),
		$is_inactive_entry                                    => esc_html__( 'Installed extension · Details appear once activated.', 'ran-booster' ),
		null !== $source || isset( $component['Provider'] )   => esc_html( $source ?? __( 'Provider source unknown', 'ran-booster' ) ),
		default                                               => '',
	};
	$render_installation_entry(
		esc_html( $component_name ) . $version_markup,
		$entry_description,
		\RAN\Admin\Component\StatusBadge::for_intent( (string) $component_status, $badge_intent ),
		$entry_body,
		$is_github ? 'ran-booster-github-provider-diagnostics' : '',
		$is_unavailable
	);
}
?>
</section>
