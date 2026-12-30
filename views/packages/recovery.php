<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * Recovery screen for managed packages with missing/damaged files or unreadable saved settings.
 *
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var string $recovery_identifier
 * @var string $recovery_name
 * @var 'healthy'|'damaged'|'unregistered'|'blocked'|'unknown' $recovery_state
 * @var string $recovery_reason
 * @var string|null $recovery_blocker
 * @var array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string,installed_digest?:string,folder_absent?:bool}|null $recovery_confirmation
 */
defined( 'WPINC' ) || die;
$recovery_type          = $package_view->get_type();
$recovery_is_plugin     = 'plugin' === $recovery_type;
$recovery_type_icon     = $recovery_is_plugin ? 'blocks' : 'site-frame';
$recovery_unregistered  = 'unregistered' === $recovery_state;
$recovery_actionable    = null !== $recovery_confirmation
	&& ( ( 'damaged' === $recovery_state && is_string( $recovery_confirmation['installed_digest'] ?? null ) ) || $recovery_unregistered );
$recovery_folder_absent = $recovery_unregistered && true === ( $recovery_confirmation['folder_absent'] ?? false );
$recovery_url           = add_query_arg(
	array(
		'page'            => $package_view->get_page_slug(),
		'recovery'        => '1',
		'recovery_target' => rawurlencode( $recovery_identifier ),
	),
	$package_view->get_admin_url()
);
$package_list_url       = add_query_arg( 'page', $package_view->get_page_slug(), $package_view->get_admin_url() );
$package_settings_url   = add_query_arg( 'package', rawurlencode( $recovery_identifier ), $package_list_url );
$troubleshooting_url    = add_query_arg(
	array(
		'page' => 'ran-booster',
		'tab'  => 'troubleshooting',
	),
	$package_view->get_admin_url()
);
$recovery_heading_html  = '' === trim( $recovery_name )
	? ''
	: sprintf(
		'healthy' === $recovery_state
			/* translators: %s is an HTML-escaped <code> element with the plugin or theme name. */
			? esc_html__( 'Management settings are available for %s', 'ran-booster' )
			/* translators: %s is an HTML-escaped <code> element with the plugin or theme name. */
			: esc_html__( 'Booster can’t open settings for %s', 'ran-booster' ),
		'<code>' . esc_html( trim( $recovery_name ) ) . '</code>'
	);
