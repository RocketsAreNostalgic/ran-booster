<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Transporter Blueprint import review partial rendering display-safe package and credential rows.
 *
 * @var list<array<string, mixed>> $portability_review_rows
 * @var list<array<string, mixed>> $portability_credential_rows
 * @var list<int>|null             $portability_selected_rows
 * @var list<int>|null             $portability_offered_rows
 * @var int|null                   $portability_next_review_start
 * @var int|null                   $portability_current_review_start
 * @var string|null                $portability_review_credentials_digest
 */

defined( 'WPINC' ) || die;

// This partial receives display-safe rows from the portability controller.
$portability_provider_extensions       = isset( $provider_extensions ) && is_array( $provider_extensions ) ? $provider_extensions : array();
$portability_review_provider_extension = static function ( string $provider_code ) use ( $portability_provider_extensions ): ?\RAN\Extension\ExtensionMetadata {
	if ( '' !== $provider_code
		&& ( $portability_provider_extensions[ $provider_code ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata ) {
		return $portability_provider_extensions[ $provider_code ];
	}

	return null;
};

$portability_action_labels        = array(
	'install'   => array( __( 'Ready to install', 'ran-booster' ), __( 'Install package', 'ran-booster' ) ),
	'adopt'     => array( __( 'Available to connect', 'ran-booster' ), __( 'Connect with Booster', 'ran-booster' ) ),
	'managed'   => array( __( 'Already managed', 'ran-booster' ), __( 'No change', 'ran-booster' ) ),
	'protected' => array( __( 'Protected', 'ran-booster' ), __( 'Leave unchanged', 'ran-booster' ) ),
	'blocked'   => array( __( 'Blocked', 'ran-booster' ), __( 'Cannot apply', 'ran-booster' ) ),
);
$portability_action_pills         = array(
	'install'   => 'ok',
	'adopt'     => 'info',
	'managed'   => 'ok',
	'protected' => 'warning',
	'blocked'   => 'error',
);
$portability_comparison_labels    = array(
	'absent'      => __( 'Not installed on this site.', 'ran-booster' ),
	'unmanaged'   => __( 'Installed; not managed by Booster.', 'ran-booster' ),
	'matching'    => __( 'Settings match the Blueprint.', 'ran-booster' ),
	'different'   => __( 'Settings differ from the Blueprint.', 'ran-booster' ),
	'unavailable' => __( 'Booster could not compare this site’s settings with the Blueprint.', 'ran-booster' ),
);
$portability_configuration_labels = array(
	'provider'               => __( 'Git provider', 'ran-booster' ),
	'provider_repository_id' => __( 'Repository identity', 'ran-booster' ),
	'repository'             => __( 'Repository', 'ran-booster' ),
	'kind'                   => __( 'Source', 'ran-booster' ),
	'branch'                 => __( 'Branch', 'ran-booster' ),
	'subdirectory'           => __( 'Subdirectory', 'ran-booster' ),
	'channel'                => __( 'Release track', 'ran-booster' ),
	'package_root'           => __( 'Package folder', 'ran-booster' ),
	'metadata_file'          => __( 'Metadata file', 'ran-booster' ),
);
$portability_selection_labels     = array(
	'commit'          => __( 'Commit', 'ran-booster' ),
	'release_id'      => __( 'Release identity', 'ran-booster' ),
	'tag'             => __( 'Release tag', 'ran-booster' ),
	'version'         => __( 'Version', 'ran-booster' ),
	'artifact_id'     => __( 'Artifact identity', 'ran-booster' ),
	'artifact_sha256' => __( 'Artifact SHA-256', 'ran-booster' ),
	'artifact_size'   => __( 'Artifact size (bytes)', 'ran-booster' ),
);
$portability_requirement_labels   = array(
	'requires_php'       => __( 'PHP minimum', 'ran-booster' ),
	'requires_wordpress' => __( 'WordPress minimum', 'ran-booster' ),
);
$portability_requirement_states   = array(
	'passed'       => __( 'Declared minimum met', 'ran-booster' ),
	'failed'       => __( 'Declared minimum not met', 'ran-booster' ),
	'not_supplied' => __( 'Observation not supplied', 'ran-booster' ),
	'not_declared' => __( 'No minimum declared', 'ran-booster' ),
	'not_checked'  => __( 'Not checked', 'ran-booster' ),
);
$portability_dependency_states    = array(
	'active'     => __( 'Installed and active', 'ran-booster' ),
	'inactive'   => __( 'Installed but inactive', 'ran-booster' ),
	'present'    => __( 'Parent theme installed', 'ran-booster' ),
	'selected'   => __( 'Selected; installation and activation not verified.', 'ran-booster' ),
	'omitted'    => __( 'Outside the selected set', 'ran-booster' ),
	'missing'    => __( 'Not installed, not selected.', 'ran-booster' ),
	'unresolved' => __( 'Local status could not be resolved', 'ran-booster' ),
);
$portability_review_rows          = is_array( $portability_review_rows ?? null )
	? array_values(
		array_filter(
			$portability_review_rows,
			static fn( mixed $row ): bool => is_array( $row ) && isset( $portability_action_labels[ $row['action'] ?? '' ] )
		)
	)
	: array();
$portability_inline_link_html     = array(
	'a' => array(
		'href' => true,
	),
);
$portability_credential_rows      = is_array( $portability_credential_rows ?? null )
	? array_values( array_filter( $portability_credential_rows, 'is_array' ) )
	: array();
$portability_adopt_reason         = static fn( array $row ): string => 'adopt' === $row['action'] && is_string( $row['adopt_unavailable_reason'] ?? null )
	? $row['adopt_unavailable_reason']
	: '';
$portability_row_selectable       = static fn( array $row ): bool => true === ( $row['credential_recovery'] ?? false )
	|| 'install' === $row['action']
	|| ( 'adopt' === $row['action'] && '' === $portability_adopt_reason( $row ) );
$portability_actionable_rows      = array_filter(
	$portability_review_rows,
	$portability_row_selectable
);
$has_actionable_rows              = array() !== $portability_actionable_rows;
$portability_review_count         = count( $portability_review_rows );
$portability_selected_rows        = is_array( $portability_selected_rows ?? null )
	? array_values( array_filter( $portability_selected_rows, 'is_int' ) )
	: null;
$portability_offered_rows         = is_array( $portability_offered_rows ?? null )
	? array_values( array_filter( $portability_offered_rows, 'is_int' ) )
	: null;
$portability_row_is_selected      = static fn( int $row_index, array $row ): bool => $portability_row_selectable( $row )
	&& ( null === $portability_selected_rows
		|| ( null !== $portability_offered_rows && ! in_array( $row_index, $portability_offered_rows, true ) )
		? 'adopt' !== $row['action']
		: in_array( $row_index, $portability_selected_rows, true ) );
$portability_review_selected      = count(
	array_filter(
		$portability_review_rows,
		static fn( array $row, int $row_index ): bool => $portability_row_is_selected( $row_index, $row ),
		ARRAY_FILTER_USE_BOTH
	)
);
$all_actionable_selected          = $has_actionable_rows && count( $portability_actionable_rows ) === $portability_review_selected;
$has_credential_decisions         = array() !== array_filter(
	$portability_credential_rows,
	static fn( array $credential ): bool => (bool) ( $credential['decision_required'] ?? true )
);
$portability_trust_notices        = array();
if ( is_array( $non_bundled_provider_trust_notices ?? null ) ) {
	foreach ( $non_bundled_provider_trust_notices as $trust_notice ) {
		if ( is_string( $trust_notice ) && '' !== $trust_notice ) {
			$portability_trust_notices[ $trust_notice ] = $trust_notice;
		}
	}
}
$portability_trust_clause         = implode( ' ', array_values( $portability_trust_notices ) );
$portability_lookup_rows          = array_filter( $portability_credential_rows, static fn( array $credential ): bool => 'lookup' === ( $credential['role'] ?? null ) );
$portability_credential_rows      = array_diff_key( $portability_credential_rows, $portability_lookup_rows );
$portability_trust_in_credentials = ( array() !== $portability_credential_rows || array() !== $portability_lookup_rows ) && $has_credential_decisions;
// A narrow credential refresh also swaps the lookup cards, so their current setting and saved choices stay live.
$portability_lookup_oob            = implode( ',', array_map( static fn( array $lookup ): string => '#ran-booster-portability-credentials-lookup-' . max( 0, (int) ( $lookup['ordinal'] ?? 0 ) ), $portability_lookup_rows ) );
$portability_ajax_url              = wp_make_link_relative( admin_url( 'admin-ajax.php' ) );
$portability_refresh_include       = '[data-portability-preview], [data-portability-review] [data-portability-credential-action]:checked, [data-portability-review] [data-portability-credential-target]:not(:disabled), [data-portability-review] [data-portability-target-credential], [data-portability-review] [data-portability-lookup-action]:checked, [data-portability-review] [data-portability-lookup-target]:not(:disabled), [data-portability-review] [data-portability-select]:checked, [data-portability-review] [data-portability-review-state]';
$portability_refresh_current_start = isset( $portability_current_review_start ) && is_int( $portability_current_review_start ) && $portability_current_review_start > 0 ? $portability_current_review_start : null;
$portability_print_refresh_attrs   = static function () use ( $portability_ajax_url, $portability_refresh_include, $portability_lookup_oob, $portability_refresh_current_start ): void {
	echo ' data-portability-credential-refresh hx-post="' . esc_url( $portability_ajax_url ) . '" hx-trigger="change delay:150ms" hx-include="' . esc_attr( $portability_refresh_include ) . '" hx-encoding="multipart/form-data" hx-target="#ran-booster-portability-package-review" hx-select="#ran-booster-portability-package-review"';
	if ( '' !== $portability_lookup_oob ) {
		echo ' hx-select-oob="' . esc_attr( $portability_lookup_oob ) . '"';
	}
	if ( null !== $portability_refresh_current_start ) {
		echo ' hx-vals="' . esc_attr( (string) wp_json_encode( array( 'review_start' => (string) $portability_refresh_current_start ) ) ) . '"';
	}
	echo ' hx-swap="outerHTML show:none" hx-sync="[data-portability-preview]:replace" hx-indicator="#ran-booster-portability-review-progress"';
};

?>
<?php if ( ! empty( $portability_requirements_summary ) ) : ?>
	<?php ob_start(); ?>
		<p><?php esc_html_e( 'Minimum versions reported for all packages in this Blueprint, including packages you have not selected. These reports do not guarantee compatibility.', 'ran-booster' ); ?></p>
		<ul>
		<?php foreach ( $portability_requirements_summary as $field => $floor ) : ?>
			<li>
			<?php
				printf(
					/* translators: 1: bold environment label, 2: code-styled declared minimum, 3: number of packages declaring a minimum, 4: number with no declaration, 5: number missing observations. */
					esc_html__( '%1$s: %2$s. Declared: %3$d; not declared: %4$d; missing observations: %5$d.', 'ran-booster' ),
					'<strong>' . esc_html( $portability_requirement_labels[ $field ] ?? $field ) . '</strong>',
					'<code>' . esc_html( $floor['minimum'] ?? __( 'Unknown', 'ran-booster' ) ) . '</code>',
					(int) $floor['declared'],
					(int) $floor['not_declared'],
					(int) $floor['missing']
				);
			?>
			</li>
		<?php endforeach; ?>
		</ul>
	<?php
	\RAN\Admin\Component\AdminDisclosure::print(
		'transporter-blueprint-requirements',
		__( 'Minimum requirements', 'ran-booster' ),
		(string) ob_get_clean(),
		array(
			'classes'      => array( 'ran-booster-portability__package-details', 'ran-booster-portability__blueprint-requirements' ),
			'body_classes' => array( 'ran-booster-portability__details-body' ),
		)
	);
	?>
<?php endif; ?>
<?php if ( array() !== $portability_credential_rows || array() !== $portability_lookup_rows ) : ?>
	<section class="ran-booster-portability__credential-review" aria-labelledby="ran-booster-portability-credentials-heading">
		<h5 id="ran-booster-portability-credentials-heading" class="ran-booster-portability__subsection-title ran-booster-portability__credentials-title"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( 'key', 'ran-booster-icon--muted', 14 ); ?><span><?php esc_html_e( 'Repository credentials', 'ran-booster' ); ?></span></span></h5>
		<?php if ( $has_credential_decisions ) : ?>
			<p class="description"><strong><?php esc_html_e( 'Before you continue:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'For each repository, Booster checks access with the credential you choose only. Broader permissions are unassessed.', 'ran-booster' ); ?><?php if ( '' !== $portability_trust_clause ) : ?>
				<span data-ran-booster-provider-trust-notice><?php echo esc_html( $portability_trust_clause ); ?></span>
			<?php endif; ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'This Blueprint includes repository credentials, but none are needed for package changes on this site.', 'ran-booster' ); ?></p>
		<?php endif; ?>
	<div class="ran-booster-portability__credential-list">
	<?php foreach ( $portability_credential_rows as $credential ) : ?>
		<?php
		$ordinal           = max( 0, (int) ( $credential['ordinal'] ?? 0 ) );
		$credential_action = is_string( $credential['action'] ?? null ) ? $credential['action'] : '';
		$decision_required = (bool) ( $credential['decision_required'] ?? true );
		$packages          = array_values( array_filter( (array) ( $credential['packages'] ?? array() ), 'is_array' ) );
		$package_count     = count( $packages );
		$proposed_count    = max( 0, (int) ( $credential['proposed_count'] ?? 0 ) );
		$recovery_count    = max( 0, (int) ( $credential['recovery_count'] ?? 0 ) );
		$package_label     = sprintf(
			/* translators: %d: number of packages using the credential. */
			_nx( '%d package', '%d packages', $package_count, 'Packages using a credential', 'ran-booster' ),
			$package_count
		);
		$recovery_label = sprintf(
			/* translators: %d: number of already-managed packages eligible for credential-only recovery. */
			_n( '%d managed package', '%d managed packages', $recovery_count, 'ran-booster' ),
			$recovery_count
		);
		$package_summary = 0 < $recovery_count && 0 === $proposed_count
			? sprintf(
				/* translators: 1: total package count label, 2: managed package count label. */
				__( 'Used by %1$s; credential recovery is available for %2$s', 'ran-booster' ),
				$package_label,
				$recovery_label
			)
			: ( $decision_required
			? sprintf(
				/* translators: 1: total package count label, 2: proposed package change count label. */
				__( 'Used by %1$s; %2$s', 'ran-booster' ),
				$package_label,
				sprintf(
					/* translators: %d: number of proposed package changes. */
					_n( '%d package may change', '%d packages may change', $proposed_count, 'ran-booster' ),
					$proposed_count
				)
			)
			: sprintf(
				/* translators: %s: unchanged package count label. */
				__( 'Used by %s; all unchanged', 'ran-booster' ),
				$package_label
			) );
		$target_choices = is_array( $credential['target_choices'] ?? null ) ? array_slice( $credential['target_choices'], 0, 50 ) : array();
		$description_id = 'ran-booster-portability-credential-description-' . $ordinal;
		$target_id      = 'ran-booster-portability-credential-target-' . $ordinal;
		?>
		<fieldset class="ran-booster-portability__credential-row ran-booster-portability__credential-card" data-portability-credential-group data-portability-credential-ordinal="<?php echo esc_attr( (string) $ordinal ); ?>">
			<legend class="screen-reader-text"><?php echo esc_html( (string) ( $credential['provider_label'] ?? '' ) ); ?> — <?php echo esc_html( (string) ( $credential['label'] ?? '' ) ); ?></legend>
			<div class="ran-booster-portability__credential-heading">
				<h6 class="ran-booster-portability__credential-name"><?php echo esc_html( (string) ( $credential['label'] ?? '' ) ); ?></h6>
				<span class="screen-reader-text"><?php esc_html_e( 'Git provider:', 'ran-booster' ); ?> </span>
				<?php
				\RAN\Admin\Component\AdminIcon::print_provider(
					$portability_review_provider_extension( (string) ( $credential['provider'] ?? '' ) ),
					'ran-booster-icon--muted',
					14,
					true
				);
				\RAN\Admin\Component\StatusBadge::print_intent( (string) ( $credential['provider_label'] ?? '' ), 'none', array( 'class' => 'ran-booster-portability__credential-provider' ) );
				?>
				<?php if ( '' !== (string) ( $credential['kind'] ?? '' ) ) : ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Credential type:', 'ran-booster' ); ?> </span>
					<?php
					\RAN\Admin\Component\StatusBadge::print_intent( (string) ( $credential['kind_label'] ?? $credential['kind'] ), 'none', array( 'class' => 'ran-booster-portability__credential-kind' ) );
					?>
				<?php endif; ?>
			</div>
			<span id="<?php echo esc_attr( $description_id ); ?>" class="screen-reader-text"><?php echo esc_html( $package_summary ); ?>.</span>
			<?php ob_start(); ?>
				<ul>
			<?php foreach ( $packages as $package ) : ?>
				<li><span><?php echo esc_html( (string) ( $package['name'] ?? '' ) ); ?></span> <span class="description"><?php echo esc_html( (string) ( $package['type'] ?? '' ) ); ?></span></li>
			<?php endforeach; ?>
				</ul>
			<?php
			\RAN\Admin\Component\AdminDisclosure::print(
				'transporter-credential-packages',
				$package_summary,
				(string) ob_get_clean(),
				array( 'classes' => array( 'ran-booster-portability__credential-packages' ) )
			);
			?>

			<?php if ( $decision_required ) : ?>
				<div class="ran-booster-portability__credential-actions">
					<div class="ran-booster-portability__credential-action">
						<label>
							<input type="radio" name="credential_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][action]" value="import" data-portability-credential-action aria-describedby="<?php echo esc_attr( $description_id ); ?>"<?php $portability_print_refresh_attrs(); ?><?php checked( 'import', $credential_action ); ?>>
							<span><strong><?php esc_html_e( 'Import this credential', 'ran-booster' ); ?></strong><span class="description"><?php esc_html_e( 'Adds the credential from this Blueprint. Already-managed packages keep their saved credential.', 'ran-booster' ); ?></span></span>
						</label>
					</div>
					<?php if ( 0 < $proposed_count ) : ?>
					<div class="ran-booster-portability__credential-action ran-booster-portability__credential-action--target">
						<label>
							<input type="radio" name="credential_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][action]" value="target" data-portability-credential-action aria-describedby="<?php echo esc_attr( $description_id ); ?>"<?php checked( 'target', $credential_action ); ?><?php disabled( array() === $target_choices ); ?>>
							<span><strong><?php esc_html_e( 'Use a saved credential', 'ran-booster' ); ?></strong><span class="description"><?php esc_html_e( 'Connect these packages to a saved credential on this site.', 'ran-booster' ); ?></span></span>
						</label>
						<?php if ( array() !== $target_choices ) : ?>
							<div class="ran-booster-portability__credential-target">
								<label for="<?php echo esc_attr( $target_id ); ?>"><?php esc_html_e( 'Saved credential', 'ran-booster' ); ?></label>
								<select id="<?php echo esc_attr( $target_id ); ?>" name="credential_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][target_id]" data-portability-credential-target<?php $portability_print_refresh_attrs(); ?>>
									<option value=""><?php esc_html_e( 'Choose a saved credential', 'ran-booster' ); ?></option>
									<?php foreach ( $target_choices as $choice ) : ?>
										<?php if ( is_array( $choice ) ) : ?>
											<option value="<?php echo esc_attr( (string) ( $choice['id'] ?? '' ) ); ?>"<?php selected( (string) ( $credential['target_id'] ?? '' ), (string) ( $choice['id'] ?? '' ) ); ?>><?php echo esc_html( (string) ( $choice['label'] ?? '' ) ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</div>
						<?php else : ?>
							<p class="description ran-booster-portability__credential-unavailable"><?php esc_html_e( 'No saved credentials are available for this Git provider.', 'ran-booster' ); ?></p>
						<?php endif; ?>
					</div>
					<?php endif; ?>
					<div class="ran-booster-portability__credential-action">
						<label>
							<input type="radio" name="credential_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][action]" value="leave" data-portability-credential-action aria-describedby="<?php echo esc_attr( $description_id ); ?>"<?php $portability_print_refresh_attrs(); ?><?php checked( 'leave', $credential_action ); ?>>
							<span><strong><?php esc_html_e( 'Leave these packages unchanged', 'ran-booster' ); ?></strong><span class="description"><?php esc_html_e( 'Do not install, connect or import.', 'ran-booster' ); ?></span></span>
						</label>
					</div>
				</div>
			<?php else : ?>
				<div class="ran-booster-portability__credential-decision-state">
					<strong><?php esc_html_e( 'No action needed', 'ran-booster' ); ?></strong>
					<span class="description"><?php esc_html_e( 'Packages stay unchanged; no credential is imported.', 'ran-booster' ); ?></span>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $credential['settings_url'] ) ) : ?>
				<div class="ran-booster-portability__credential-footer">
					<a href="<?php echo esc_url( $credential['settings_url'] ); ?>"><?php esc_html_e( 'Manage repository credentials', 'ran-booster' ); ?></a>
				</div>
			<?php endif; ?>
		</fieldset>
	<?php endforeach; ?>
	<?php foreach ( $portability_lookup_rows as $lookup ) : ?>
		<?php
		$ordinal                = max( 0, (int) ( $lookup['ordinal'] ?? 0 ) );
		$current_id             = (string) ( $lookup['current_id'] ?? '' );
		$current_label          = '' !== (string) ( $lookup['current_label'] ?? '' ) ? (string) $lookup['current_label'] : __( 'Unavailable saved credential', 'ran-booster' );
		$import_unavailable     = ! empty( $lookup['import_unavailable'] );
		$storage_settings_url   = is_string( $lookup['storage_settings_url'] ?? null ) ? $lookup['storage_settings_url'] : '';
		$selected_lookup_action = is_string( $lookup['action'] ?? null ) && '' !== $lookup['action'] ? $lookup['action'] : 'leave';
		if ( $import_unavailable && 'import' === $selected_lookup_action ) {
			$selected_lookup_action = 'leave';
		}
		$selected_lookup_target_id = (string) ( $lookup['target_id'] ?? '' );
		$target_choices            = is_array( $lookup['target_choices'] ?? null ) ? $lookup['target_choices'] : array();
		if ( 'target' === $selected_lookup_action && ! in_array( $selected_lookup_target_id, array_column( $target_choices, 'id' ), true ) ) {
			$selected_lookup_action    = 'leave';
			$selected_lookup_target_id = '';
		}
		$target_id                = 'ran-booster-portability-credential-lookup-target-' . $ordinal;
		$import_unavailable_id    = 'ran-booster-portability-credential-lookup-storage-' . $ordinal;
		$ajax_lookup_review_nonce = ! empty( $lookup['decision_required'] ) && is_string( $lookup['lookup_review_nonce'] ?? null )
			? $lookup['lookup_review_nonce']
			: '';
		// The target keeps its lookup setting unless the reviewer chooses otherwise.
		$lookup_actions = '' === $current_id
			? array(
				'import' => __( 'Import this credential', 'ran-booster' ),
				'target' => __( 'Use a saved credential', 'ran-booster' ),
				'leave'  => __( 'Leave unset', 'ran-booster' ),
			)
			: array(
				/* translators: %s: label of the saved credential public repository lookup uses now. */
				'leave'  => sprintf( __( 'Keep current: %s', 'ran-booster' ), $current_label ),
				'import' => __( 'Replace with this credential', 'ran-booster' ),
				'target' => __( 'Replace with a saved credential', 'ran-booster' ),
			);
		?>
		<fieldset id="ran-booster-portability-credentials-lookup-<?php echo esc_attr( (string) $ordinal ); ?>" class="ran-booster-portability__credential-row ran-booster-portability__credential-card" data-portability-lookup data-portability-lookup-ordinal="<?php echo esc_attr( (string) $ordinal ); ?>" data-portability-lookup-current="<?php echo esc_attr( $current_id ); ?>" data-portability-credential-provider="<?php echo esc_attr( (string) ( $lookup['provider'] ?? '' ) ); ?>" data-portability-package-type="<?php esc_attr_e( 'Public repository lookup', 'ran-booster' ); ?>" data-portability-package-name="<?php echo esc_attr( (string) ( $lookup['label'] ?? '' ) ); ?>"
		<?php
		if ( '' !== $ajax_lookup_review_nonce ) :
			?>
			data-portability-lookup-review-nonce="<?php echo esc_attr( $ajax_lookup_review_nonce ); ?>"<?php endif; ?>>
			<legend class="screen-reader-text"><?php echo esc_html( (string) ( $lookup['provider_label'] ?? '' ) ); ?> — <?php esc_html_e( 'Public repository lookup', 'ran-booster' ); ?></legend>
			<div class="ran-booster-portability__credential-heading">
				<h6 class="ran-booster-portability__credential-name"><?php esc_html_e( 'Public repository lookup', 'ran-booster' ); ?></h6>
				<span class="screen-reader-text"><?php esc_html_e( 'Git provider:', 'ran-booster' ); ?> </span>
				<?php
				\RAN\Admin\Component\AdminIcon::print_provider(
					$portability_review_provider_extension( (string) ( $lookup['provider'] ?? '' ) ),
					'ran-booster-icon--muted',
					14,
					true
				);
				\RAN\Admin\Component\StatusBadge::print_intent( (string) ( $lookup['provider_label'] ?? '' ), 'none', array( 'class' => 'ran-booster-portability__credential-provider' ) );
				?>
			</div>
			<p class="description"><?php echo esc_html( (string) ( $lookup['label'] ?? '' ) ); ?></p>
			<?php if ( empty( $lookup['decision_required'] ) ) : ?>
				<div class="ran-booster-portability__credential-decision-state">
					<strong><?php esc_html_e( 'Unavailable', 'ran-booster' ); ?></strong>
					<span class="description"><?php esc_html_e( 'Public repository lookup is unavailable for this Git provider on this site.', 'ran-booster' ); ?></span>
				</div>
			<?php else : ?>
				<?php $lookup_review_nonce = is_string( $lookup['review_nonce'] ?? null ) ? $lookup['review_nonce'] : ''; ?>
				<?php if ( '' !== $lookup_review_nonce ) : ?>
					<input type="hidden" name="lookup_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][review_nonce]" value="<?php echo esc_attr( $lookup_review_nonce ); ?>">
				<?php endif; ?>
				<div class="ran-booster-portability__credential-actions">
					<?php foreach ( $lookup_actions as $lookup_action => $lookup_label ) : ?>
						<?php
						$import_action_unavailable = 'import' === $lookup_action && $import_unavailable;
						$action_disabled           = $import_action_unavailable || ( 'target' === $lookup_action && array() === $target_choices );
						?>
					<div class="ran-booster-portability__credential-action<?php echo 'target' === $lookup_action ? ' ran-booster-portability__credential-action--target' : ''; ?>">
						<label>
							<input id="ran-booster-portability-credential-lookup-<?php echo esc_attr( (string) $ordinal ); ?>-action-<?php echo esc_attr( $lookup_action ); ?>" type="radio" name="lookup_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][action]" value="<?php echo esc_attr( $lookup_action ); ?>" data-portability-lookup-action<?php checked( $selected_lookup_action, $lookup_action ); ?><?php disabled( $action_disabled ); ?>
							<?php
							if ( $import_action_unavailable ) :
								?>
								aria-describedby="<?php echo esc_attr( $import_unavailable_id ); ?>"<?php endif; ?>>
							<span><strong><?php echo esc_html( $lookup_label ); ?></strong></span>
						</label>
						<?php if ( $import_action_unavailable ) : ?>
							<?php
							$storage_link_open  = '' !== $storage_settings_url ? '<a href="' . esc_url( $storage_settings_url ) . '">' : '';
							$storage_link_close = '' !== $storage_settings_url ? '</a>' : '';
							?>
							<p id="<?php echo esc_attr( $import_unavailable_id ); ?>" class="description ran-booster-portability__credential-unavailable">
							<?php
							echo wp_kses(
								sprintf(
									/* translators: 1: opening link tag to Secure credential storage in Settings, or nothing; 2: closing link tag, or nothing. */
									esc_html__( 'Target credential storage is unavailable and cannot be set up automatically on this site. Configure or recover %1$ssecure storage%2$s, then review the Blueprint again.', 'ran-booster' ),
									$storage_link_open,
									$storage_link_close
								),
								$portability_inline_link_html
							);
							?>
							</p>
						<?php elseif ( 'target' === $lookup_action && array() !== $target_choices ) : ?>
							<div class="ran-booster-portability__credential-target">
								<label for="<?php echo esc_attr( $target_id ); ?>"><?php esc_html_e( 'Saved credential', 'ran-booster' ); ?></label>
								<select id="<?php echo esc_attr( $target_id ); ?>" name="lookup_decisions[<?php echo esc_attr( (string) $ordinal ); ?>][target_id]" data-portability-lookup-target>
									<option value=""><?php esc_html_e( 'Choose a saved credential', 'ran-booster' ); ?></option>
									<?php foreach ( $target_choices as $choice ) : ?>
										<?php if ( is_array( $choice ) ) : ?>
											<option value="<?php echo esc_attr( (string) ( $choice['id'] ?? '' ) ); ?>"<?php selected( $selected_lookup_target_id, (string) ( $choice['id'] ?? '' ) ); ?>><?php echo esc_html( (string) ( $choice['label'] ?? '' ) ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</div>
						<?php elseif ( 'target' === $lookup_action ) : ?>
							<p class="description ran-booster-portability__credential-unavailable"><?php esc_html_e( 'No saved credentials are available for this Git provider.', 'ran-booster' ); ?></p>
						<?php endif; ?>
					</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</fieldset>
	<?php endforeach; ?>
	</div>
</section>
<?php endif; ?>
<?php if ( '' !== $portability_trust_clause && ! $portability_trust_in_credentials ) : ?>
	<p class="description" data-ran-booster-provider-trust-notice><?php echo esc_html( $portability_trust_clause ); ?></p>
<?php endif; ?>
<div id="ran-booster-portability-package-review" class="ran-booster-collection">
	<?php
	$portability_opted_out                = null === $portability_selected_rows ? array() : array_diff( $portability_offered_rows ?? array(), $portability_selected_rows );
	$portability_preserve_empty_selection = ! $has_actionable_rows && ( array() === $portability_selected_rows || array() !== $portability_opted_out );
	$portability_emitted_offered_rows     = array_values( array_unique( array_merge( $portability_opted_out, array_keys( $portability_actionable_rows ) ) ) );
	?>
	<?php if ( $has_actionable_rows || $portability_preserve_empty_selection ) : ?>
		<input type="hidden" name="selected_rows_submitted" value="1" data-portability-review-state>
		<?php if ( array() !== $portability_emitted_offered_rows ) : ?>
			<input type="hidden" name="selected_rows_offered" value="<?php echo esc_attr( implode( ',', $portability_emitted_offered_rows ) ); ?>" data-portability-review-state>
		<?php endif; ?>
	<?php endif; ?>
	<?php
	$portability_has_next_review_start    = isset( $portability_next_review_start ) && is_int( $portability_next_review_start ) && $portability_next_review_start > 0;
	$portability_has_current_review_start = isset( $portability_current_review_start ) && is_int( $portability_current_review_start ) && ( $portability_current_review_start > 0 || $portability_has_next_review_start );
	?>
	<?php if ( $portability_has_next_review_start ) : ?>
		<input type="hidden" name="review_start" value="<?php echo esc_attr( (string) $portability_next_review_start ); ?>" data-portability-review-start>
	<?php endif; ?>
	<?php if ( $portability_has_current_review_start ) : ?>
		<input type="hidden" name="review_current_start" value="<?php echo esc_attr( (string) $portability_current_review_start ); ?>" data-portability-review-current-start data-portability-review-state>
		<?php if ( isset( $portability_review_credentials_digest ) && is_string( $portability_review_credentials_digest ) && '' !== $portability_review_credentials_digest ) : ?>
			<input type="hidden" name="review_credentials_digest" value="<?php echo esc_attr( $portability_review_credentials_digest ); ?>" data-portability-review-state>
		<?php endif; ?>
	<?php endif; ?>
	<div class="ran-booster-collection__toolbar ran-booster-portability__toolbar">
		<p class="ran-booster-portability__toolbar-count">
			<?php
			echo wp_kses_post(
				str_replace(
					'%d',
					'<strong>' . number_format_i18n( $portability_review_count ) . '</strong>',
					/* translators: %d: number of packages in the table. */
					_nx( '%d package', '%d packages', $portability_review_count, 'Packages in a Transporter table', 'ran-booster' )
				)
			);
			?>
			<span aria-hidden="true">&middot;</span>
			<span data-portability-selected-count><?php echo esc_html( sprintf( /* translators: %d: number of selected items. */ __( '%d selected', 'ran-booster' ), $portability_review_selected ) ); ?></span>
		</p>
		<label class="ran-booster-portability__toolbar-select" hidden><input type="checkbox" data-portability-select-all aria-label="<?php esc_attr_e( 'Select all actionable changes', 'ran-booster' ); ?>"<?php checked( $all_actionable_selected ); ?><?php disabled( ! $has_actionable_rows ); ?>> <?php esc_html_e( 'Select all actionable changes', 'ran-booster' ); ?></label>
	</div>
	<div class="ran-booster-data-table-wrap" role="region" aria-label="<?php esc_attr_e( 'Package list', 'ran-booster' ); ?>" tabindex="0">
	<table class="ran-booster-data-table ran-booster-portability__table ran-booster-portability__review-table">
		<caption class="screen-reader-text"><?php esc_html_e( 'Packages in this import review', 'ran-booster' ); ?></caption>
		<thead><tr><th scope="col"><?php esc_html_e( 'Package', 'ran-booster' ); ?></th><th scope="col"><?php esc_html_e( 'Type', 'ran-booster' ); ?></th><th scope="col"><?php esc_html_e( 'Target state', 'ran-booster' ); ?></th><th scope="col"><?php esc_html_e( 'Apply plan', 'ran-booster' ); ?></th></tr></thead>
		<?php if ( array() === $portability_review_rows ) : ?>
		<tbody>
			<tr><td colspan="4"><?php esc_html_e( 'Choose a Blueprint to review its packages.', 'ran-booster' ); ?></td></tr>
		</tbody>
		<?php else : ?>
			<?php foreach ( $portability_review_rows as $row_index => $row ) : ?>
				<?php
				$review_action                     = $row['action'];
				$package_name                      = '' !== (string) ( $row['name'] ?? '' ) ? (string) $row['name'] : (string) ( $row['identifier'] ?? '' );
				$credential_ordinal                = isset( $row['credential_ordinal'] ) ? max( 0, (int) $row['credential_ordinal'] ) : null;
				$release_review                    = is_array( $row['release_review'] ?? null ) ? $row['release_review'] : null;
				$release_review_nonce              = is_string( $row['release_review_nonce'] ?? null ) ? $row['release_review_nonce'] : null;
				$requirements                      = is_array( $row['requirements'] ?? null ) ? $row['requirements'] : null;
				$comparison                        = is_array( $row['comparison'] ?? null ) ? $row['comparison'] : null;
				$requirement_check_exceptions      = is_array( $requirements ) ? array_filter( $requirements['checks'] ?? array(), static fn( string $state ): bool => in_array( $state, array( 'failed', 'not_supplied', 'not_checked' ), true ) ) : array();
				$requirement_dependency_exceptions = is_array( $requirements ) ? array_filter( $requirements['dependencies'] ?? array(), static fn( string $state ): bool => ! in_array( $state, array( 'active', 'present' ), true ) ) : array();
				$has_repository_conflict           = true === ( $row['repository_conflict'] ?? false );
				$update_uri_warning                = is_string( $row['update_uri_warning'] ?? null ) ? $row['update_uri_warning'] : '';
				$adopt_unavailable_reason          = $portability_adopt_reason( $row );
				$repository_conflict_id            = 'ran-booster-portability-review-repository-conflict-' . $row_index;
				$update_uri_warning_id             = 'ran-booster-portability-review-update-uri-warning-' . $row_index;
				$adopt_unavailable_id              = 'ran-booster-portability-review-adopt-unavailable-' . $row_index;
				$row_warning_ids                   = array();
				if ( '' !== $adopt_unavailable_reason ) {
					$row_warning_ids[] = $adopt_unavailable_id;
				}
				if ( $has_repository_conflict ) {
					$row_warning_ids[] = $repository_conflict_id;
				}
				if ( '' !== $update_uri_warning ) {
					$row_warning_ids[] = $update_uri_warning_id;
				}
				$row_checkbox_describedby = implode( ' ', $row_warning_ids );
				$row_apply_label_text     = true === ( $row['credential_recovery'] ?? false )
					? __( 'Import credential only', 'ran-booster' )
					: $portability_action_labels[ $review_action ][1];
				$source_summary           = '';
				if ( is_array( $row['source'] ?? null ) ) {
					$source_parts    = array();
					$source_provider = is_string( $row['source']['provider_label'] ?? null ) ? $row['source']['provider_label'] : '';
					$source_repo     = is_string( $row['source']['repository'] ?? null ) ? $row['source']['repository'] : '';
					if ( '' !== $source_provider && '' !== $source_repo ) {
						$source_parts[] = $source_provider . ': ' . $source_repo;
					} elseif ( '' !== $source_repo ) {
						$source_parts[] = $source_repo;
					}
					if ( 'release_asset' === ( $row['source']['kind'] ?? null ) ) {
						$source_channel = is_string( $row['source']['channel'] ?? null ) ? $row['source']['channel'] : '';
						$channel_label  = match ( $source_channel ) {
							'stable' => __( 'Stable', 'ran-booster' ),
							'prerelease' => __( 'Preview', 'ran-booster' ),
							default => $source_channel,
						};
						if ( '' !== $channel_label ) {
							/* translators: %s: release track label (Stable or Preview). */
							$source_parts[] = sprintf( __( 'Releases (%s)', 'ran-booster' ), $channel_label );
						}
					} else {
						$source_branch = is_string( $row['source']['branch'] ?? null ) ? $row['source']['branch'] : '';
						if ( '' !== $source_branch ) {
							/* translators: %s is the repository branch name. */
							$source_parts[] = sprintf( __( 'Branch: %s', 'ran-booster' ), $source_branch );
						}
						$source_subdirectory = is_string( $row['source']['subdirectory'] ?? null ) ? $row['source']['subdirectory'] : '';
						if ( '' !== $source_subdirectory ) {
							/* translators: %s: repository subdirectory path. */
							$source_parts[] = sprintf( __( 'Subdirectory: %s', 'ran-booster' ), $source_subdirectory );
						} else {
							$source_parts[] = __( 'Repository root', 'ran-booster' );
						}
					}
					$source_summary = implode( ' · ', $source_parts );
				}
				?>
				<tbody>
				<tr data-portability-row="<?php echo esc_attr( (string) $row_index ); ?>" data-portability-action="<?php echo esc_attr( $review_action ); ?>" data-portability-credential-provider="<?php echo esc_attr( (string) ( $row['provider'] ?? '' ) ); ?>" data-portability-apply-order="<?php echo esc_attr( (string) ( is_int( $row['apply_order'] ?? null ) ? $row['apply_order'] : $row_index ) ); ?>"
					<?php if ( null !== $release_review && null !== $release_review_nonce ) : ?>
					data-portability-release-review="<?php echo esc_attr( (string) wp_json_encode( $release_review ) ); ?>"
					data-portability-release-review-nonce="<?php echo esc_attr( $release_review_nonce ); ?>"<?php endif; ?>
				<?php
				if ( is_string( $row['review_nonce'] ?? null ) ) :
					?>
					data-portability-review-nonce="<?php echo esc_attr( $row['review_nonce'] ); ?>"<?php endif; ?>
				<?php
				if ( true === ( $row['credential_recovery'] ?? false ) ) :
					?>
					data-portability-credential-recovery="true"<?php endif; ?>
				<?php
				if ( null !== $credential_ordinal ) :
					?>
					data-portability-credential-ordinal="<?php echo esc_attr( (string) $credential_ordinal ); ?>"<?php endif; ?> data-portability-package-name="<?php echo esc_attr( $package_name ); ?>" data-portability-package-type="<?php echo esc_attr( (string) ( $row['type'] ?? __( 'Package', 'ran-booster' ) ) ); ?>" data-portability-package-identifier="<?php echo esc_attr( (string) ( $row['identifier'] ?? '' ) ); ?>">
					<td data-label="<?php esc_attr_e( 'Package', 'ran-booster' ); ?>">
						<strong><?php echo esc_html( $row['name'] ?? '' ); ?></strong><code><?php echo esc_html( $row['identifier'] ?? '' ); ?></code>
						<?php if ( 'adopt' === $review_action && is_string( $row['installed_name'] ?? null ) && '' !== $row['installed_name'] ) : ?>
							<?php /* translators: %s: locally installed plugin or theme name read from WordPress. */ ?>
							<span class="ran-booster-portability__status-detail"><?php echo esc_html( sprintf( __( 'Installed on this site: %s', 'ran-booster' ), $row['installed_name'] ) ); ?></span>
						<?php endif; ?>
						<?php if ( '' !== $source_summary ) : ?>
							<span class="ran-booster-portability__status-detail"><?php echo esc_html( $source_summary ); ?></span>
						<?php endif; ?>
					</td>
					<td data-label="<?php esc_attr_e( 'Type', 'ran-booster' ); ?>">
						<?php
						$review_type_label = (string) ( $row['type'] ?? '' );
						$review_type_code  = is_string( $row['package_type'] ?? null ) ? strtolower( trim( $row['package_type'] ) ) : '';
						$review_type_icon  = match ( $review_type_code ) {
							'plugin' => 'blocks',
							'theme'  => 'site-frame',
							default  => match ( trim( $review_type_label ) ) {
								__( 'Plugin', 'ran-booster' ), 'Plugin', 'plugin' => 'blocks',
								__( 'Theme', 'ran-booster' ), 'Theme', 'theme'    => 'site-frame',
								default                                           => '',
							},
						};
	?>
						<span class="ran-booster-inline-label ran-booster-inline-label--tight">
							<?php \RAN\Admin\Component\AdminIcon::print( $review_type_icon, 'ran-booster-icon--muted', 14 ); ?>
							<span><?php echo esc_html( $review_type_label ); ?></span>
						</span>
					</td>
					<?php
					$row_state_label = '' !== $adopt_unavailable_reason
						? __( 'Cannot connect', 'ran-booster' )
						: $portability_action_labels[ $review_action ][0];
					$row_state_tone  = '' !== $adopt_unavailable_reason
						? 'warning'
						: $portability_action_pills[ $review_action ];
					?>
					<td class="ran-booster-portability__review-state" data-label="<?php esc_attr_e( 'Target state', 'ran-booster' ); ?>"><?php \RAN\Admin\Component\StatusBadge::print_tone( $row_state_label, $row_state_tone ); ?><span class="ran-booster-portability__status-detail">
					<?php
					if ( is_string( $row['reason_html'] ?? null ) && '' !== $row['reason_html'] ) {
						echo wp_kses( $row['reason_html'], $portability_inline_link_html );
					} else {
						echo esc_html( (string) ( $row['reason'] ?? '' ) );
					}
					?>
					</span>
					<?php if ( null !== $release_review ) : ?>
						<div class="ran-booster-popover-anchor">
							<?php /* translators: 1: reviewed release version, 2: reviewed release tag. */ ?>
							<p class="description"><?php echo esc_html( sprintf( __( 'Reviewed release %1$s (%2$s) — installs inactive, Updates Disabled.', 'ran-booster' ), (string) ( $release_review['version'] ?? '' ), (string) ( $release_review['tag'] ?? '' ) ) ); ?></p>
							<?php
							$release_popover_label = '' !== $package_name
								/* translators: %s: package display name or identifier. */
								? sprintf( __( 'About Blueprint release installs for %s', 'ran-booster' ), $package_name )
								: __( 'About Blueprint release installs', 'ran-booster' );
							\RAN\Admin\Component\Popover::print(
								$release_popover_label,
								'<p>' . esc_html__( 'Booster installs the Git provider’s first matching release candidate, which may not be the newest. New packages stay inactive with Updates Disabled.', 'ran-booster' ) . '</p>'
							);
							?>
						</div>
					<?php endif; ?>
					<?php if ( $has_repository_conflict ) : ?>
						<p id="<?php echo esc_attr( $repository_conflict_id ); ?>"><?php esc_html_e( 'This Blueprint proposes conflicting sources for this repository. Select multiple branch packages or one release package, not both.', 'ran-booster' ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $update_uri_warning ) : ?>
						<p id="<?php echo esc_attr( $update_uri_warning_id ); ?>" class="ran-booster-portability__requirements-exceptions"><?php echo esc_html( $update_uri_warning ); ?></p>
					<?php endif; ?>
					<?php if ( array() !== $requirement_check_exceptions || array() !== $requirement_dependency_exceptions ) : ?>
						<ul class="ran-booster-portability__requirements-exceptions">
						<?php foreach ( $requirement_check_exceptions as $field => $state ) : ?>
							<li><strong><?php echo esc_html( $portability_requirement_labels[ $field ] ?? $field ); ?></strong>: <code><?php echo esc_html( $portability_requirement_states[ $state ] ?? $portability_requirement_states['not_checked'] ); ?></code></li>
						<?php endforeach; ?>
						<?php foreach ( $requirement_dependency_exceptions as $dependency => $state ) : ?>
							<li><?php echo esc_html( $dependency . ': ' . ( $portability_dependency_states[ $state ] ?? $portability_dependency_states['unresolved'] ) ); ?></li>
						<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php if ( null !== $comparison && in_array( $comparison['state'], array( 'different', 'unavailable' ), true ) ) : ?>
						<p class="ran-booster-portability__requirements-exceptions"><?php echo esc_html( $portability_comparison_labels[ $comparison['state'] ] ); ?></p>
					<?php endif; ?>
					<?php if ( null === $credential_ordinal && is_array( $row['credential'] ?? null ) ) : ?>
						<?php
						$target_credential_id = 'ran-booster-portability-target-' . $row_index;
						$selected_target_id   = (string) ( $row['credential']['selected_id'] ?? '' );
						$target_choices       = is_array( $row['credential']['choices'] ?? null ) ? array_values( array_filter( $row['credential']['choices'], 'is_array' ) ) : array();
						usort( $target_choices, static fn( array $left, array $right ): int => ( ( $right['id'] ?? null ) === $selected_target_id ) <=> ( ( $left['id'] ?? null ) === $selected_target_id ) );
						$target_choices = array_slice( $target_choices, 0, 50 );
						?>
						<div class="ran-booster-portability__credential-target">
							<label for="<?php echo esc_attr( $target_credential_id ); ?>"><?php esc_html_e( 'Saved credential', 'ran-booster' ); ?></label>
							<?php if ( array() !== $target_choices || '' !== $selected_target_id ) : ?>
								<select id="<?php echo esc_attr( $target_credential_id ); ?>" name="target_credentials[<?php echo esc_attr( (string) $row_index ); ?>]" data-portability-target-credential data-portability-row="<?php echo esc_attr( (string) $row_index ); ?>"<?php $portability_print_refresh_attrs(); ?>>
									<option value=""><?php esc_html_e( 'Choose a saved credential', 'ran-booster' ); ?></option>
									<?php if ( '' !== $selected_target_id && ! in_array( $selected_target_id, array_column( $target_choices, 'id' ), true ) ) : ?>
										<option value="<?php echo esc_attr( $selected_target_id ); ?>" selected><?php esc_html_e( 'Previously selected credential is unavailable. Choose another credential.', 'ran-booster' ); ?></option>
									<?php endif; ?>
									<?php foreach ( $target_choices as $choice ) : ?>
										<?php if ( is_array( $choice ) ) : ?>
											<option value="<?php echo esc_attr( (string) ( $choice['id'] ?? '' ) ); ?>"<?php selected( $selected_target_id, (string) ( $choice['id'] ?? '' ) ); ?>><?php echo esc_html( (string) ( $choice['label'] ?? '' ) ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							<?php else : ?>
								<p class="description ran-booster-portability__credential-unavailable"><?php esc_html_e( 'No saved credentials are available for this Git provider.', 'ran-booster' ); ?></p>
							<?php endif; ?>
							<?php if ( ! empty( $row['credential']['settings_url'] ) ) : ?>
								<a href="<?php echo esc_url( $row['credential']['settings_url'] ); ?>"><?php esc_html_e( 'Manage repository credentials', 'ran-booster' ); ?></a>
							<?php endif; ?>
						</div>
					<?php endif; ?>
					</td>
					<td data-label="<?php esc_attr_e( 'Apply plan', 'ran-booster' ); ?>">
					<?php if ( $portability_row_selectable( $row ) ) : ?>
						<label class="ran-booster-portability__apply-choice"><input type="checkbox" name="selected_rows[]"<?php echo '' !== $row_checkbox_describedby ? ' aria-describedby="' . esc_attr( $row_checkbox_describedby ) . '"' : ''; ?> data-portability-select value="<?php echo esc_attr( (string) $row_index ); ?>"<?php checked( $portability_row_is_selected( $row_index, $row ) ); ?>> <?php echo esc_html( $row_apply_label_text ); ?><?php echo '' !== $package_name ? '<span class="screen-reader-text">: ' . esc_html( $package_name ) . '</span>' : ''; ?></label>
					<?php elseif ( '' !== $adopt_unavailable_reason ) : ?>
						<label class="ran-booster-portability__apply-choice"><input type="checkbox" disabled aria-describedby="<?php echo esc_attr( $row_checkbox_describedby ); ?>"> <?php echo esc_html( $row_apply_label_text ); ?><?php echo '' !== $package_name ? '<span class="screen-reader-text">: ' . esc_html( $package_name ) . '</span>' : ''; ?></label>
						<p id="<?php echo esc_attr( $adopt_unavailable_id ); ?>" class="description"><?php echo esc_html( $adopt_unavailable_reason ); ?></p>
					<?php else : ?>
						<?php echo esc_html( $portability_action_labels[ $review_action ][1] ); ?>
					<?php endif; ?>
					</td>
				</tr>
				<?php if ( null !== $requirements || null !== $comparison ) : ?>
				<tr data-portability-details-for="<?php echo esc_attr( (string) $row_index ); ?>">
					<td colspan="4" class="ran-booster-portability__details-cell">
						<?php ob_start(); ?>
					<?php if ( is_array( $requirements ) ) : ?>
						<section class="ran-booster-portability__requirements-details">
							<h5><?php esc_html_e( 'Requirement checks and dependencies', 'ran-booster' ); ?></h5>
							<p>
							<?php
							echo esc_html(
								match ( $requirements['basis'] ) {
								'installed_headers' => __( 'Requirements observed in the source site’s installed headers. The requested package may differ.', 'ran-booster' ),
								'selected_package' => __( 'Requirements reported for the selected package. Installation must verify them again.', 'ran-booster' ),
								default => __( 'Requirement observations were not supplied.', 'ran-booster' ) }
							);
							?>
								</p>
							<ul>
											<?php foreach ( $requirements['checks'] as $field => $state ) : ?>
							<li><strong><?php echo esc_html( $portability_requirement_labels[ $field ] ?? $field ); ?></strong>: <code><?php echo esc_html( $portability_requirement_states[ $state ] ?? $portability_requirement_states['not_checked'] ); ?></code></li>
						<?php endforeach; ?>
											<?php foreach ( $requirements['dependencies'] as $dependency => $state ) : ?>
							<li><?php echo esc_html( $dependency . ': ' . ( $portability_dependency_states[ $state ] ?? $portability_dependency_states['unresolved'] ) ); ?></li>
						<?php endforeach; ?>
							</ul>
						</section>
										<?php endif; ?>
					<?php if ( is_array( $comparison ) ) : ?>
						<h5><?php esc_html_e( 'On this site', 'ran-booster' ); ?></h5>
						<p class="ran-booster-portability__configuration-summary"><?php echo esc_html( $portability_comparison_labels[ $comparison['state'] ] ?? $portability_comparison_labels['unavailable'] ); ?></p>
						<?php if ( is_array( $comparison['requested_selection'] ?? null ) ) : ?>
							<section>
								<h5><?php esc_html_e( 'Requested version or commit', 'ran-booster' ); ?></h5>
								<p><?php esc_html_e( 'These identify the requested starting version. They do not confirm which files are installed or prevent future updates.', 'ran-booster' ); ?></p>
								<ul>
								<?php foreach ( $portability_selection_labels as $field => $label ) : ?>
									<?php if ( isset( $comparison['requested_selection'][ $field ] ) ) : ?>
										<li><?php echo esc_html( $label ); ?>: <code><?php echo esc_html( (string) $comparison['requested_selection'][ $field ] ); ?></code></li>
									<?php endif; ?>
								<?php endforeach; ?>
								</ul>
							</section>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'The Blueprint specifies no exact version or commit; the latest has not been determined.', 'ran-booster' ); ?></p>
						<?php endif; ?>
						<?php if ( ( in_array( $review_action, array( 'install', 'adopt' ), true ) || in_array( $comparison['state'], array( 'absent', 'unmanaged' ), true ) ) && is_array( $comparison['requested'] ?? null ) ) : ?>
							<?php
							$requested_config = $comparison['requested'];
							$requested_source = is_array( $requested_config['source'] ?? null ) ? $requested_config['source'] : array();
							$requested_items  = array(
								'provider'   => is_string( $row['source']['provider_label'] ?? null ) && '' !== $row['source']['provider_label']
									? $row['source']['provider_label']
									: ( $requested_config['provider'] ?? null ),
								'repository' => $requested_config['repository'] ?? null,
								'kind'       => $requested_source['kind'] ?? null,
							);
							if ( 'release_asset' === ( $requested_source['kind'] ?? null ) ) {
								$requested_items['channel'] = $requested_source['channel'] ?? null;
							} else {
								$requested_items['branch']       = $requested_source['branch'] ?? null;
								$requested_items['subdirectory'] = $requested_source['subdirectory'] ?? null;
							}
							?>
							<section>
								<h5><?php esc_html_e( 'Requested configuration', 'ran-booster' ); ?></h5>
								<ul>
									<?php foreach ( $requested_items as $key => $value ) : ?>
										<?php if ( is_scalar( $value ) || ( null === $value && 'subdirectory' === $key ) ) : ?>
											<li><?php echo esc_html( $portability_configuration_labels[ $key ] ?? $key ); ?>: <code><?php echo esc_html( null === $value ? __( 'None', 'ran-booster' ) : ( 'kind' === $key ? ( 'branch' === $value ? __( 'Branch', 'ran-booster' ) : __( 'Release asset', 'ran-booster' ) ) : (string) $value ) ); ?></code></li>
										<?php endif; ?>
									<?php endforeach; ?>
								</ul>
							</section>
						<?php endif; ?>
						<?php if ( 'different' === $comparison['state'] ) : ?>
							<section>
								<h5><?php esc_html_e( 'Configuration differences', 'ran-booster' ); ?></h5>
								<?php
								foreach ( array(
									'current'   => __( 'Current configuration', 'ran-booster' ),
									'requested' => __( 'Requested configuration', 'ran-booster' ),
								) as $side => $label ) :
									?>
									<strong><?php echo esc_html( $label ); ?></strong>
									<ul>
											<?php foreach ( $comparison['differences'] as $field ) : ?>
													<?php $values = 'source' === $field ? $comparison[ $side ][ $field ] : array( $field => $comparison[ $side ][ $field ] ); ?>
													<?php foreach ( $values as $key => $value ) : ?>
											<li><?php echo esc_html( $portability_configuration_labels[ $key ] ?? $key ); ?>: <code><?php echo esc_html( null === $value ? __( 'None', 'ran-booster' ) : ( 'kind' === $key ? ( 'branch' === $value ? __( 'Branch', 'ran-booster' ) : __( 'Release asset', 'ran-booster' ) ) : (string) $value ) ); ?></code></li>
										<?php endforeach; ?>
									<?php endforeach; ?>
									</ul>
								<?php endforeach; ?>
							</section>
						<?php endif; ?>
					<?php endif; ?>
						<?php
						\RAN\Admin\Component\AdminDisclosure::print(
							'transporter-package-details',
							__( 'Package details', 'ran-booster' ),
							(string) ob_get_clean(),
							array(
								'classes'            => array( 'ran-booster-portability__package-details' ),
								/* translators: %s: package name. */
								'summary_aria_label' => sprintf( __( 'Package details for %s', 'ran-booster' ), $package_name ),
								'body_classes'       => array( 'ran-booster-portability__details-body' ),
							)
						);
						?>
					</td>
				</tr>
				<?php endif; ?>
				</tbody>
			<?php endforeach; ?>
		<?php endif; ?>
	</table>
	</div>
</div>
<p class="description ran-booster-portability__packages-guidance"><?php esc_html_e( 'Booster does not check compatibility or installed files. Dependencies are not installed automatically.', 'ran-booster' ); ?></p>
