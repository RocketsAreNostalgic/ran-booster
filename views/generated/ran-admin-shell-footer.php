<?php
/**
 * Optional footer for a RAN admin page.
 *
 * Shows the Rockets Are Nostalgic wordmark, then the plugin's name and version.
 * Expects a local `$ran_admin_shell_footer` array supplied by the consumer.
 *
 * @package RAN_Admin_Shell
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! isset( $ran_admin_shell_footer ) || ! is_array( $ran_admin_shell_footer ) ) {
	return;
}

$ran_admin_shell_footer_name = isset( $ran_admin_shell_footer['name'] ) && is_scalar( $ran_admin_shell_footer['name'] )
	? trim( (string) $ran_admin_shell_footer['name'] )
	: '';

if ( '' === $ran_admin_shell_footer_name ) {
	return;
}

$ran_admin_shell_footer_version = isset( $ran_admin_shell_footer['version'] ) && is_scalar( $ran_admin_shell_footer['version'] )
	? trim( (string) $ran_admin_shell_footer['version'] )
	: '';
?>
<div class="ran-admin-shell-footer">
	<?php // The wordmark is English and its rocket points right, so it stays left to right in every language. ?>
	<a class="ran-admin-shell-footer__brand" href="https://github.com/RocketsAreNostalgic" dir="ltr">
		<span class="ran-admin-shell-footer__wordmark">Rockets Are Nostalgic</span>
		<svg class="ran-admin-shell-footer__rocket" width="52" height="10.5" viewBox="0 0 200 40" aria-hidden="true" focusable="false">
			<g transform="translate(200 0) rotate(90)" fill="currentColor">
				<path d="M19 0H20Q21.300 0 21.300 1.500V19C21.300 21 22.400 21 22.500 23V26C22.700 30 25.900 31 26 35V49C26 52 29.300 72 29.300 76V174.500C29.300 178.500 38.500 182.500 38.500 187.500V189Q38.500 191.500 36 191.500H19Z"/>
				<path d="M19 0H20Q21.300 0 21.300 1.500V19C21.300 21 22.400 21 22.500 23V26C22.700 30 25.900 31 26 35V49C26 52 29.300 72 29.300 76V174.500C29.300 178.500 38.500 182.500 38.500 187.500V189Q38.500 191.500 36 191.500H19Z" transform="translate(40) scale(-1 1)"/>
				<path d="M7.9 190.5H15.1C15.1 194.5 16.7 196.5 16.7 199Q16.7 200 15.7 200H7.3Q6.3 200 6.3 199C6.3 196.5 7.9 194.5 7.9 190.5Z"/>
				<path d="M24.9 190.5H32.1C32.1 194.5 33.7 196.5 33.7 199Q33.7 200 32.7 200H24.3Q23.3 200 23.3 199C23.3 196.5 24.9 194.5 24.9 190.5Z"/>
			</g>
		</svg>
	</a>
	<p class="ran-admin-shell-footer__plugin"><?php echo esc_html( trim( $ran_admin_shell_footer_name . ' ' . $ran_admin_shell_footer_version ) ); ?></p>
</div>
