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
	<?php \RAN\Admin\Component\PageHeader::print( 'gear', __( 'Settings', 'ran-booster' ), 'ran-booster-settings-heading', __( 'Site-wide Booster preferences and secure credential storage.', 'ran-booster' ) ); ?>
		<?php
		if ( null === $secrets_storage ) {
			$settings_installation_url = current_user_can( 'manage_options' )
				? \RAN\Admin\AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=installation' ) . '#ran-booster-installation-storage'
				: null;
			$storage_unavailable_card  = \RAN\Admin\Component\AdminDisclosure::static_card(
				'<span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'lock', 'ran-booster-icon--muted', 16 ) . '<span>' . esc_html__( 'Secure credential storage', 'ran-booster' ) . '</span></span>',
				array(
					'description_html' => wp_kses(
						\RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
							/* translators: 1: opening link tag to Troubleshooting -> Installation, or nothing; 2: closing link tag, or nothing. */
							__( 'Storage status is unavailable. No setup or recovery action has been performed. Check %1$sTroubleshooting → Installation%2$s for storage details and next steps.', 'ran-booster' ),
							$settings_installation_url,
							true,
							false
						),
						array( 'a' => array( 'href' => true ) )
					),
					'id'               => 'ran-booster-storage',
					'classes'          => array( 'ran-booster-settings__card', 'ran-booster-settings__card--storage' ),
				)
			);
			echo $storage_unavailable_card; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static_card() escapes owned attributes and slots are escaped here.
			?>
		<?php } else { ?>
			<?php require __DIR__ . '/settings-storage.php'; ?>
		<?php } ?>
	<?php require __DIR__ . '/settings-general.php'; ?>
</section>
