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

$credential_authority_held   = \RAN\Secrets\CredentialAuthority::held();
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
		<div class="ran-booster-public-lookup-profile__panel">
			<?php
			\RAN\Admin\Component\AdminNotice::print(
				'error',
				'<p data-ran-booster-ui-notice-primary>' . ( null === $public_lookup_profile_error ? '' : esc_html( $public_lookup_profile_error ) ) . '</p>',
				array(
					'id'         => 'ran-booster-public-lookup-profile-error',
					'attributes' => array(
						'data-ran-booster-admin-mutation-error' => true,
						'data-feedback-key' => null === $public_lookup_profile_error ? null : 'public_lookup_profile_error',
						'tabindex'          => '-1',
						'hidden'            => null === $public_lookup_profile_error,
						'role'              => null === $public_lookup_profile_error ? null : 'alert',
					),
				)
			);
			?>
			<?php
			$render_lookup_options = static function () use ( $credential_profiles, $public_lookup_profile ): void {
				?>
				<option value="" <?php selected( '', $public_lookup_profile['configured_id'] ); ?>><?php esc_html_e( 'Anonymous', 'ran-booster' ); ?></option>
				<?php foreach ( $credential_profiles as $profile ) { ?>
					<?php if ( $profile['configured'] ) { ?>
						<option value="<?php echo esc_attr( $profile['id'] ); ?>" <?php selected( $profile['id'], $public_lookup_profile['configured_id'] ); ?>><?php echo esc_html( $profile['label'] . ' (' . $profile['id'] . ')' ); ?></option>
					<?php } ?>
				<?php } ?>
				<?php if ( $public_lookup_profile['stale'] ) { ?>
					<option value="<?php echo esc_attr( $public_lookup_profile['configured_id'] ); ?>"<?php selected( true ); ?>>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: missing saved credential profile identifier. */
								__( 'Missing profile (%s)', 'ran-booster' ),
								$public_lookup_profile['configured_id']
							)
						);
						?>
					</option>
				<?php } ?>
				<?php
			};
			?>
			<div class="ran-booster-public-lookup-profile__layout">
				<?php if ( $credential_authority_held ) { ?>
				<form method="post" action="" class="ran-booster-public-lookup-profile__form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-public-lookup-profile-error" hx-post="" hx-target="#ran-booster-public-lookup-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}'>
					<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\ProviderProfileAdminController::public_lookup_nonce_action( (string) ( $provider['code'] ?? '' ) ) ); ?>
					<input type="hidden" name="ran_booster[action]" value="save-public-lookup-profile">
					<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
					<label class="ran-booster-public-lookup-profile__label" for="ran-booster-public-lookup-profile"><?php esc_html_e( 'Lookup credential', 'ran-booster' ); ?></label>
					<div class="ran-booster-public-lookup-profile__controls">
						<select id="ran-booster-public-lookup-profile" name="ran_booster[profile_id]">
							<?php $render_lookup_options(); ?>
						</select>
						<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Saving…', 'ran-booster' ); ?>"><?php esc_html_e( 'Save', 'ran-booster' ); ?></button>
					</div>
				</form>
				<?php } else { ?>
				<div class="ran-booster-public-lookup-profile__form">
					<label class="ran-booster-public-lookup-profile__label" for="ran-booster-public-lookup-profile"><?php esc_html_e( 'Lookup credential', 'ran-booster' ); ?></label>
					<div class="ran-booster-public-lookup-profile__controls">
						<select id="ran-booster-public-lookup-profile" disabled aria-disabled="true" aria-describedby="ran-booster-public-lookup-authority-note">
							<?php $render_lookup_options(); ?>
						</select>
						<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="ran-booster-public-lookup-authority-note"><?php esc_html_e( 'Save', 'ran-booster' ); ?></button>
					</div>
					<p id="ran-booster-public-lookup-authority-note" class="description"><?php esc_html_e( 'Changing the public repository lookup credential requires permission to activate plugins.', 'ran-booster' ); ?></p>
				</div>
				<?php } ?>
				<div class="ran-booster-public-lookup-profile__guidance">
					<strong><?php esc_html_e( 'Credential guidance', 'ran-booster' ); ?></strong>
					<p><?php esc_html_e( 'Use a dedicated, expiring, least-privilege credential, separate from any that can access private repositories or deployments.', 'ran-booster' ); ?></p>
				</div>
			</div>
			<?php if ( $public_lookup_profile['stale'] ) { ?>
				<?php \RAN\Admin\Component\AdminNotice::print_text( 'warning', __( 'The configured public lookup profile is missing. Choose Anonymous or another saved profile, then save the preference.', 'ran-booster' ) ); ?>
			<?php } ?>
		</div>
	</div>
</div></div></section>
