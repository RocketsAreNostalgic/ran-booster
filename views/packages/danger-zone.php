<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Package edit Danger zone unlink and delete forms inherited from views/packages/edit.php.
 *
 * @var string $identifier_value
 * @var \RAN\Plugin|\RAN\Theme $package
 * @var bool $package_danger_open
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var bool $package_working_copy
 */

defined( 'WPINC' ) || die;

$package_readopt       = true === ( $package_readopt ?? false );
$package_working_copy  = true === ( $package_working_copy ?? false );
$package_danger_open   = true === ( $package_danger_open ?? false ) || $package_readopt;
$package_type_label    = strtolower( $package_view->get_singular_label() );
$unlink_checkbox_id    = 'ran-booster-confirm-unlink-' . $package_view->get_type();
$delete_checkbox_id    = 'ran-booster-confirm-delete-' . $package_view->get_type();
$delete_warning_id     = 'ran-booster-confirm-delete-' . $package_view->get_type() . '-working-copy-warning';
$delete_description_id = 'ran-booster-confirm-delete-' . $package_view->get_type() . '-description';
$delete_describedby    = $package_working_copy ? $delete_warning_id . ' ' . $delete_description_id : $delete_description_id;
$delete_confirm_label  = $package_working_copy
	? sprintf(
		/* translators: %s is plugin or theme. */
		__( 'I understand this will delete this %s Git working copy, its .git directory, and any unpushed local commits.', 'ran-booster' ),
		$package_type_label
	)
	: sprintf(
		/* translators: %s is plugin or theme. */
		__( 'I understand this will remove the %s from this WordPress site.', 'ran-booster' ),
		$package_type_label
	);
$delete_description = 'plugin' === $package_view->get_type()
	? __( 'WordPress will deactivate the plugin and run its package-defined uninstall before deletion. Settings may be permanently removed, while incomplete cleanup may leave incompatible data. This is not a rollback.', 'ran-booster' )
	: __( 'WordPress will delete the inactive theme before Booster unlinks it. Active, parent and depended-on themes are protected. Theme deletion is not a database rollback.', 'ran-booster' );

