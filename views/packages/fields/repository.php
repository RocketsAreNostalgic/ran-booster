<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var bool $provider_browse_available
 * @var string $repository_value
 * @var array<string, mixed>|null $selected_provider_option
 * @var array<string, mixed>|null $install_lookup_result
 * @var bool|null $repository_update_uri_locked
 * @var array<string, string>|null $package_field_errors
 * @var bool|null $package_field_errors_taken
 */

defined( 'WPINC' ) || die;

$package_field_grid           = isset( $package_field_layout ) && 'grid' === $package_field_layout;
$repository_read_only         = isset( $repository_read_only ) && true === $repository_read_only;
$repository_update_uri_locked = ! $repository_read_only && isset( $repository_update_uri_locked ) && true === $repository_update_uri_locked;
$repository_label             = $repository_read_only
	? sprintf( /* translators: %1$s: Package type label, such as Plugin or Theme. */ __( '%1$s repository', 'ran-booster' ), $package_view->get_singular_label() )
	: sprintf( /* translators: %1$s: Package type label, such as Plugin or Theme. */ __( '%1$s repository (required)', 'ran-booster' ), $package_view->get_singular_label() );

$lookup_result           = ! $repository_read_only && isset( $install_lookup_result ) && is_array( $install_lookup_result ) ? $install_lookup_result : null;
$lookup_data             = is_array( $lookup_result['data'] ?? null ) ? $lookup_result['data'] : array();
$lookup_success          = is_array( $lookup_result ) && true === ( $lookup_result['success'] ?? false );
$lookup_mode             = is_array( $lookup_result ) && is_string( $lookup_result['mode'] ?? null ) ? $lookup_result['mode'] : '';
$repository_submit_error = ! $repository_read_only
	? ( ! empty( $package_field_errors_taken )
		? ( isset( $package_field_errors ) && is_array( $package_field_errors ) && is_string( $package_field_errors['repository'] ?? null ) ? $package_field_errors['repository'] : '' )
		: ( \RAN\Admin\PackageAdminController::take_form_field_error( 'create:' . $package_view->get_type(), 'repository' ) ?? '' ) )
	: '';
$has_repository_error    = ( is_array( $lookup_result ) && ! $lookup_success && 'repository' === ( $lookup_data['field'] ?? '' ) )
	|| '' !== $repository_submit_error;
$repository_error_reason = is_array( $lookup_result ) && ! $lookup_success && 'repository' === ( $lookup_data['field'] ?? '' ) && is_string( $lookup_data['reason'] ?? null )
	? $lookup_data['reason']
	: '';
$repository_error_text   = is_array( $lookup_result ) && ! $lookup_success && 'repository' === ( $lookup_data['field'] ?? '' ) && is_string( $lookup_data['message'] ?? null )
	? $lookup_data['message']
	: $repository_submit_error;
$has_status_message      = is_array( $lookup_result )
	&& ( ( $lookup_success && 'lookup' === $lookup_mode )
		|| ( ! $lookup_success && ! in_array( $lookup_data['field'] ?? '', array( 'repository', 'credential' ), true ) && is_string( $lookup_data['message'] ?? null ) && '' !== $lookup_data['message'] ) );
$lookup_repositories     = $lookup_success && in_array( $lookup_mode, array( 'public', 'accessible' ), true ) && is_array( $lookup_data['repositories'] ?? null )
	? $lookup_data['repositories']
	: null;
$lookup_partial_message  = $lookup_success && true === ( $lookup_data['partial'] ?? false ) && is_string( $lookup_data['message'] ?? null )
	? $lookup_data['message']
	: '';

