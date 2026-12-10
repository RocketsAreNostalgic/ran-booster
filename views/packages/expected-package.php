<?php

/**
 * Inherited from the including package template.
 *
 * @var \RAN\Plugin|\RAN\Theme $package
 */

defined( 'WPINC' ) || die;

foreach ( \RAN\Admin\PackagePagePresenter::expected_package_fields( $package ) as $ran_booster_expected_field => $ran_booster_expected_value ) { ?>
<input type="hidden" name="ran_booster[<?php echo esc_attr( $ran_booster_expected_field ); ?>]" value="<?php echo htmlspecialchars( $ran_booster_expected_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like expected snapshot values such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
<?php } ?>
