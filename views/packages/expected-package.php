<?php

/**
 * Inherited from the including package template.
 *
 * @var \RAN\Plugin|\RAN\Theme $package
 */

defined( 'WPINC' ) || die;

foreach ( \RAN\Admin\PackagePagePresenter::expected_package_fields( $package ) as $ran_booster_expected_field => $ran_booster_expected_value ) { ?>
<input type="hidden" name="ran_booster[<?php echo esc_attr( $ran_booster_expected_field ); ?>]" value="<?php echo esc_attr( $ran_booster_expected_value ); ?>">
<?php } ?>
