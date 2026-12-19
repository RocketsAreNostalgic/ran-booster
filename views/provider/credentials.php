<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Saved repository credentials table, filters, and inline validation/action controls
 * included by views/provider.php.
 *
 * @var bool $credential_authority_held
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int} $credential_list
 * @var int $credential_row_count
 * @var array{item_count_label:string,page_label:string,current:int,pages:int,per_page:int,action_url:string,hidden_fields:array<string,scalar>,previous_url:string,next_url:string} $credential_pagination
 * @var list<array{id: string, label: string}> $credential_replacement_options
 * @var string|null $credential_return_url
 * @var array<string, string> $credential_scopes
 * @var array<string, string> $credential_sort_urls
 * @var array<string, mixed>|null $credential_validation_feedback
 * @var bool $credentials_read_only
 * @var string $credentials_url
 * @var string $file_mods_notice_id
 * @var bool $has_credential_settings
 * @var bool $storage_unavailable
 * @var array<string, string> $package_type_labels
 * @var array<string, mixed> $provider
 * @var string $provider_list_action_url
 * @var array<string, mixed> $provider_list_state
 * @var \RAN\Admin\Component\ProviderManagementTableRenderer $provider_management_table_renderer
 * @var callable(array<string, mixed>): void $render_credential_package_item
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! $has_credential_settings && 0 === $credential_row_count ) {
	return;
}

$credential_validation_feedback = isset( $credential_validation_feedback ) && is_array( $credential_validation_feedback ) ? $credential_validation_feedback : null;
$credential_feedback_for        = static function ( array $profile ) use ( $provider, $credential_validation_feedback ): array {
	$matches = ( $credential_validation_feedback['provider'] ?? null ) === $provider['code'] && ( $credential_validation_feedback['id'] ?? null ) === (string) $profile['id'];

	return array(
		'message' => $matches ? ( $credential_validation_feedback['message'] ?? null ) : null,
		'error'   => $matches ? ( $credential_validation_feedback['error'] ?? null ) : null,
	);
};
$credential_result_visibility   = static function ( array $profile ) use ( $provider, $credential_feedback_for, $credential_authority_held ): ?bool {
	$has_validation = $credential_authority_held && ! empty( $profile['configured'] ) && ! empty( $provider['capabilities']['credentials'] );
	if ( ! $has_validation ) {
		return null;
	}
	$feedback = $credential_feedback_for( $profile );

	return null !== $feedback['message'] || null !== $feedback['error'];
};
$credential_has_details         = static function ( array $profile ): bool {
	return is_string( $profile['id'] ?? null ) && '' !== trim( $profile['id'] );
};

/**
 * Append package type and identifier only when two or more confirmation items
 * share the same normalized rendered display name in the list.
 *
 * @param array<int|string, mixed> $packages
 * @return array<int|string, string>
 */