// A found repository that uniquely matches a managed package or an installed package's Update URI (#1473, #1781).
$lookup_match      = isset( $lookup_match ) && is_array( $lookup_match ) ? $lookup_match : null;
$lookup_descriptor = $lookup_success && 'lookup' === $lookup_mode && is_array( $lookup_data['repository'] ?? null ) ? $lookup_data['repository'] : null;
if ( null === $lookup_match && null !== $lookup_descriptor && isset( $connect_data ) && is_array( $connect_data ) && ( ! isset( $selected_connect ) || '' === $selected_connect ) ) {
	$lookup_provider = (string) ( $lookup_descriptor['provider'] ?? '' );
	$lookup_id       = (string) ( $lookup_descriptor['provider_repository_id'] ?? '' );
	$lookup_folder   = isset( $subdirectory_value ) && is_string( $subdirectory_value ) ? trim( $subdirectory_value, " \t/" ) : '';
	$managed_matches = array();
	foreach ( $connect_data['managed'] as $managed_repository ) {
		if ( '' !== $lookup_id && $managed_repository['provider'] === $lookup_provider && $managed_repository['repository_id'] === $lookup_id && $managed_repository['subdirectory'] === $lookup_folder ) {
			$managed_matches[] = $managed_repository;
		}
	}
	if ( 1 === count( $managed_matches ) ) {
		$lookup_match = array( 'managed', $managed_matches[0]['name'], $managed_matches[0]['url'] );
	} elseif ( array() === $managed_matches ) {
		$lookup_locator    = (string) ( $lookup_descriptor['locator'] ?? '' );
		$installed_matches = array();
		if ( '' !== $lookup_locator ) {
			foreach ( $connect_data['choices'] as $lookup_choice ) {
				if ( $lookup_choice['eligible'] && $lookup_choice['provider'] === $lookup_provider && 0 === strcasecmp( $lookup_choice['repository'], $lookup_locator ) ) {
					$installed_matches[] = $lookup_choice;
				}
			}
		}
		if ( 1 === count( $installed_matches ) ) {
			$lookup_choice = $installed_matches[0];
			$lookup_match  = array(
				'installed',
				$lookup_choice['name'],
				add_query_arg(
					array(
						'page'    => $package_view->get_create_page_slug(),
						'connect' => rawurlencode( $lookup_choice['identifier'] ),
					),
					$package_view->get_admin_url()
				),
				$lookup_choice['identifier'],
			);
		}
	}
}

$add_credential_url = '';
if ( ! $repository_read_only && isset( $selected_provider_option ) && is_array( $selected_provider_option ) ) {
	$raw_credentials_url = is_string( $selected_provider_option['credentials_url'] ?? null ) ? $selected_provider_option['credentials_url'] : '';
	if ( '' !== $raw_credentials_url ) {
		$credentials_base = str_starts_with( $raw_credentials_url, 'admin.php?' )
			? $package_view->get_admin_url() . substr( $raw_credentials_url, strlen( 'admin.php' ) )
			: $raw_credentials_url;
		$add_args         = array(
			'add_credential' => '1',
			'return_page'    => rawurlencode( $package_view->get_create_page_slug() ),
		);
		$current_repo     = trim( $repository_value );
		if ( '' !== $current_repo && \RAN\Admin\PackageConnectionEligibility::is_supported_repository( $current_repo ) ) {
			$add_args['return_repository'] = rawurlencode( $current_repo );
		}
		$return_connect = isset( $selected_connect ) && is_string( $selected_connect ) ? $selected_connect : '';
		if ( '' !== $return_connect ) {
			$add_args['return_connect'] = rawurlencode( $return_connect );
		}
		$add_credential_url = add_query_arg( $add_args, $credentials_base ) . '#ran-booster-credential-editor';
	}
}

$repository_described_by = $repository_read_only
	? 'ran-booster-repository-fixed-description'
	: trim( ( $has_repository_error ? 'ran-booster-repository-name-error ' : '' ) . 'ran-booster-repository-name-help' );
$repository_autofocus    = $has_repository_error && ! ( 'repository_not_found_or_no_access' === $repository_error_reason && $repository_update_uri_locked );

