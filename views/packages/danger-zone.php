<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Package edit Danger zone unlink and delete forms inherited from views/packages/edit.php.
 *
 * Keeps unlinking available while gating deletion on working-copy, file-modification, and
 * WordPress capability checks matching PackageAdminController::manage().
 *
 * @var string $identifier_value
 * @var \RAN\Plugin|\RAN\Theme $package
 * @var bool $package_danger_open
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var bool $package_working_copy
 */

defined( 'WPINC' ) || die;

$package_readopt            = true === ( $package_readopt ?? false );
$package_working_copy       = true === ( $package_working_copy ?? false );
$package_danger_open        = true === ( $package_danger_open ?? false ) || $package_readopt;
$package_type               = $package_view->get_type();
$package_type_label         = strtolower( $package_view->get_singular_label() );
$unlink_checkbox_id         = 'ran-booster-confirm-unlink-' . $package_type;
$delete_checkbox_id         = 'ran-booster-confirm-delete-' . $package_type;
$delete_description_id      = 'ran-booster-confirm-delete-' . $package_type . '-description';
$delete_description         = 'plugin' === $package_type
	? __( 'WordPress will deactivate the plugin and run its package-defined uninstall before deletion. Settings may be permanently removed, while incomplete cleanup may leave incompatible data. This is not a rollback.', 'ran-booster' )
	: __( 'WordPress will delete the inactive theme before Booster stops managing it. Active, parent and depended-on themes are protected. Theme deletion is not a database rollback.', 'ran-booster' );
$package_file_mods_disabled = \RAN\Deployment\PackageMutationGuard::file_mods_disabled();
$delete_capabilities        = 'theme' === $package_type
	? array( 'manage_options', 'update_themes', 'delete_themes' )
	: array( 'manage_options', 'update_plugins', 'delete_plugins', 'activate_plugins' );
$can_delete_package         = true;
foreach ( $delete_capabilities as $delete_capability ) {
	if ( ! current_user_can( $delete_capability ) ) {
		$can_delete_package = false;
		break;
	}
}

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

		<?php if ( $package_working_copy ) { ?>
			<?php
			$working_copy_stop_label     = sprintf( /* translators: %s is plugin or theme. */ __( 'Stop managing %s', 'ran-booster' ), $package_type_label );
			$working_copy_delete_message = 'plugin' === $package_type
				? sprintf(
					/* translators: 1: .git code literal, 2: .svn code literal, 3: .hg code literal, 4: .bzr code literal, 5: stop managing action label. */
					__( 'Booster will not delete a version-controlled working copy (%1$s, %2$s, %3$s, or %4$s) from disk. Use <strong>%5$s</strong> to remove it from Booster management, then delete the folder on disk or from WordPress’s Plugins screen.', 'ran-booster' ),
					'<code>.git</code>',
					'<code>.svn</code>',
					'<code>.hg</code>',
					'<code>.bzr</code>',
					esc_html( $working_copy_stop_label )
				)
				: sprintf(
					/* translators: 1: .git code literal, 2: .svn code literal, 3: .hg code literal, 4: .bzr code literal, 5: stop managing action label. */
					__( 'Booster will not delete a version-controlled working copy (%1$s, %2$s, %3$s, or %4$s) from disk. Use <strong>%5$s</strong> to remove it from Booster management, then delete the folder on disk or from WordPress’s Themes screen.', 'ran-booster' ),
					'<code>.git</code>',
					'<code>.svn</code>',
					'<code>.hg</code>',
					'<code>.bzr</code>',
					esc_html( $working_copy_stop_label )
				);
			\RAN\Admin\Component\AdminNotice::print(
				'warning',
				'<p>' . wp_kses(
					$working_copy_delete_message,
					array(
						'code'   => array(),
						'strong' => array(),
					)
				) . '</p>',
				array(
					'id'         => 'ran-booster-delete-working-copy-notice-' . $package_type,
					'title'      => __( 'Deletion unavailable for working copies', 'ran-booster' ),
					'attributes' => array(
						'data-ran-booster-working-copy-delete-notice' => true,
					),
				)
			);
			?>
		<?php } elseif ( $package_file_mods_disabled ) { ?>
			<?php
			\RAN\Admin\Component\AdminNotice::print_text(
				'info',
				'plugin' === $package_type
					? __( 'This site does not allow file changes, so Booster cannot delete this plugin from disk.', 'ran-booster' )
					: __( 'This site does not allow file changes, so Booster cannot delete this theme from disk.', 'ran-booster' ),
				array(
					'id'         => 'ran-booster-delete-file-mods-notice-' . $package_type,
					'title'      => __( 'Deletion unavailable', 'ran-booster' ),
					'attributes' => array(
						'data-ran-booster-file-mods-delete-notice' => true,
					),
				)
			);
			?>
		<?php } elseif ( ! $can_delete_package ) { ?>
			<?php
			\RAN\Admin\Component\AdminNotice::print_text(
				'info',
				'plugin' === $package_type
					? __( 'Deleting a plugin from Booster requires permission to deactivate and delete plugins on this site.', 'ran-booster' )
					: __( 'Deleting a theme from Booster requires permission to delete themes on this site.', 'ran-booster' ),
				array(
					'id'         => 'ran-booster-delete-capability-notice-' . $package_type,
					'title'      => __( 'Deletion unavailable', 'ran-booster' ),
					'attributes' => array(
						'data-ran-booster-delete-capability-notice' => true,
					),
				)
			);
			?>
		<?php } else { ?>
			<form action="" method="POST" data-ran-booster-confirmed-package-removal data-ran-booster-package-mutation data-ran-booster-native-submit data-ran-booster-submit-busy>
				<?php \RAN\Admin\Component\NonceField::print( \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'unlink-delete' ), $identifier_value ) ); ?>
				<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $package_view->get_action( 'unlink-delete' ) ); ?>">
				<input type="hidden" name="ran_booster[<?php echo esc_attr( $package_view->get_identifier_field() ); ?>]" value="<?php echo htmlspecialchars( $identifier_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
				<input type="hidden" name="ran_booster[expected_adoption_token]" value="<?php echo esc_attr( (string) \RAN\AdoptionIdentity::of( $package ) ); ?>">
				<input type="hidden" name="ran_booster[expected_source_revision]" value="<?php echo esc_attr( (string) $package->get_source_revision() ); ?>">
				<label for="<?php echo esc_attr( $delete_checkbox_id ); ?>">
					<input id="<?php echo esc_attr( $delete_checkbox_id ); ?>" type="checkbox" name="ran_booster[confirm_package_removal]" value="1" required aria-describedby="<?php echo esc_attr( $delete_description_id ); ?>" data-ran-booster-package-removal-confirm>
					<?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'I understand this will remove the %s from this WordPress site.', 'ran-booster' ), $package_type_label ) ); ?>
				</label>
				<p id="<?php echo esc_attr( $delete_description_id ); ?>" class="description">
					<?php echo esc_html( $delete_description ); ?>
				</p>
				<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-ran-booster-package-removal-submit data-ran-booster-busy-label="<?php echo esc_attr( __( 'Deleting…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Removing the package. This can take a few seconds.', 'ran-booster' ) ); ?>">
					<?php echo esc_html( sprintf( /* translators: %s is plugin or theme. */ __( 'Stop managing and delete %s', 'ran-booster' ), $package_type_label ) ); ?>
				</button>
				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			</form>
		<?php } ?>
	</div>
</details></div>