$confirm_package_labels = static function ( array $packages ) use ( $package_type_labels ): array {
	$labels = array();
	$keys   = array();
	$counts = array();
	foreach ( $packages as $index => $package_usage ) {
		if ( ! is_array( $package_usage ) ) {
			continue;
		}
		$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
		$raw_label  = is_string( $package_usage['display_name'] ?? null ) ? $package_usage['display_name'] : '';
		$trimmed    = preg_replace( '/^\s+|\s+$/u', '', $raw_label );
		$label      = is_string( $trimmed ) ? $trimmed : trim( $raw_label );
		if ( '' === $label ) {
			$label = $identifier;
		}
		$rendered  = html_entity_decode( esc_html( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$collapsed = preg_replace( '/\s+/u', ' ', $rendered );
		$key       = is_string( $collapsed ) ? trim( $collapsed ) : trim( $rendered );
		if ( class_exists( \Normalizer::class ) ) {
			$nfc = \Normalizer::normalize( $key, \Normalizer::FORM_C );
			if ( is_string( $nfc ) ) {
				$key = $nfc;
			}
		}
		$key              = function_exists( 'mb_strtolower' ) ? mb_strtolower( $key, 'UTF-8' ) : strtolower( $key );
		$labels[ $index ] = $label;
		$keys[ $index ]   = $key;
		$counts[ $key ]   = ( $counts[ $key ] ?? 0 ) + 1;
	}
	foreach ( $packages as $index => $package_usage ) {
		if ( ! is_array( $package_usage ) || ! isset( $keys[ $index ], $labels[ $index ] ) ) {
			continue;
		}
		$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
		if ( 1 >= $counts[ $keys[ $index ] ] || '' === $identifier ) {
			continue;
		}
		$type             = is_string( $package_usage['type'] ?? null ) ? trim( $package_usage['type'] ) : '';
		$type_label       = $package_type_labels[ $type ] ?? ucfirst( $type );
		$labels[ $index ] = '' !== $type_label
			? sprintf(
				/* translators: 1: package display name, 2: package type label (e.g. Plugin or Theme), 3: package identifier. */
				__( '%1$s (%2$s: %3$s)', 'ran-booster' ),
				$labels[ $index ],
				$type_label,
				$identifier
			)
			: $labels[ $index ] . ' (' . $identifier . ')';
	}

	return $labels;
};
$credential_delete_base = isset( $credential_return_url ) && is_string( $credential_return_url ) && '' !== $credential_return_url
	? $credential_return_url
	: $credentials_url;
$render_credential_cell = static function ( array $profile, string $column ) use ( $provider, $credentials_url, $credential_delete_base, $credential_feedback_for, $credentials_read_only, $storage_unavailable, $credential_authority_held, $credential_replacement_options, $file_mods_notice_id, $render_credential_package_item, $confirm_package_labels ): void {
	if ( 'name' === $column ) {
		$is_config_managed = 'constant' === ( $profile['source'] ?? null ) || empty( $profile['editable'] );
		?>
		<strong<?php echo $is_config_managed ? ' class="ran-booster-provider-management-table__config-id"' : ''; ?>><?php echo esc_html( $profile['label'] ); ?></strong>
		<?php if ( '' !== $profile['configuration_label'] ) { ?>
			<p class="description"><?php echo esc_html( $profile['configuration_label'] ); ?></p>
			<?php
		}
		return;
	}

	if ( 'details' === $column ) {
		$credential_id = is_string( $profile['id'] ?? null ) ? trim( $profile['id'] ) : '';
		if ( '' === $credential_id ) {
			return;
		}
		$credential_label = is_string( $profile['label'] ?? null ) ? trim( $profile['label'] ) : '';
		$copy_value       = $credential_id;
		$copy_label       = '' !== $credential_label
			? sprintf(
				/* translators: %s: saved credential display label. */
				__( 'Copy credential ID for %s', 'ran-booster' ),
				$credential_label
			)
			: __( 'Copy credential ID', 'ran-booster' );
		?>
		<div data-ran-booster-ui-disclosure="credential-details" data-ran-booster-ui-disclosure-density="compact">
			<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure">
				<summary><?php esc_html_e( 'Credential details', 'ran-booster' ); ?></summary>
				<div data-ran-booster-ui-disclosure-content class="ran-booster-disclosure__body">
					<dl class="ran-booster-repository-detail__facts">
						<div>
							<dt><?php esc_html_e( 'Credential ID', 'ran-booster' ); ?></dt>
							<dd><?php require __DIR__ . '/../copy-displayed-value.php'; ?></dd>
						</div>
					</dl>
				</div>
			</details>
		</div>
		<?php
		return;
	}

	if ( 'kind' === $column ) {
		echo esc_html( $profile['kind_label'] );

		return;
	}

	if ( 'scope' === $column ) {
		echo esc_html( $profile['scope_label'] );

		return;
	}

	if ( 'usage' === $column ) {
		$usage           = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array();
		$usage_available = ! empty( $usage['available'] );
		$usage_packages  = $usage_available && is_array( $usage['packages'] ?? null ) ? $usage['packages'] : array();
		$usage_total     = $usage_available ? (int) ( $usage['total'] ?? 0 ) : -1;
		if ( array() === $usage_packages ) {
			if ( 0 === $usage_total ) {
				\RAN\Admin\Component\StatusBadge::print_intent( __( 'Not used', 'ran-booster' ), 'none' );
				return;
			}
			echo esc_html( $profile['usage_label'] );

			return;
		}
		if ( 1 === $usage_total && 1 === count( $usage_packages ) && is_array( $usage_packages[0] ) ) {
			$render_credential_package_item( $usage_packages[0] );

			return;
		}
		$usage_omitted = max( 0, $usage_total - count( $usage_packages ) );
		?>
		<details class="ran-booster-usage-disclosure">
			<summary><?php echo esc_html( $profile['usage_label'] ); ?></summary>
			<ul class="ran-booster-usage-disclosure__list">
				<?php
				foreach ( $usage_packages as $package_usage ) {
					if ( is_array( $package_usage ) ) {
						?>
						<li><?php $render_credential_package_item( $package_usage ); ?></li>
						<?php
					}
				}
				if ( 0 < $usage_omitted ) {
					?>
					<li class="ran-booster-usage-disclosure__omitted"><?php echo esc_html( sprintf( /* translators: %d is the number of additional packages not listed. */ _n( '%d more package', '%d more packages', $usage_omitted, 'ran-booster' ), $usage_omitted ) ); ?></li>
				<?php } ?>
			</ul>
		</details>
		<?php
		return;
	}

	if ( 'health' === $column ) {
		$credential_health_id        = (string) $profile['id'];
		$credential_health_label     = (string) $profile['health_label'];
		$credential_health_label_oob = false;
		require __DIR__ . '/../provider-credential-health-label.php';
		return;
	}

	if ( 'result' === $column ) {
		if ( $credential_authority_held && ! empty( $profile['configured'] ) && ! empty( $provider['capabilities']['credentials'] ) ) {
			$credential_health_id          = (string) $profile['id'];
			$feedback                      = $credential_feedback_for( $profile );
			$credential_validation_message = $feedback['message'];
			$credential_validation_error   = $feedback['error'];
			require __DIR__ . '/../provider-credential-health.php';
		}
		return;
	}

	$usage                = $profile['usage'];
	$usage_available      = ! empty( $usage['available'] );
	$usage_total          = $usage_available ? (int) ( $usage['total'] ?? 0 ) : 0;
	$holds_public_lookup  = ! empty( $profile['public_lookup_default'] );
	$has_other_credential = array() !== array_filter(
		$credential_replacement_options,
		static fn ( array $candidate ): bool => ( $candidate['id'] ?? '' ) !== ( $profile['id'] ?? '' )
	);
	$can_swap_consumers   = $credential_authority_held && ! $credentials_read_only && ! $storage_unavailable && $usage_available
		&& $has_other_credential && ( $usage_total > 0 || $holds_public_lookup );
	$expiry_stage         = is_array( $profile['expiry_status'] ?? null ) && is_string( $profile['expiry_status']['stage'] ?? null )
		? $profile['expiry_status']['stage']
		: '';
	$can_replace_token    = $credential_authority_held && ! $credentials_read_only && ! empty( $profile['editable'] )
		&& in_array( $expiry_stage, array( 'expired', 'urgent', 'warning' ), true );
	$usage_template_id    = 'ran-booster-delete-credential-usage-' . (string) $profile['profile_index'];
	$render_usage_list    = static function () use ( $usage, $usage_template_id, $confirm_package_labels ): void {
		$package_labels = $confirm_package_labels( $usage['packages'] );
		?>
		<template id="<?php echo esc_attr( $usage_template_id ); ?>">
			<ul class="ran-booster-delete-credential-package-list">
				<?php foreach ( $usage['packages'] as $package_index => $package_usage ) { ?>
					<?php $package_label = $package_labels[ $package_index ] ?? $package_usage['identifier']; ?>
					<li class="ran-booster-delete-credential-package-list__item">
						<?php if ( null !== $package_usage['edit_url'] ) { ?>
							<a class="ran-booster-delete-credential-package-link" href="<?php echo esc_url( $package_usage['edit_url'] ); ?>"><?php echo esc_html( $package_label ); ?></a>
						<?php } else { ?>
							<span class="ran-booster-delete-credential-package-link ran-booster-delete-credential-package-link--unavailable"><?php echo esc_html( $package_label ); ?><?php echo empty( $package_usage['installed'] ) ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
						<?php } ?>
					</li>
				<?php } ?>
			</ul>
		</template>
		<?php
	};
	$swap_credential_url = add_query_arg(
		array(
			'ran_booster_confirm' => 'swap-credential',
			'confirm_id'          => $profile['id'],
		),
		$credential_delete_base
	);
	$render_swap_link    = static function () use ( $profile, $provider, $swap_credential_url, $usage_total, $usage_template_id, $holds_public_lookup ): void {
		$swap_nonce = wp_create_nonce(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'swap-access-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<a href="<?php echo esc_url( $swap_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-swap-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $swap_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="<?php echo esc_attr( (string) $usage_total ); ?>" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo $holds_public_lookup ? '1' : '0'; ?>"><?php esc_html_e( 'Swap consumers', 'ran-booster' ); ?></a>
		<?php
	};
	$render_access_link = static function ( string $url, string $label, bool $require_secret ) use ( $profile, $provider ): void {
		$edit_nonce = wp_create_nonce(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'save-access-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-credential-modal' ); ?>" data-modal="access"<?php echo $require_secret ? ' data-require-secret="1"' : ''; ?> data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $edit_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-kind="<?php echo esc_attr( $profile['kind'] ); ?>" data-configuration="<?php echo esc_attr( $profile['configuration_json'] ); ?>" data-expires-on="<?php echo esc_attr( $profile['expiry']['manual_expires_on'] ?? '' ); ?>" data-provider-expires-on="<?php echo esc_attr( $profile['provider_expires_on'] ); ?>" data-self-destruct="<?php echo ! empty( $profile['self_destruct'] ) ? '1' : '0'; ?>" data-destroy-on="<?php echo esc_attr( $profile['destroy_on'] ?? '' ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php
	};
	if ( $credential_authority_held && $profile['configured'] && $provider['capabilities']['credentials'] ) {
		?>
		<form method="post" action="" class="ran-booster-inline-form" data-ran-booster-enhanced-mutation data-ran-booster-credential-validation data-ran-booster-error-target="#ran-booster-credential-validation-error-<?php echo esc_attr( $profile['id'] ); ?>" hx-post="" hx-target="#ran-booster-credential-validation-error-<?php echo esc_attr( $profile['id'] ); ?>" hx-swap="outerHTML" hx-sync="this:drop">
		<?php
		\RAN\Admin\Component\NonceField::print(
			\RAN\Admin\ProviderProfileAdminController::nonce_action(
				'validate-access-profile',
				(string) $provider['code'],
				(string) $profile['id']
			)
		);
		?>
		<input type="hidden" name="ran_booster[action]" value="validate-access-profile"><input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $profile['id'] ); ?>"><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Validating…', 'ran-booster' ); ?>"><?php esc_html_e( 'Validate', 'ran-booster' ); ?></button></form>
		<?php
	}
	if ( ! $profile['editable'] ) {
		if ( $can_swap_consumers ) {
			$render_swap_link();
			$render_usage_list();
		}
		?>
		<span class="description"><?php esc_html_e( 'Managed by deployment configuration', 'ran-booster' ); ?></span>
		<?php
		return;
	}
	if ( ! $credential_authority_held ) {
		return;
	}
	if ( $credentials_read_only ) {
		?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Edit', 'ran-booster' ); ?></button><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' ) ); ?>" disabled aria-disabled="true" aria-describedby="<?php echo esc_attr( $file_mods_notice_id ); ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
		<?php
		return;
	}
	$delete_credential_url = add_query_arg(
		array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => $profile['id'],
		),
		$credential_delete_base
	);
	if ( $can_replace_token ) {
		$render_access_link(
			add_query_arg(
				array(
					'replace_credential' => $profile['id'],
					'require_secret'     => '1',
				),
				$credentials_url
			) . '#ran-booster-credential-editor',
			__( 'Replace token', 'ran-booster' ),
			true
		);
	}
	$render_access_link(
		add_query_arg( 'replace_credential', $profile['id'], $credentials_url ) . '#ran-booster-credential-editor',
		__( 'Edit', 'ran-booster' ),
		false
	);
	if ( $can_swap_consumers ) {
		$render_swap_link();
	}
	$delete_credential_nonce = wp_create_nonce(
		\RAN\Admin\ProviderProfileAdminController::nonce_action(
			'delete-access-profile',
			(string) $provider['code'],
			(string) $profile['id']
		)
	);
	if ( $usage_available ) {
		?>
		<a href="<?php echo esc_url( $delete_credential_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline', false, true ) . ' ran-booster-open-delete-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $delete_credential_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="<?php echo esc_attr( (string) $usage['total'] ); ?>" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo $holds_public_lookup ? '1' : '0'; ?>"><?php esc_html_e( 'Delete', 'ran-booster' ); ?></a>
	<?php } else { ?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' ) . ' ran-booster-open-delete-credential-modal' ); ?>" data-id="<?php echo esc_attr( $profile['id'] ); ?>" data-nonce="<?php echo esc_attr( $delete_credential_nonce ); ?>" data-label="<?php echo esc_attr( $profile['label'] ); ?>" data-usage-total="" data-usage-listed="<?php echo esc_attr( (string) $profile['usage_listed'] ); ?>" data-usage-template="<?php echo esc_attr( $usage_template_id ); ?>" data-public-lookup-default="<?php echo $holds_public_lookup ? '1' : '0'; ?>" aria-haspopup="dialog" aria-controls="ran-booster-delete-access-modal" <?php disabled( true ); ?>><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
		<?php
	}
	$render_usage_list();
};
$render_credential_toolbar = static function () use ( $provider, $provider_list_action_url, $provider_list_state, $credential_scopes ): void {
	?>
	<form class="ran-booster-provider-list-controls" method="get" action="<?php echo esc_url( $provider_list_action_url ); ?>">
		<input type="hidden" name="page" value="ran-booster"><input type="hidden" name="tab" value="<?php echo esc_attr( $provider['code'] ); ?>"><input type="hidden" name="view" value="credentials">
		<input type="hidden" name="orderby" value="<?php echo esc_attr( $provider_list_state['orderby'] ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( $provider_list_state['order'] ); ?>"><input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $provider_list_state['per_page'] ); ?>">
		<div>
			<label class="screen-reader-text" for="ran-booster-credential-kind-filter"><?php esc_html_e( 'Filter by credential type', 'ran-booster' ); ?></label>
			<select id="ran-booster-credential-kind-filter" name="kind"><option value=""><?php esc_html_e( 'All credential types', 'ran-booster' ); ?></option>
			<?php foreach ( $provider['credential_kinds'] as $kind ) { ?>
				<option value="<?php echo esc_attr( $kind['code'] ); ?>" <?php selected( $kind['code'], $provider_list_state['kind'] ); ?>><?php echo esc_html( $kind['label'] ); ?></option><?php } ?></select>
			<label class="screen-reader-text" for="ran-booster-credential-scope-filter"><?php esc_html_e( 'Filter by scope', 'ran-booster' ); ?></label>
			<select id="ran-booster-credential-scope-filter" name="scope"><option value=""><?php esc_html_e( 'All scopes', 'ran-booster' ); ?></option>
			<?php foreach ( $credential_scopes as $scope_key => $scope_label ) { ?>
				<option value="<?php echo esc_attr( $scope_key ); ?>" <?php selected( $scope_key, $provider_list_state['scope'] ); ?>><?php echo esc_html( $scope_label ); ?></option><?php } ?></select>
		</div>
		<div><label class="screen-reader-text" for="ran-booster-credential-search"><?php esc_html_e( 'Search credentials', 'ran-booster' ); ?></label><input id="ran-booster-credential-search" type="search" name="s" value="<?php echo esc_attr( $provider_list_state['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search credentials…', 'ran-booster' ); ?>"><button class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button></div>
	</form>
	<?php
};
$credential_filters_active = '' !== (string) ( $provider_list_state['kind'] ?? '' )
	|| '' !== (string) ( $provider_list_state['scope'] ?? '' )
	|| '' !== (string) ( $provider_list_state['search'] ?? '' );
$credential_empty_message  = $credential_filters_active
	? __( 'No credentials match the current filters.', 'ran-booster' )
	: __( 'No credentials are saved for this Git provider. An expired credential with automatic removal enabled is deleted automatically; use Add credential to save a replacement.', 'ran-booster' );
$provider_management_table_renderer->render(
	\RAN\Admin\Component\ProviderManagementTableRenderer::ACCESS,
	$credential_list['rows'],
	$credential_empty_message,
	$render_credential_cell,
	$credential_sort_urls,
	$credential_pagination,
	$credential_result_visibility,
	$render_credential_toolbar,
	$credential_has_details
);