?>
<?php if ( $package_field_grid ) { ?>
	<div class="ran-booster-settings-field ran-booster-settings-field--wide">
		<label for="ran-booster-repository-name"><?php echo esc_html( $repository_label ); ?></label>
<?php } else { ?>
	<tr>
		<th scope="row"><label for="ran-booster-repository-name"><?php echo esc_html( $repository_label ); ?></label></th>
		<td>
<?php } ?>
		<?php // An installed package keeps its repository: the input is read-only (still focusable and copyable) and lookup is omitted. ?>
		<div class="ran-booster-repository-field<?php echo $repository_read_only ? ' ran-booster-repository-field--readonly' : ''; ?>">
			<input id="ran-booster-repository-name" name="ran_booster[repository]" type="text" class="regular-text ran-booster-repository-input" placeholder="<?php esc_attr_e( 'owner/repo', 'ran-booster' ); ?>" value="<?php echo esc_attr( $repository_value ); ?>" maxlength="512" aria-describedby="<?php echo esc_attr( $repository_described_by ); ?>"<?php echo $repository_read_only ? ' readonly' : ' required'; ?><?php echo $repository_update_uri_locked ? ' data-ran-booster-update-uri-locked="1"' : ''; ?><?php echo $has_repository_error ? ' aria-invalid="true"' : ''; ?><?php echo $repository_autofocus ? ' autofocus' : ''; ?>>
			<?php if ( ! $repository_read_only ) { ?>
				<button type="submit" name="ran_booster[lookup]" value="1" formnovalidate class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-open-repository-picker' ); ?>" data-package-type="<?php echo esc_attr( $package_view->get_type() ); ?>" data-ran-booster-repository-lookup data-ran-booster-browse-available="<?php echo $provider_browse_available ? '1' : '0'; ?>"><?php esc_html_e( 'Look up', 'ran-booster' ); ?></button>
			<?php } ?>
		</div>
		<?php if ( ! $repository_read_only ) { ?>
			<p id="ran-booster-repository-name-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="repository"<?php echo $has_repository_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span>
			<?php
			if ( $has_repository_error ) {
				if ( 'repository_not_found_or_no_access' === $repository_error_reason ) {
					$not_found_lead         = '<strong>' . esc_html__( 'Not found, or private.', 'ran-booster' ) . '</strong>';
					$repository_access_link = '<a href="#ran-booster-credential-id" data-ran-booster-focus-credential>' . esc_html__( 'Repository access', 'ran-booster' ) . '</a>';
					if ( '' !== $add_credential_url ) {
						$add_credential_link = '<a href="' . esc_url( $add_credential_url ) . '" data-ran-booster-credential-return-link="add">' . esc_html__( 'add a credential', 'ran-booster' ) . '</a>';
						if ( $repository_update_uri_locked ) {
							echo wp_kses_post(
								sprintf(
									/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
									esc_html__( '%1$s Choose or %2$s in %3$s.', 'ran-booster' ),
									$not_found_lead,
									$add_credential_link,
									$repository_access_link
								)
							);
						} else {
							echo wp_kses_post(
								sprintf(
									/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
									esc_html__( '%1$s Check the name, or choose or %2$s in %3$s.', 'ran-booster' ),
									$not_found_lead,
									$add_credential_link,
									$repository_access_link
								)
							);
						}
					} elseif ( $repository_update_uri_locked ) {
						echo wp_kses_post(
							sprintf(
								/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
								esc_html__( '%1$s Choose a credential in %2$s.', 'ran-booster' ),
								$not_found_lead,
								$repository_access_link
							)
						);
					} else {
						echo wp_kses_post(
							sprintf(
								/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
								esc_html__( '%1$s Check the name, or choose a credential in %2$s.', 'ran-booster' ),
								$not_found_lead,
								$repository_access_link
							)
						);
					}
				} else {
					echo esc_html( $repository_error_text );
				}
			}
			?>
			</span></p>
			<p id="ran-booster-repository-name-help" class="description"><?php esc_html_e( 'Enter an owner to list their repositories, or an owner/repository to check it.', 'ran-booster' ); ?></p>
			<div id="ran-booster-repository-lookup-status" class="ran-booster-repository-lookup__status" data-ran-booster-repository-lookup-status<?php echo $has_status_message ? '' : ' hidden'; ?>>
				<?php if ( $has_status_message ) { ?>
					<?php if ( $lookup_success ) { ?>
						<p class="ran-booster-repository-lookup__found"><?php esc_html_e( 'Repository found.', 'ran-booster' ); ?></p>
						<?php if ( null !== $lookup_match ) { ?>
							<div class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info ran-booster-repository-lookup__match" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>
								<?php if ( 'managed' === $lookup_match[0] ) { ?>
									<?php esc_html_e( 'Already managed by Booster.', 'ran-booster' ); ?> <a href="<?php echo esc_url( $lookup_match[2] ); ?>"><?php echo esc_html( sprintf( /* translators: %s: plugin or theme name. */ _x( 'Manage %s', 'package name', 'ran-booster' ), $lookup_match[1] ) ); ?></a>
								<?php } else { ?>
									<?php
									$lookup_match_auto_selected = isset( $selected_connect ) && is_string( $selected_connect ) && '' !== $selected_connect && isset( $lookup_match[3] ) && $selected_connect === $lookup_match[3];
									if ( '' !== (string) $lookup_match[1] ) {
										echo esc_html(
											sprintf(
												/* translators: %s: installed plugin or theme name. */
												__( '%s is already on this site. Continuing will connect the installed copy instead of installing a new one.', 'ran-booster' ),
												$lookup_match[1]
											)
										);
									} else {
										esc_html_e( 'Already on this site. Continuing will connect the installed copy instead of installing a new one.', 'ran-booster' );
									}
									?>
									<?php if ( $lookup_match_auto_selected ) { ?>
										<a href="#ran-booster-connect"><?php esc_html_e( 'Choose a different package', 'ran-booster' ); ?></a>
									<?php } else { ?>
										<a href="<?php echo esc_url( $lookup_match[2] ); ?>"><?php esc_html_e( 'Connect it instead', 'ran-booster' ); ?></a>
									<?php } ?>
								<?php } ?>
							</p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?></div>
						<?php } ?>
					<?php } else { ?>
						<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( is_string( $lookup_data['message'] ?? null ) ? $lookup_data['message'] : '' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
					<?php } ?>
				<?php } ?>
			</div>
			<div class="ran-booster-repository-picker" data-ran-booster-repository-picker-panel<?php echo null !== $lookup_repositories ? '' : ' hidden'; ?>>
				<div class="ran-booster-repository-picker__toolbar">
					<p class="ran-booster-repository-picker__status">
					<?php
					if ( null !== $lookup_repositories ) {
						$repo_count = count( $lookup_repositories );
						$count_text = sprintf(
							/* translators: %d is the number of repositories. */
							_n( '%d repository', '%d repositories', $repo_count, 'ran-booster' ),
							$repo_count
						);
						echo esc_html( '' !== $lookup_partial_message ? $count_text . '. ' . $lookup_partial_message : $count_text );
					}
					?>
					</p>
					<div class="ran-booster-repository-picker__controls">
						<input type="search" class="ran-booster-repository-picker__search" aria-label="<?php esc_attr_e( 'Filter repository results', 'ran-booster' ); ?>" placeholder="<?php esc_attr_e( 'Filter repository results…', 'ran-booster' ); ?>" disabled="disabled">
						<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'minimal' ) . ' ran-booster-repository-picker__close' ); ?>" aria-label="<?php esc_attr_e( 'Close repository list', 'ran-booster' ); ?>" hidden><?php esc_html_e( 'Close', 'ran-booster' ); ?></button>
					</div>
				</div>
				<div class="ran-booster-repository-picker__list" aria-busy="false">
					<?php
					if ( null !== $lookup_repositories ) {
						foreach ( $lookup_repositories as $listed_repository ) {
							if ( ! is_array( $listed_repository ) || ! is_string( $listed_repository['locator'] ?? null ) ) {
								continue;
							}
							$details_parts = array(
								! empty( $listed_repository['private'] ) ? __( 'Private', 'ran-booster' ) : __( 'Public', 'ran-booster' ),
							);
							if ( is_string( $listed_repository['default_branch'] ?? null ) && '' !== $listed_repository['default_branch'] ) {
								$details_parts[] = $listed_repository['default_branch'];
							}
							if ( is_string( $listed_repository['credential_label'] ?? null ) && '' !== $listed_repository['credential_label'] ) {
								$details_parts[] = $listed_repository['credential_label'];
							}
							?>
							<button type="submit" name="ran_booster[select_repository]" value="<?php echo esc_attr( $listed_repository['locator'] ); ?>" formnovalidate class="ran-booster-repository-picker__repository">
								<span class="ran-booster-repository-picker__repository-name"><?php echo esc_html( $listed_repository['locator'] ); ?></span>
								<span class="ran-booster-repository-picker__repository-details"><?php echo esc_html( implode( ' · ', $details_parts ) ); ?></span>
							</button>
							<?php
						}
					}
					?>
				</div>
			</div>
		<?php } ?>
<?php if ( $package_field_grid ) { ?>
	</div>
<?php } else { ?>
		</td>
	</tr>
<?php } ?>
