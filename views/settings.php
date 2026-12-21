<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.

/**
 * Settings screen framing secure credential storage and general preferences cards.
 *
 * @var array<string, mixed>|null $secrets_storage
 * @var string $credential_storage_documentation_url
 * @var array<string,array{value:bool|int,source:string,locked:bool,error:?string}> $general_settings
 * @var string $general_token
 * @var ?string $general_feedback
 * @var array<string,string> $general_errors
 * @var array<string,string> $general_attempted
 * @var array{hidden:bool,eligible:bool,reason:string} $github_visibility
 * @var array<string,mixed> $core_update_status
 * @var bool $check_available
 * @var ?string $native_update_url
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

?>
<section class="ran-booster-page-shell ran-booster-settings" aria-labelledby="ran-booster-settings-heading">
	<header class="ran-booster-page-shell__header ran-booster-identity-header">
		<?php \RAN\Admin\Component\AdminIcon::print_identity_mark( 'gear' ); ?>
		<div class="ran-booster-identity-header__title-row">
			<h2 id="ran-booster-settings-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Settings', 'ran-booster' ); ?></h2>
		</div>
		<p class="ran-booster-page-heading__description ran-booster-identity-header__meta"><?php esc_html_e( 'Site-wide Booster preferences and secure credential storage.', 'ran-booster' ); ?></p>
	</header>
		<?php
		if ( null === $secrets_storage ) {
			$settings_installation_url = current_user_can( 'manage_options' )
				? ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster&tab=troubleshooting&panel=installation'
				: '';
			$card_id                   = 'ran-booster-storage';
			$card_modifier             = 'ran-booster-settings__card--storage';
			$card_title                = '<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'lock', 'ran-booster-icon--muted', 16 ) . '<span>' . esc_html__( 'Secure credential storage', 'ran-booster' ) . '</span></span>';
			$card_description          = wp_kses(
				sprintf(
					/* translators: 1: opening link tag to Installation, or nothing; 2: closing link tag, or nothing. */
					esc_html__( '%1$sStorage status%2$s is unavailable. No setup or recovery action has been performed.', 'ran-booster' ),
					'' !== $settings_installation_url ? '<a href="' . esc_url( $settings_installation_url ) . '">' : '',
					'' !== $settings_installation_url ? '</a>' : ''
				),
				array( 'a' => array( 'href' => true ) )
			);
			$card_badge      = '';
			$card_open       = true;
			$card_body       = '';
			$card_body_class = '';
			$card_attributes = array();
			require __DIR__ . '/settings-card.php';
			?>
		<?php } else { ?>
			<?php require __DIR__ . '/settings-storage.php'; ?>
		<?php } ?>
	<?php require __DIR__ . '/settings-general.php'; ?>
</section>