?>
<div id="ran-booster-danger-zone" data-ran-booster-ui-disclosure="package-danger-zone" data-ran-booster-ui-disclosure-density="prominent" data-ran-booster-ui-disclosure-tone="danger">
<details id="ran-booster-package-danger-zone" class="ran-booster-settings-disclosure ran-booster-package-danger-zone ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure <?php echo $package_danger_open ? 'open' : ''; ?><?php echo $package_readopt ? ' data-ran-booster-force-open' : ''; ?> aria-labelledby="ran-booster-package-danger-zone-heading">
	<summary><span id="ran-booster-package-danger-zone-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h3"><?php esc_html_e( 'Danger zone', 'ran-booster' ); ?></span></summary>
	<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-package-danger-zone__actions ran-booster-disclosure__body">
		<form action="" method="POST" data-ran-booster-confirmed-package-removal data-ran-booster-unlink-form data-ran-booster-package-mutation data-ran-booster-native-submit data-ran-booster-submit-busy>
			<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'unlink' ), $identifier_value ) ); ?>
			<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'unlink' ) ); ?>">
			<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo htmlspecialchars( $identifier_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
			<input type="hidden" name="ran_booster[expected_adoption_token]" value="<?php echo esc_attr( (string) \RAN\AdoptionIdentity::of( $package ) ); ?>">
			<input type="hidden" name="ran_booster[expected_source_revision]" value="<?php echo esc_attr( (string) $package->get_source_revision() ); ?>">
			<?php if ( $package_readopt ) { ?>
				<input type="hidden" name="ran_booster[readopt]" value="1" data-ran-booster-readopt-input>
			<?php } else { ?>
				<input type="hidden" name="ran_booster[readopt]" value="0" data-ran-booster-readopt-input disabled>
			<?php } ?>
			<label for="<?php echo esc_attr( $unlink_checkbox_id ); ?>">
				<input id="<?php echo esc_attr( $unlink_checkbox_id ); ?>" type="checkbox" name="ran_booster[confirm_package_removal]" value="1" required data-ran-booster-package-removal-confirm>
				<?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'I understand Booster will stop managing this %s.', 'ran-booster' ), $package_type_label ) ); ?>
			</label>
			<p class="description"><?php esc_html_e( 'The installed files and WordPress activation state are unchanged.', 'ran-booster' ); ?></p>
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' ) ); ?>" data-ran-booster-package-removal-submit data-ran-booster-busy-label="<?php echo esc_attr( __( 'Stopping…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Stopping management. This can take a few seconds.', 'ran-booster' ) ); ?>">
				<?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Stop managing %s', 'ran-booster' ), $package_type_label ) ); ?>
			</button>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
		</form>

		<form action="" method="POST" data-ran-booster-confirmed-package-removal data-ran-booster-package-mutation data-ran-booster-native-submit data-ran-booster-submit-busy>
			<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'unlink-delete' ), $identifier_value ) ); ?>
			<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'unlink-delete' ) ); ?>">
			<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo htmlspecialchars( $identifier_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
			<input type="hidden" name="ran_booster[expected_adoption_token]" value="<?php echo esc_attr( (string) \RAN\AdoptionIdentity::of( $package ) ); ?>">
			<input type="hidden" name="ran_booster[expected_source_revision]" value="<?php echo esc_attr( (string) $package->get_source_revision() ); ?>">
			<label for="<?php echo esc_attr( $delete_checkbox_id ); ?>">
				<input id="<?php echo esc_attr( $delete_checkbox_id ); ?>" type="checkbox" name="ran_booster[confirm_package_removal]" value="1" required aria-describedby="<?php echo esc_attr( $delete_describedby ); ?>" data-ran-booster-package-removal-confirm>
				<?php echo esc_html( $delete_confirm_label ); ?>
			</label>
			<?php if ( $package_working_copy ) { ?>
				<div class="ran-booster-package-danger-zone__copy">
					<?php
					\RAN\Admin\Component\AdminNotice::print(
						'warning',
						'<p>' . wp_kses(
							sprintf(
								/* translators: 1: package type (plugin or theme), 2: stop managing action label. */
								__( 'This %1$s is a Git working copy. Deleting it permanently removes the <code>.git</code> directory and any unpushed local commits. Use <strong>%2$s</strong> above to keep the files intact.', 'ran-booster' ),
								esc_html( $package_type_label ),
								esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Stop managing %s', 'ran-booster' ), $package_type_label ) )
							),
							array(
								'code'   => array(),
								'strong' => array(),
							)
						) . '</p>',
						array(
							'id'         => $delete_warning_id,
							'classes'    => array( 'ran-booster-package-danger-zone__warning' ),
							'attributes' => array(
								'data-ran-booster-working-copy-delete-warning' => true,
							),
						)
					);
					?>
					<p id="<?php echo esc_attr( $delete_description_id ); ?>" class="description">
						<?php echo esc_html( $delete_description ); ?>
					</p>
				</div>
			<?php } else { ?>
				<p id="<?php echo esc_attr( $delete_description_id ); ?>" class="description">
					<?php echo esc_html( $delete_description ); ?>
				</p>
			<?php } ?>
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>"<?php echo $package_working_copy ? ' aria-describedby="' . esc_attr( $delete_warning_id ) . '"' : ''; ?> data-ran-booster-package-removal-submit data-ran-booster-busy-label="<?php echo esc_attr( __( 'Deleting…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Removing the package. This can take a few seconds.', 'ran-booster' ) ); ?>">
				<?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Stop managing and delete %s', 'ran-booster' ), $package_type_label ) ); ?>
			</button>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
		</form>
	</div>
</details></div>
