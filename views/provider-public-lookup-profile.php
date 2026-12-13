<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Public lookup fragment inputs from ProviderSettingsPresenter::build().
 * Optional projection and error inputs retain their guarded fallbacks below.
 *
 * @var array<string, mixed> $provider
 * @var list<array<string, mixed>> $credential_profiles
 */

defined( 'ABSPATH' ) || exit;

// This Core-owned region is the only provider-settings fragment returned by
// the initial HTMX mutation contract. It intentionally contains no secret
// material: credential profiles are display-safe metadata supplied by the
// provider settings presenter.

$public_lookup_profile_error = isset( $public_lookup_profile_error ) && is_string( $public_lookup_profile_error )
	? $public_lookup_profile_error
	: null;
$public_lookup_profile       = isset( $public_lookup_profile ) && is_array( $public_lookup_profile )
	? $public_lookup_profile
	: array(
		'configured_id' => '',
		'stale'         => false,
	);
?>
<section id="ran-booster-public-lookup-profile-region" class="ran-booster-provider-section ran-booster-card" data-ran-booster-card="provider" data-ran-booster-admin-mutation-region="public-lookup-profile" aria-labelledby="ran-booster-public-lookup-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
	<header class="ran-booster-provider-section__header">
		<h3 id="ran-booster-public-lookup-heading" class="ran-booster-section__title"><?php esc_html_e( 'Public repository lookup', 'ran-booster' ); ?></h3>
		<p class="ran-booster-section__description"><?php esc_html_e( 'Choose Anonymous, or use a saved credential to reduce rate-limit interruptions.', 'ran-booster' ); ?></p>
	</header>
	<div class="ran-booster-provider-section__body">
		<div class="ran-booster-public-lookup-profile__panel ran-booster-panel">
			<div id="ran-booster-public-lookup-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error tabindex="-1"<?php echo null === $public_lookup_profile_error ? ' hidden' : ' role="alert"'; ?> data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary><?php echo null === $public_lookup_profile_error ? '' : esc_html( $public_lookup_profile_error ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
			<div class="ran-booster-public-lookup-profile__layout">
				<form method="post" action="" class="ran-booster-public-lookup-profile__form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-public-lookup-profile-error" hx-post="" hx-target="#ran-booster-public-lookup-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}'>
					<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\ProviderProfileAdminController::public_lookup_nonce_action( (string) ( $provider['code'] ?? '' ) ) ); ?>
					<input type="hidden" name="ran_booster[action]" value="save-public-lookup-profile">
					<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
					<label class="ran-booster-public-lookup-profile__label" for="ran-booster-public-lookup-profile"><?php esc_html_e( 'Lookup credential', 'ran-booster' ); ?></label>
					<div class="ran-booster-public-lookup-profile__controls">
						<select id="ran-booster-public-lookup-profile" name="ran_booster[profile_id]">
							<option value="" <?php selected( '', $public_lookup_profile['configured_id'] ); ?>><?php esc_html_e( 'Anonymous', 'ran-booster' ); ?></option>
							<?php foreach ( $credential_profiles as $profile ) { ?>
								<?php if ( $profile['configured'] ) { ?>
									<option value="<?php echo esc_attr( $profile['id'] ); ?>" <?php selected( $profile['id'], $public_lookup_profile['configured_id'] ); ?>><?php echo esc_html( $profile['label'] . ' (' . $profile['id'] . ')' ); ?></option>
								<?php } ?>
							<?php } ?>
							<?php if ( $public_lookup_profile['stale'] ) { ?>
								<option value="<?php echo esc_attr( $public_lookup_profile['configured_id'] ); ?>" selected><?php echo esc_html( 'Missing profile (' . $public_lookup_profile['configured_id'] . ')' ); ?></option>
							<?php } ?>
						</select>
						<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"><?php esc_html_e( 'Save', 'ran-booster' ); ?></button>
					</div>
				</form>
				<div class="ran-booster-public-lookup-profile__guidance">
					<strong><?php esc_html_e( 'Credential guidance', 'ran-booster' ); ?></strong>
					<p><?php esc_html_e( 'Use a dedicated, expiring, least-privilege credential, separate from any that can access private repositories or deployments.', 'ran-booster' ); ?></p>
				</div>
			</div>
			<?php if ( $public_lookup_profile['stale'] ) { ?>
				<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'The configured public lookup profile is missing. Choose Anonymous or another saved profile, then save the preference.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
			<?php } ?>
		</div>
	</div>
</div></div></section>
