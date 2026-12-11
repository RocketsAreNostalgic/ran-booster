<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var string $deployment_policy
 * @var string $provider_code
 * @var bool $provider_webhook_available
 */

defined( 'WPINC' ) || die;

$push_to_deploy_documentation_path     = 'admin.php?page=ran-booster&tab=documentation#ran-booster-push-to-deploy';
$push_to_deploy_provider_path          = 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&panel=push-to-deploy#ran-booster-webhook-secrets-heading';
$push_to_deploy_documentation_url      = is_multisite() ? network_admin_url( $push_to_deploy_documentation_path ) : admin_url( $push_to_deploy_documentation_path );
$push_to_deploy_provider_url           = is_multisite() ? network_admin_url( $push_to_deploy_provider_path ) : admin_url( $push_to_deploy_provider_path );
$provider_unavailable                  = isset( $provider_unavailable ) && true === $provider_unavailable;
$release_automation                    = isset( $package_automation_source ) && 'release_asset' === $package_automation_source;
$automatic_available                   = $release_automation || $provider_webhook_available;
$package_field_grid                    = isset( $package_field_layout ) && 'grid' === $package_field_layout;
$package_field_form                    = isset( $package_field_form ) && is_string( $package_field_form )
	? $package_field_form
	: '';
$operation_layout                      = ! empty( $package_operation_layout );
$policy_source_toggle                  = ! empty( $package_policy_source_toggle );
$policy_labelled_by                    = isset( $package_policy_labelled_by ) && is_string( $package_policy_labelled_by ) && '' !== trim( $package_policy_labelled_by )
	? trim( $package_policy_labelled_by )
	: '';
$policy_description_id                 = '' !== $policy_labelled_by ? 'ran-booster-deployment-policy-description' : '';
$operation_notice_html                 = isset( $package_operation_notice_html ) && is_string( $package_operation_notice_html )
	? $package_operation_notice_html
	: '';
$branch_policy_description             = __( 'Manual waits for an administrator. Automatic deploys on push.', 'ran-booster' );
$show_development_safety_notice        = ! empty( $development_environment_detected ) && true !== ( $package_working_copy ?? false );
$hide_development_safety_notice        = \RAN\Deployment\DeploymentPolicy::DISABLED->value === $deployment_policy;
$hide_release_immutability_warning     = \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value !== $deployment_policy;
$release_immutability_warning_id       = 'ran-booster-release-not-immutable-warning';
$resolved_release_immutability_warning = null;
if ( $release_automation ) {
	$candidate_warning = null;
	if ( isset( $edit_projection ) && is_array( $edit_projection ) ) {
		$candidate_warning = $edit_projection['release_not_immutable_warning'] ?? null;
	}
	if ( ! is_array( $candidate_warning )
		&& isset( $package_source )
		&& is_array( $package_source )
		&& is_array( $package_source['release_summary'] ?? null ) ) {
		$release_summary       = $package_source['release_summary'];
		$publication_immutable = is_bool( $release_summary['publication_immutable'] ?? null ) ? $release_summary['publication_immutable'] : null;
		$provenance_verified   = is_bool( $release_summary['provenance_verified'] ?? null ) ? $release_summary['provenance_verified'] : null;
		$release_version       = null;
		foreach ( array( 'release_version', 'latest_version', 'tag' ) as $version_key ) {
			if ( is_string( $release_summary[ $version_key ] ?? null ) && '' !== trim( $release_summary[ $version_key ] ) ) {
				$release_version = trim( $release_summary[ $version_key ] );
				break;
			}
		}
		$candidate_warning = \RAN\Admin\PackageStatusProjection::release_not_immutable_warning(
			\RAN\PackageSource::RELEASE_ASSET,
			\RAN\Deployment\DeploymentPolicy::AUTOMATIC,
			$publication_immutable,
			$provenance_verified,
			$release_version
		);
	}
	if ( is_array( $candidate_warning )
		&& 'not_immutable' === ( $candidate_warning['reason'] ?? null )
		&& is_string( $candidate_warning['message'] ?? null )
		&& '' !== $candidate_warning['message']
		&& is_string( $candidate_warning['docs_url'] ?? null )
		&& '' !== $candidate_warning['docs_url']
		&& is_string( $candidate_warning['docs_label'] ?? null )
		&& '' !== $candidate_warning['docs_label'] ) {
		$resolved_release_immutability_warning = $candidate_warning;
	}
}
$policy_described_by_ids = array();
if ( '' !== $policy_description_id ) {
	$policy_described_by_ids[] = $policy_description_id;
}
if ( null !== $resolved_release_immutability_warning && ! $hide_release_immutability_warning ) {
	$policy_described_by_ids[] = $release_immutability_warning_id;
}
$policy_described_by = implode( ' ', $policy_described_by_ids );

