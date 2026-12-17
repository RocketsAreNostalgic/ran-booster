<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var string $provider_code
 * @var list<array{
 *   code: string,
 *   credentials_url?: string,
 *   credential_example?: string,
 *   credential_permission_hint?: string,
 *   credential_profiles: list<array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool}>
 * }> $provider_options
 * @var string|null $selected_credential_id
 * @var array<string, mixed>|null $selected_provider_option
 * @var \RAN\Admin\PackagePagePresenter|null $package_view
 * @var array<string, mixed>|null $install_lookup_result
 * @var bool|null $repository_read_only
 * @var bool|null $repository_update_uri_locked
 * @var string|null $repository_value
 */

defined( 'WPINC' ) || die;

$package_field_grid     = isset( $package_field_layout ) && 'grid' === $package_field_layout;
$repository_read_only   = isset( $repository_read_only ) && true === $repository_read_only;
$selected_credential_id = isset( $selected_credential_id ) && is_string( $selected_credential_id )
	? $selected_credential_id
	: '';

$active_provider_option = isset( $selected_provider_option ) && is_array( $selected_provider_option )
	? $selected_provider_option
	: null;
if ( null === $active_provider_option ) {
	foreach ( $provider_options as $candidate_provider_option ) {
		if ( ( $candidate_provider_option['code'] ?? '' ) === $provider_code ) {
			$active_provider_option = $candidate_provider_option;
			break;
		}
	}
}

$credential_example         = is_string( $active_provider_option['credential_example'] ?? null ) && '' !== $active_provider_option['credential_example']
	? $active_provider_option['credential_example']
	: __( 'an access token', 'ran-booster' );
$credential_permission_hint = is_string( $active_provider_option['credential_permission_hint'] ?? null )
	? $active_provider_option['credential_permission_hint']
	: '';

$credential_lookup_data    = ! $repository_read_only && isset( $install_lookup_result ) && is_array( $install_lookup_result ) && false === ( $install_lookup_result['success'] ?? null ) && is_array( $install_lookup_result['data'] ?? null )
	? $install_lookup_result['data']
	: null;
$has_credential_error      = null !== $credential_lookup_data && 'credential' === ( $credential_lookup_data['field'] ?? '' );
$credential_error_reason   = $has_credential_error && is_string( $credential_lookup_data['reason'] ?? null ) ? $credential_lookup_data['reason'] : '';
$credential_error_message  = $has_credential_error && is_string( $credential_lookup_data['message'] ?? null ) ? $credential_lookup_data['message'] : '';
$credential_error_id       = $has_credential_error && is_string( $credential_lookup_data['credential_id'] ?? null ) ? $credential_lookup_data['credential_id'] : '';
$credential_error_label    = $has_credential_error && is_string( $credential_lookup_data['credential_label'] ?? null ) ? $credential_lookup_data['credential_label'] : '';
$credential_error_editable = $has_credential_error && true === ( $credential_lookup_data['credential_editable'] ?? false );
$credential_error_expired  = $has_credential_error && is_string( $credential_lookup_data['expired_on'] ?? null ) ? $credential_lookup_data['expired_on'] : '';
$credential_replace_url    = '';

if ( $has_credential_error && $credential_error_editable && '' !== $credential_error_id ) {
	$raw_credentials_url = is_string( $active_provider_option['credentials_url'] ?? null ) ? $active_provider_option['credentials_url'] : '';
	if ( '' !== $raw_credentials_url ) {
		$credentials_base = str_starts_with( $raw_credentials_url, 'admin.php?' ) && isset( $package_view ) && $package_view instanceof \RAN\Admin\PackagePagePresenter
			? $package_view->get_admin_url() . substr( $raw_credentials_url, strlen( 'admin.php' ) )
			: $raw_credentials_url;
		$replace_args     = array(
			'replace_credential' => rawurlencode( $credential_error_id ),
			'require_secret'     => '1',
		);
		if ( isset( $package_view ) && $package_view instanceof \RAN\Admin\PackagePagePresenter ) {
			$replace_args['return_page'] = rawurlencode( $package_view->get_create_page_slug() );
		}
		$current_repo = isset( $repository_value ) && is_string( $repository_value ) ? trim( $repository_value ) : '';
		if ( '' !== $current_repo && \RAN\PackageConnectionEligibility::is_supported_repository( $current_repo ) ) {
			$replace_args['return_repository'] = rawurlencode( $current_repo );
		}
		if ( isset( $recovery_identifier ) && is_string( $recovery_identifier ) && '' !== $recovery_identifier ) {
			$replace_args['return_relink'] = rawurlencode( $recovery_identifier );
		} elseif ( isset( $connect_identifier ) && is_string( $connect_identifier ) && '' !== $connect_identifier ) {
			$replace_args['return_connect'] = rawurlencode( $connect_identifier );
		}
		$credential_replace_url = add_query_arg( $replace_args, $credentials_base ) . '#ran-booster-credential-editor';
	}
}

$focus_credential_for_locked_not_found = null !== $credential_lookup_data
	&& 'repository' === ( $credential_lookup_data['field'] ?? '' )
	&& 'repository_not_found_or_no_access' === ( $credential_lookup_data['reason'] ?? '' )
	&& isset( $repository_update_uri_locked )
	&& true === $repository_update_uri_locked;

