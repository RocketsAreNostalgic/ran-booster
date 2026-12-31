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
			$release_version,
			$provider_code
		);
	}
	if ( is_array( $candidate_warning )
		&& 'not_immutable' === ( $candidate_warning['reason'] ?? null )
		&& is_string( $candidate_warning['message'] ?? null )
		&& '' !== $candidate_warning['message'] ) {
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
		$docs_external = false !== ( $resolved_release_immutability_warning['docs_external'] ?? true );
		$docs_url      = is_string( $resolved_release_immutability_warning['docs_url'] ?? null ) ? $resolved_release_immutability_warning['docs_url'] : '';
		$docs_label    = is_string( $resolved_release_immutability_warning['docs_label'] ?? null ) ? $resolved_release_immutability_warning['docs_label'] : '';
		$can_link      = '' !== $docs_url && '' !== $docs_label && ( $docs_external || current_user_can( 'manage_options' ) );
		$action_link   = ! $can_link
			? ''
			: ( $docs_external
				? '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $docs_label ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup() . '</a>'
				: '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $docs_url ) . '">' . esc_html( $docs_label ) . '</a>' );
		\RAN\Admin\Component\AdminNotice::print_text(
			'warning',
			$resolved_release_immutability_warning['message'],
			array(
				'id'         => $release_immutability_warning_id,
				'actions'    => $action_link,
				'attributes' => array(
					'data-ran-booster-release-not-immutable-warning' => true,
					'hidden' => $hide_release_immutability_warning,
				),
			)
		);
	}
};

$create_provider_options                    = isset( $provider_options ) && is_array( $provider_options ) ? $provider_options : array();
$create_allow_mutable_auto_updates          = isset( $allow_mutable_release_auto_updates ) && is_bool( $allow_mutable_release_auto_updates )
	? $allow_mutable_release_auto_updates
	: null;
$render_create_release_immutability_warning = static function () use ( $resolved_release_immutability_warning, $release_immutability_warning_id, $policy_source_toggle, $provider_code, $create_provider_options, $create_allow_mutable_auto_updates ): void {
	if ( null === $resolved_release_immutability_warning && $policy_source_toggle ) {
		$allow_mutable                = null !== $create_allow_mutable_auto_updates
			? $create_allow_mutable_auto_updates
			: ( new \RAN\Settings\GeneralPreferenceStore() )->allows_mutable_release_auto_updates();
		$mutable_release_settings_url = current_user_can( 'manage_options' )
			? \RAN\Admin\AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates' )
			: '';
		$is_github_provider           = '' === $provider_code || 'gh' === $provider_code;
		$has_github_provider          = $is_github_provider;
		if ( ! $has_github_provider ) {
			foreach ( $create_provider_options as $provider_option ) {
				if ( is_array( $provider_option ) && 'gh' === ( $provider_option['code'] ?? null ) ) {
					$has_github_provider = true;
					break;
				}
			}
		}
		$action_link = match ( true ) {
			$is_github_provider => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" data-ran-booster-create-release-not-immutable-action href="' . esc_url( \RAN\Admin\PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Immutable releases documentation', 'ran-booster' ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup() . '</a>',
			'' !== $mutable_release_settings_url => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" data-ran-booster-create-release-not-immutable-action href="' . esc_url( $mutable_release_settings_url ) . '">' . esc_html__( 'Mutable release auto-update setting', 'ran-booster' ) . '</a>',
			$has_github_provider => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" data-ran-booster-create-release-not-immutable-action href="' . esc_url( \RAN\Admin\PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL ) . '" target="_blank" rel="noopener noreferrer" hidden>' . esc_html__( 'Immutable releases documentation', 'ran-booster' ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup() . '</a>',
			default => '',
		};
		$attributes = array(
			'data-ran-booster-create-release-not-immutable-warning' => true,
			'data-ran-booster-allow-mutable-release-auto-updates' => $allow_mutable ? '1' : '0',
			'hidden' => true,
		);
		if ( '' !== $mutable_release_settings_url ) {
			$attributes['data-ran-booster-mutable-settings-url'] = esc_url_raw( $mutable_release_settings_url );
		}
		if ( $has_github_provider ) {
			$attributes['data-ran-booster-github-docs-url'] = esc_url_raw( \RAN\Admin\PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL );
		}
		\RAN\Admin\Component\AdminNotice::print(
			'warning',
			'<p data-ran-booster-create-release-not-immutable-message></p>',
			array(
				'id'         => $release_immutability_warning_id,
				'actions'    => $action_link,
				'attributes' => $attributes,
			)
		);
	}
};

$render_development_safety_notice = static function () use ( $show_development_safety_notice, $hide_development_safety_notice, $release_automation, $provider_webhook_available, $push_to_deploy_provider_url, $push_to_deploy_documentation_url ): void {
	if ( $show_development_safety_notice ) {
		$actions = ! $release_automation && $provider_webhook_available
			? '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $push_to_deploy_provider_url ) . '">' . esc_html__( 'Push-to-Deploy setting', 'ran-booster' ) . '</a>'
				. '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $push_to_deploy_documentation_url ) . '">' . esc_html__( 'Docs', 'ran-booster' ) . '</a>'
			: '';
		\RAN\Admin\Component\AdminNotice::print_text(
			'warning',
			__( 'Manual and Automatic can overwrite local changes when an update or reinstall runs.', 'ran-booster' ),
			array(
				'title'      => __( 'Making local edits? Choose Disabled.', 'ran-booster' ),
				'actions'    => $actions,
				'attributes' => array(
					'data-ran-booster-local-development-warning' => true,
					'hidden' => $hide_development_safety_notice,
				),
			)
		);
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