$render_release_immutability_warning = static function () use ( $resolved_release_immutability_warning, $hide_release_immutability_warning, $release_immutability_warning_id ): void {
	if ( null !== $resolved_release_immutability_warning ) {
		?>
	<div id="<?php echo esc_attr( $release_immutability_warning_id ); ?>" class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" data-ran-booster-release-not-immutable-warning<?php echo $hide_release_immutability_warning ? ' hidden' : ''; ?>>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p><?php echo esc_html( $resolved_release_immutability_warning['message'] ); ?></p>
		</div>
		<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>
			<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="<?php echo esc_url( $resolved_release_immutability_warning['docs_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $resolved_release_immutability_warning['docs_label'] ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
		</div>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
	</div>
		<?php
	}
};

$render_create_release_immutability_warning = static function () use ( $resolved_release_immutability_warning, $release_immutability_warning_id, $policy_source_toggle ): void {
	if ( null === $resolved_release_immutability_warning && $policy_source_toggle ) {
		?>
	<div id="<?php echo esc_attr( $release_immutability_warning_id ); ?>" class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" data-ran-booster-create-release-not-immutable-warning hidden>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<p data-ran-booster-create-release-not-immutable-message></p>
		</div>
		<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>
			<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="<?php echo esc_url( \RAN\Admin\PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Immutable releases documentation', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
		</div>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
	</div>
		<?php
	}
};

$render_development_safety_notice = static function () use ( $show_development_safety_notice, $hide_development_safety_notice, $release_automation, $provider_webhook_available, $push_to_deploy_provider_url, $push_to_deploy_documentation_url ): void {
	if ( $show_development_safety_notice ) {
		?>
	<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" data-ran-booster-local-development-warning<?php echo $hide_development_safety_notice ? ' hidden' : ''; ?>>
		<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php esc_html_e( 'Making local edits? Choose Disabled.', 'ran-booster' ); ?></div>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
		<p>
			<?php esc_html_e( 'Manual and Automatic can overwrite local changes when an update or reinstall runs.', 'ran-booster' ); ?>
		</p>
		</div>
		<?php if ( ! $release_automation && $provider_webhook_available ) { ?>
			<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>
				<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="<?php echo esc_url( $push_to_deploy_provider_url ); ?>"><?php esc_html_e( 'Push-to-Deploy setting', 'ran-booster' ); ?></a>
				<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="<?php echo esc_url( $push_to_deploy_documentation_url ); ?>"><?php esc_html_e( 'Docs', 'ran-booster' ); ?></a>
			</div>
		<?php } ?>
		<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
	</div>
		<?php
	}
};

$render_policy_select = static function () use ( $deployment_policy, $automatic_available, $provider_unavailable, $release_automation, $package_field_form, $policy_labelled_by, $policy_described_by ): void {
	?>
		<select name="ran_booster[deployment_policy]" id="ran-booster-deployment-policy" class="ran-booster-deployment-policy-input"<?php echo '' !== $package_field_form ? ' form="' . esc_attr( $package_field_form ) . '"' : ''; ?><?php echo '' !== $policy_labelled_by ? ' aria-labelledby="' . esc_attr( $policy_labelled_by ) . '"' : ''; ?><?php echo '' !== $policy_described_by ? ' aria-describedby="' . esc_attr( $policy_described_by ) . '"' : ''; ?>>
			<option value="<?php echo esc_attr( \RAN\Deployment\DeploymentPolicy::DISABLED->value ); ?>" <?php selected( $deployment_policy, \RAN\Deployment\DeploymentPolicy::DISABLED->value ); ?>><?php esc_html_e( 'Disabled — do not let Booster update this package', 'ran-booster' ); ?></option>
			<option value="<?php echo esc_attr( \RAN\Deployment\DeploymentPolicy::MANUAL->value ); ?>" <?php selected( $deployment_policy, \RAN\Deployment\DeploymentPolicy::MANUAL->value ); ?> <?php disabled( $provider_unavailable ); ?>><?php esc_html_e( 'Manual — update only when requested', 'ran-booster' ); ?></option>
			<option value="<?php echo esc_attr( \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value ); ?>" <?php selected( $deployment_policy, \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value ); ?> <?php disabled( $provider_unavailable || ! $automatic_available ); ?>><?php echo esc_html( $release_automation ? __( 'Automatic — install published releases', 'ran-booster' ) : __( 'Automatic — deploy on push', 'ran-booster' ) ); ?></option>
		</select>
	<?php
};