$recovery_badge_html = match ( $recovery_state ) {
	'unregistered' => \RAN\Admin\Component\StatusBadge::for_intent( __( 'Missing or damaged', 'ran-booster' ), 'medium' ),
	'damaged'      => \RAN\Admin\Component\StatusBadge::for_intent( __( 'Settings unreadable', 'ran-booster' ), 'high' ),
	default        => '',
};
$recovery_strapline = match ( true ) {
	$recovery_actionable && $recovery_unregistered => $recovery_is_plugin
		? __( 'WordPress can’t load this plugin, and Booster’s record blocks reinstalling it.', 'ran-booster' )
		: __( 'WordPress can’t load this theme, and Booster’s record blocks reinstalling it.', 'ran-booster' ),
	$recovery_actionable                           => $recovery_is_plugin
		? __( 'Stop managing this plugin to clear its invalid record and connect it again.', 'ran-booster' )
		: __( 'Stop managing this theme to clear its invalid record and connect it again.', 'ran-booster' ),
	default                                        => $recovery_reason,
};
?>
<section class="ran-booster-page-shell ran-booster-package-recovery" data-ran-booster-package-failure-state="<?php echo esc_attr( $recovery_state ); ?>" data-ran-booster-package-identifier="<?php echo esc_attr( $recovery_identifier ); ?>" aria-labelledby="ran-booster-package-recovery-heading">
	<?php \RAN\Admin\Component\PageHeader::print( $recovery_type_icon, __( 'Package management settings unavailable', 'ran-booster' ), 'ran-booster-package-recovery-heading', $recovery_strapline, badges_html: $recovery_badge_html, title_html: $recovery_heading_html ); ?>
	<?php require dirname( __DIR__ ) . '/notices.php'; ?>
	<section class="ran-booster-settings-section ran-booster-card" data-ran-booster-card="package-recovery"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content<?php echo $recovery_actionable ? ' ran-booster-card__content--footed' : ''; ?>">
		<div class="ran-booster-settings-section__body">
		<?php if ( ! $recovery_actionable && '' !== $recovery_identifier ) { ?>
			<p><code><?php echo esc_html( $recovery_identifier ); ?></code></p>
		<?php } ?>
		<?php if ( 'healthy' === $recovery_state ) { ?>
			<p><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary( false, true ) ); ?>" href="<?php echo esc_url( $package_settings_url ); ?>"><?php esc_html_e( 'Open package settings', 'ran-booster' ); ?></a></p>
		<?php } elseif ( $recovery_actionable && null !== $recovery_confirmation ) { ?>
			<?php
			$recovery_installed_digest = is_string( $recovery_confirmation['installed_digest'] ?? null ) ? $recovery_confirmation['installed_digest'] : '';
			$recovery_nonce_action     = $recovery_unregistered
				? \RAN\Admin\PackageAdminController::unregistered_recovery_action( $recovery_type, $recovery_identifier, $recovery_confirmation['adoption_token'], $recovery_confirmation['digest'] )
				: \RAN\Admin\PackageAdminController::recovery_action( $recovery_type, $recovery_identifier, $recovery_confirmation['adoption_token'], $recovery_confirmation['digest'], $recovery_installed_digest );
			$recovery_fields           = $recovery_unregistered ? array( 'adoption_token', 'digest' ) : array( 'adoption_token', 'digest', 'installed_digest' );
			$recovery_detail_term      = $recovery_unregistered ? __( 'On disk', 'ran-booster' ) : __( 'Problem', 'ran-booster' );
			$recovery_detail_text      = ! $recovery_unregistered
				? ( '' !== trim( $recovery_reason )
					? trim( $recovery_reason )
					: __( 'Booster’s saved management settings are invalid and cannot be used for updates.', 'ran-booster' ) )
				: ( $recovery_folder_absent
					? __( 'Folder not found — ready to reinstall once removed.', 'ran-booster' )
					: __( 'Folder still on disk — remove it manually before reinstalling.', 'ran-booster' ) );
			?>
			<dl class="ran-booster-summary-grid">
				<div><dt><?php echo esc_html( $recovery_is_plugin ? __( 'Plugin file', 'ran-booster' ) : __( 'Theme', 'ran-booster' ) ); ?></dt><dd><code><?php echo esc_html( $recovery_identifier ); ?></code></dd></div>
				<div><dt><?php echo esc_html( $recovery_detail_term ); ?></dt><dd><?php echo esc_html( $recovery_detail_text ); ?></dd></div>
				<div><dt><?php esc_html_e( 'What happens', 'ran-booster' ); ?></dt><dd><?php esc_html_e( 'Removes Booster’s record only. Installed files, activation state, credentials, and activity history stay untouched.', 'ran-booster' ); ?></dd></div>
			</dl>
			<form method="post" action="<?php echo esc_url( $recovery_url ); ?>" data-ran-booster-submit-busy>
				<?php \RAN\Admin\Component\NonceField::print( $recovery_nonce_action ); ?>
				<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( 'recover-' . $recovery_type ); ?>">
				<?php if ( $recovery_unregistered ) { ?>
					<input type="hidden" name="ran_booster[recovery_mode]" value="unregistered">
				<?php } ?>
				<input type="hidden" name="ran_booster[identifier]" value="<?php echo htmlspecialchars( $recovery_identifier, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
				<?php foreach ( $recovery_fields as $confirmation_field ) { ?>
					<input type="hidden" name="ran_booster[<?php echo esc_attr( $confirmation_field ); ?>]" value="<?php echo htmlspecialchars( (string) ( $recovery_confirmation[ $confirmation_field ] ?? '' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like recovery confirmation values survive browser attribute round-trip. ?>">
				<?php } ?>
				<div class="ran-booster-card-footer" role="group" aria-label="<?php esc_attr_e( 'Recovery actions', 'ran-booster' ); ?>">
					<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Stopping…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Stopping management. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php esc_html_e( 'Stop managing', 'ran-booster' ); ?></button>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $package_list_url ); ?>"><?php echo esc_html( $recovery_is_plugin ? __( 'Back to Plugins', 'ran-booster' ) : __( 'Back to Themes', 'ran-booster' ) ); ?></a>
					<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				</div>
			</form>
		<?php } else { ?>
			<?php if ( null !== $recovery_blocker ) { ?>
				<p><?php echo esc_html( $recovery_blocker ); ?></p>
			<?php } ?>
			<p><?php esc_html_e( 'No management changes have been made. Booster will not disconnect a package whose management identity or operation state cannot be verified.', 'ran-booster' ); ?></p>
			<p><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $troubleshooting_url ); ?>"><?php esc_html_e( 'Open Troubleshooting', 'ran-booster' ); ?></a></p>
		<?php } ?>
		</div>
	</div></div></section>
</section>