$selected_credential_missing = '' !== $selected_credential_id
	&& 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $selected_credential_id );
if ( $selected_credential_missing ) {
	foreach ( $provider_options as $candidate_provider_option ) {
		if ( ( $candidate_provider_option['code'] ?? '' ) !== $provider_code ) {
			continue;
		}
		foreach ( $candidate_provider_option['credential_profiles'] as $candidate_profile ) {
			if ( ( $candidate_profile['id'] ?? '' ) === $selected_credential_id ) {
				$selected_credential_missing = false;
				break 2;
			}
		}
	}
}

$credential_described_by_parts = array();
if ( $has_credential_error ) {
	$credential_described_by_parts[] = 'ran-booster-credential-id-error';
}
if ( $selected_credential_missing ) {
	$credential_described_by_parts[] = 'ran-booster-credential-id-missing';
}
$credential_described_by_parts[] = 'ran-booster-credential-id-help';
if ( '' !== $credential_permission_hint ) {
	$credential_described_by_parts[] = 'ran-booster-credential-permission-hint';
}
$credential_described_by = implode( ' ', $credential_described_by_parts );

?>
<?php if ( $package_field_grid ) { ?>
	<div class="ran-booster-settings-field">
		<label for="ran-booster-credential-id"><?php esc_html_e( 'Repository access', 'ran-booster' ); ?></label>
<?php } else { ?>
	<tr>
		<th scope="row"><label for="ran-booster-credential-id"><?php esc_html_e( 'Repository access', 'ran-booster' ); ?></label></th>
		<td>
<?php } ?>
		<select id="ran-booster-credential-id" name="ran_booster[credential_id]" class="ran-booster-credential-input" aria-describedby="<?php echo esc_attr( $credential_described_by ); ?>"<?php echo $has_credential_error ? ' aria-invalid="true" autofocus' : ( $focus_credential_for_locked_not_found ? ' autofocus' : '' ); ?>>
			<option value="" <?php selected( $selected_credential_id, '' ); ?>><?php esc_html_e( 'Default / public repository', 'ran-booster' ); ?></option>
			<?php
			foreach ( $provider_options as $provider_option ) {
				foreach ( $provider_option['credential_profiles'] as $profile ) {
					$credential_label = $profile['label'] . ' — ' . $profile['kind_label'];
					if ( '' !== $profile['detail'] ) {
						$credential_label .= ' · ' . $profile['detail'];
					}
					?>
					<option value="<?php echo esc_attr( $profile['id'] ); ?>" data-provider="<?php echo esc_attr( $provider_option['code'] ); ?>" <?php selected( $provider_code === $provider_option['code'] && $selected_credential_id === $profile['id'] ); ?> <?php disabled( $provider_code !== $provider_option['code'] ); ?> <?php echo $provider_code !== $provider_option['code'] ? 'hidden' : ''; ?>><?php echo esc_html( $credential_label ); ?></option>
					<?php
				}
			}
			if ( $selected_credential_missing ) {
				?>
				<option value="<?php echo esc_attr( $selected_credential_id ); ?>" data-provider="<?php echo esc_attr( $provider_code ); ?>" <?php selected( true ); ?>>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: missing saved credential profile identifier. */
							__( 'Missing profile (%s)', 'ran-booster' ),
							$selected_credential_id
						)
					);
					?>
				</option>
				<?php
			}
			?>
		</select>
		<?php if ( $selected_credential_missing ) { ?>
			<?php
			\RAN\Admin\Component\AdminNotice::print_text(
				'warning',
				__( 'The saved credential profile for this package is missing. Choose another saved credential or Default / public repository to change it; leaving it selected keeps the existing reference when saving other settings.', 'ran-booster' ),
				array(
					'id'         => 'ran-booster-credential-id-missing',
					'attributes' => array( 'data-ran-booster-missing-credential' => true ),
				)
			);
			?>
		<?php } ?>
		<?php if ( ! $repository_read_only ) { ?>
			<p id="ran-booster-credential-id-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="credential"<?php echo $has_credential_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span>
			<?php
			if ( $has_credential_error ) {
				$credential_error_html = \RAN\Admin\RepositoryPickerController::render_credential_error_html(
					$credential_error_reason,
					$credential_error_message,
					$credential_replace_url,
					$credential_error_id,
					$credential_error_label,
					$credential_error_expired
				);
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RepositoryPickerController::render_credential_error_html() escapes and filters markup via wp_kses_post().
				echo $credential_error_html;
			}
			?>
			</span></p>
		<?php } ?>
		<p id="ran-booster-credential-id-help" class="description" data-ran-booster-credential-help>
		<?php
		echo esc_html(
			sprintf(
				/* translators: %s: provider-supplied credential example with article, such as "a personal access token" or "an access token". */
				__( 'Credential (for example, %s)', 'ran-booster' ),
				$credential_example
			)
		);
		?>
		</p>
		<p id="ran-booster-credential-permission-hint" class="description" data-ran-booster-credential-permission-hint<?php echo '' === $credential_permission_hint ? ' hidden' : ''; ?>><?php echo esc_html( $credential_permission_hint ); ?></p>
<?php if ( $package_field_grid ) { ?>
	</div>
<?php } else { ?>
		</td>
	</tr>
<?php } ?>