$render_policy_description = static function () use ( $operation_layout, $policy_source_toggle, $policy_description_id, $branch_policy_description, $provider_unavailable, $release_automation, $provider_webhook_available, $show_development_safety_notice, $push_to_deploy_documentation_url, $push_to_deploy_provider_url ): void {
	$source_attribute = $policy_source_toggle ? ' data-ran-booster-policy-source="branch"' : '';
	$id_attribute     = '' !== $policy_description_id ? ' id="' . esc_attr( $policy_description_id ) . '"' : '';
	if ( $provider_unavailable ) {
		?>
			<p<?php echo $id_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped static id attribute. ?> class="description"><?php esc_html_e( 'Only Disabled can be saved while the Git provider is unavailable.', 'ran-booster' ); ?></p>
		<?php } elseif ( $release_automation ) { ?>
			<p<?php echo $id_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped static id attribute. ?> class="description"><?php esc_html_e( 'Manual waits for an administrator. Automatic installs validated releases.', 'ran-booster' ); ?></p>
		<?php } elseif ( ! $provider_webhook_available ) { ?>
			<p<?php echo $id_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped static id attribute. ?> class="description"<?php echo $source_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?>>
				<?php esc_html_e( 'Automatic deployment is unavailable because this Git provider does not support signed webhooks.', 'ran-booster' ); ?>
				<a href="<?php echo esc_url( $push_to_deploy_documentation_url ); ?>"><?php esc_html_e( 'Read the Push-to-Deploy guide.', 'ran-booster' ); ?></a>
			</p>
		<?php } elseif ( $operation_layout ) { ?>
			<p<?php echo $id_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped static id attribute. ?> class="description"<?php echo $source_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?>>
				<?php echo esc_html( $branch_policy_description ); ?>
				<?php if ( ! $show_development_safety_notice ) { ?>
					<br/><a href="<?php echo esc_url( $push_to_deploy_provider_url ); ?>"><?php esc_html_e( 'Push-to-Deploy setting', 'ran-booster' ); ?></a> | <a href="<?php echo esc_url( $push_to_deploy_documentation_url ); ?>"><?php esc_html_e( 'Docs', 'ran-booster' ); ?></a>
				<?php } ?>
			</p>
		<?php } elseif ( ! $show_development_safety_notice ) { ?>
			<p<?php echo $id_attribute; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped static id attribute. ?> class="description"><a href="<?php echo esc_url( $push_to_deploy_provider_url ); ?>"><?php esc_html_e( 'Push-to-Deploy setting', 'ran-booster' ); ?></a> | <a href="<?php echo esc_url( $push_to_deploy_documentation_url ); ?>"><?php esc_html_e( 'Docs', 'ran-booster' ); ?></a></p>
			<?php
		}
		if ( $policy_source_toggle ) {
			?>
			<p class="description" data-ran-booster-policy-source="release_asset" hidden><?php esc_html_e( 'Manual waits for an administrator. Automatic installs validated releases.', 'ran-booster' ); ?></p>
			<?php
		}
};
?>
<?php if ( $operation_layout ) { ?>
	<div class="ran-booster-settings-field ran-booster-settings-field--wide ran-booster-deployment-policy-field ran-booster-deployment-policy-field--operation">
		<div class="ran-booster-deployment-policy-group">
			<?php if ( '' === $policy_labelled_by ) { ?>
				<label for="ran-booster-deployment-policy"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></label>
			<?php } ?>
			<div class="ran-booster-deployment-policy-row">
				<?php $render_policy_select(); ?>
			</div>
			<?php $render_policy_description(); ?>
		</div>
		<?php $render_release_immutability_warning(); ?>
		<?php echo $operation_notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured from escaped package templates in the including view. ?>
		<?php $render_development_safety_notice(); ?>
		<?php $render_create_release_immutability_warning(); ?>
	</div>
<?php } else { ?>
	<?php if ( $package_field_grid ) { ?>
	<div class="ran-booster-settings-field ran-booster-settings-field--wide ran-booster-deployment-policy-field">
		<label for="ran-booster-deployment-policy"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></label>
<?php } else { ?>
	<tr class="ran-booster-deployment-policy-field">
		<th scope="row"><label for="ran-booster-deployment-policy"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></label></th>
		<td>
<?php } ?>
		<?php $render_policy_select(); ?>
		<?php $render_release_immutability_warning(); ?>
		<?php $render_development_safety_notice(); ?>
		<?php $render_policy_description(); ?>
	<?php if ( $package_field_grid ) { ?>
	</div>
<?php } else { ?>
		</td>
	</tr>
<?php } ?>
<?php } ?>
