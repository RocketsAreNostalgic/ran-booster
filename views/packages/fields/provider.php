<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var bool $package_mutation_available
 * @var string $provider_code
 * @var list<array<string, mixed>> $provider_options
 */

defined( 'WPINC' ) || die;

$repository_read_only = isset( $repository_read_only ) && true === $repository_read_only;
$provider_htmx_attrs  = ! $repository_read_only
	? ' hx-post="' . esc_url( wp_make_link_relative( admin_url( 'admin-ajax.php' ) ) ) . '"'
		. ' hx-trigger="change, ran-booster:provider-switch"'
		. ' hx-target="#ran-booster-repository-lookup-status"'
		. ' hx-swap="innerHTML"'
		. ' hx-sync="this:replace"'
		. ' hx-params="none"'
		. ' hx-push-url="false"'
		. ' hx-history="false"'
	: '';

?>
	<div class="ran-booster-settings-field">
		<label for="ran-booster-provider"><?php esc_html_e( 'Git provider', 'ran-booster' ); ?></label>
		<?php // An installed package keeps its Git provider: the select stays visible but locked, and the hidden provider input carries the value. ?>
		<select id="ran-booster-provider" name="ran_booster[provider]"<?php echo $repository_read_only ? ' aria-describedby="ran-booster-repository-fixed-description"' : ' class="ran-booster-provider-input"'; ?><?php echo $provider_htmx_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static HTMX attributes with esc_url() applied to hx-post above. ?> <?php disabled( $repository_read_only || ! $package_mutation_available ); ?>>
			<?php foreach ( $provider_options as $provider_option ) { ?>
				<?php $provider_status = ! $provider_option['available'] ? __( ' — Git provider unavailable', 'ran-booster' ) : ( $provider_option['deploy'] ? '' : __( ' — integration unavailable', 'ran-booster' ) ); ?>
				<option value="<?php echo esc_attr( $provider_option['code'] ); ?>" data-label="<?php echo esc_attr( $provider_option['label'] ); ?>" data-browse="<?php echo $provider_option['browse'] ? '1' : '0'; ?>" data-deploy="<?php echo $provider_option['deploy'] ? '1' : '0'; ?>" data-webhooks="<?php echo $provider_option['webhooks'] ? '1' : '0'; ?>" data-repository-url-base="<?php echo esc_attr( $provider_option['repository_url_base'] ); ?>" <?php selected( $provider_code, $provider_option['code'] ); ?> <?php disabled( ! $provider_option['deploy'] && $provider_code !== $provider_option['code'] ); ?>><?php echo esc_html( $provider_option['label'] . $provider_status ); ?></option>
			<?php } ?>
		</select>
	</div>
