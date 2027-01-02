<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var array<string, array<string, mixed>> $package_source_choices
 * @var string $package_source_view
 * @var \RAN\Admin\PackagePagePresenter $package_view
 */

defined( 'WPINC' ) || die;

if ( ! is_array( $package_source_choices ) || array() === $package_source_choices ) {
	$page_url               = add_query_arg( 'page', $package_view->get_create_page_slug(), $package_view->get_admin_url() );
	$package_source_choices = $package_view->get_source_choice_defaults( $page_url, true, 'create' );
}

$source_repository_found = isset( $repository_found ) ? true === $repository_found : ! empty( $package_repository_ready );
$source_choices_disabled = ! $source_repository_found || ( isset( $package_mutation_available ) && ! $package_mutation_available );
$ordered_source_choices  = $package_source_choices;
$source_branch_name      = isset( $branch_value ) && is_string( $branch_value ) ? trim( $branch_value ) : '';
$source_companion_notes  = array(
	'branch'        => array(
		'text'          => __( 'Installs files as committed (no build steps).', 'ran-booster' ),
		'popover_label' => __( 'About branch installs', 'ran-booster' ),
		'popover_body'  => __( 'Booster downloads committed branch files without running build steps, so built assets must be committed or installed via Releases.', 'ran-booster' ),
	),
	'release_asset' => array(
		'text'          => __( 'Installs verified release ZIPs (built assets).', 'ran-booster' ),
		'popover_label' => __( 'About release installs', 'ran-booster' ),
		'popover_body'  => __( 'Booster downloads and verifies a built ZIP attached to a published release rather than raw repository files.', 'ran-booster' ),
	),
);

?>
<legend class="screen-reader-text"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></legend>
<div class="ran-booster-package-source">
	<p class="ran-booster-package-source__guidance" data-ran-booster-source-repository-guidance<?php echo $source_repository_found ? ' hidden' : ''; ?>><?php esc_html_e( 'Choose a source once the repository is found.', 'ran-booster' ); ?></p>
	<div class="ran-booster-source-choices">
		<?php foreach ( $ordered_source_choices as $source_key => $source_choice ) { ?>
			<?php
			$is_waiting              = ! $source_repository_found;
			$is_selected             = ! $is_waiting && $source_key === $package_source_view;
			$is_choice_disabled      = ! $is_waiting && ! empty( $source_choice['disabled'] );
			$classes                 = 'ran-booster-choice-card ran-booster-source-choice' . ( $is_selected ? ' is-selected' : '' ) . ( $is_choice_disabled ? ' is-disabled' : '' );
			$source_heading          = $source_choice['heading'];
			$source_slug             = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $source_key ) );
			$tab_id                  = 'ran-booster-source-tab-' . $source_slug;
			$badge_id                = $tab_id . '-badge';
			$description_id          = $tab_id . '-description';
			$meta_id                 = $tab_id . '-meta';
			$note_id                 = $tab_id . '-note';
			$companion_note          = $source_companion_notes[ $source_key ] ?? null;
			$is_branch_source        = 'branch' === $source_key;
			$companion_note_id       = $is_branch_source ? $meta_id : $note_id;
			$described_by            = null !== $companion_note ? $description_id . ' ' . $companion_note_id : $description_id;
			$source_description_html = $is_branch_source && $source_repository_found && '' !== $source_branch_name
				? wp_kses(
					sprintf(
						/* translators: %s: repository branch name. */
						esc_html__( 'Follows the default branch, %s', 'ran-booster' ),
						'<code>' . esc_html( $source_branch_name ) . '</code>'
					),
					array( 'code' => array() )
				)
				: esc_html( $source_choice['description'] );
			$source_choice_icon = match ( $source_key ) {
				'branch'        => 'git-branch',
				'release_asset' => 'tag',
				default         => '',
			};
	?>
			<div class="<?php echo esc_attr( $classes ); ?>" data-ran-booster-source-card="<?php echo esc_attr( $source_key ); ?>">
				<div class="ran-booster-source-choice__content">
					<span class="ran-booster-source-choice__header">
						<input id="<?php echo esc_attr( $tab_id ); ?>" type="radio" name="ran_booster_source_choice" value="<?php echo esc_attr( $source_key ); ?>" class="screen-reader-text ran-booster-source-choice__input<?php echo $is_selected ? ' is-selected' : ''; ?><?php echo $is_choice_disabled ? ' is-disabled' : ''; ?>" aria-describedby="<?php echo esc_attr( $described_by ); ?>"<?php echo $is_choice_disabled ? ' aria-disabled="true"' : ''; ?><?php checked( $is_selected ); ?><?php disabled( $source_choices_disabled ); ?> data-ran-booster-source-choice="<?php echo esc_attr( $source_key ); ?>" data-ran-booster-source-hydratable="<?php echo $source_choice['client_hydratable'] ? '1' : '0'; ?>">
						<label for="<?php echo esc_attr( $tab_id ); ?>" class="ran-booster-source-choice__trigger"><span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $source_choice_icon, 'ran-booster-icon--muted', 16 ); ?><strong id="<?php echo esc_attr( $tab_id . '-heading' ); ?>" data-ran-booster-source-heading><?php echo esc_html( $source_heading ); ?></strong></span></label>
						<span id="<?php echo esc_attr( $badge_id ); ?>" class="ran-booster-source-choice__badge" data-ran-booster-source-badge hidden></span>
					</span>
					<small id="<?php echo esc_attr( $description_id ); ?>" data-ran-booster-source-description><?php echo $source_description_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above with wp_kses() or esc_html(). ?></small>
					<?php if ( null !== $companion_note ) { ?>
						<div class="ran-booster-popover-anchor">
							<span id="<?php echo esc_attr( $companion_note_id ); ?>" class="ran-booster-source-choice__meta"<?php echo $is_branch_source ? ' data-ran-booster-source-meta' : ' data-ran-booster-source-note'; ?>><?php echo esc_html( $companion_note['text'] ); ?></span>
							<?php \RAN\Admin\Component\Popover::print( $companion_note['popover_label'], '<p>' . esc_html( $companion_note['popover_body'] ) . '</p>' ); ?>
						</div>
					<?php } ?>
					<?php if ( ! $is_branch_source ) { ?>
						<span id="<?php echo esc_attr( $meta_id ); ?>" class="ran-booster-source-choice__meta" data-ran-booster-source-meta hidden></span>
					<?php } ?>
				</div>
			</div>
		<?php } ?>
	</div>
</div>
