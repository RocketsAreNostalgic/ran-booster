<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var array<string, array<string, mixed>> $package_source_choices
 * @var string $package_source_view
 * @var \RAN\Admin\PackagePagePresenter $package_view
 */

defined( 'WPINC' ) || die;

$source_choice_mode = isset( $package_source_mode ) && 'create' === $package_source_mode ? 'create' : 'edit';
if ( ! is_array( $package_source_choices ) || array() === $package_source_choices ) {
	$page_url               = 'create' === $source_choice_mode
		? add_query_arg( 'page', $package_view->get_create_page_slug(), $package_view->get_admin_url() )
		: add_query_arg(
			array(
				'page'    => $package_view->get_page_slug(),
				'package' => (string) ( $identifier_value ?? '' ),
			),
			$package_view->get_admin_url()
		);
	$package_source_choices = $package_view->get_source_choice_defaults( $page_url, true, $source_choice_mode );
}

$source_repository_found = isset( $repository_found ) ? true === $repository_found : ! empty( $package_repository_ready );
$source_choices_disabled = 'create' === $source_choice_mode && ( ! $source_repository_found || ( isset( $package_mutation_available ) && ! $package_mutation_available ) );
$ordered_source_choices  = $package_source_choices;
$source_branch_name      = isset( $branch_value ) && is_string( $branch_value ) ? trim( $branch_value ) : '';
$branch_committed_note   = __( 'Installs files as committed (no build steps).', 'ran-booster' );

?>
<legend class="screen-reader-text"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></legend>
<div class="ran-booster-package-source<?php echo 'edit' === $source_choice_mode ? ' ran-booster-package-source--navigation' : ''; ?>">
	<?php if ( 'edit' !== $source_choice_mode ) { ?>
		<p class="ran-booster-package-source__guidance" data-ran-booster-source-repository-guidance<?php echo $source_repository_found ? ' hidden' : ''; ?>><?php esc_html_e( 'Choose a source once the repository is found.', 'ran-booster' ); ?></p>
	<?php } ?>
	<div class="ran-booster-source-choices<?php echo 'edit' === $source_choice_mode ? esc_attr( ' ran-booster-source-choices--navigation ' . \RAN\Admin\Component\SectionTabs::STRIP_CLASS ) : ''; ?>"<?php echo 'edit' === $source_choice_mode ? ' role="navigation" aria-label="' . esc_attr( __( 'Update source settings', 'ran-booster' ) ) . '"' : ''; ?>>
		<?php if ( 'edit' === $source_choice_mode ) { ?>
			<ul class="<?php echo esc_attr( \RAN\Admin\Component\SectionTabs::LIST_CLASS ); ?>">
		<?php } ?>
		<?php foreach ( $ordered_source_choices as $source_key => $source_choice ) { ?>
			<?php
			$is_waiting              = 'create' === $source_choice_mode && ! $source_repository_found;
			$is_selected             = ! $is_waiting && $source_key === $package_source_view;
			$is_current              = 'edit' === $source_choice_mode && isset( $package_current_source ) && $source_key === $package_current_source;
			$is_choice_disabled      = ! $is_waiting && ! empty( $source_choice['disabled'] );
			$is_navigation_link      = 'edit' === $source_choice_mode && ! $is_choice_disabled && ! $is_selected;
			$is_current_view         = 'edit' === $source_choice_mode && ! $is_choice_disabled && $is_selected;
			$classes                 = 'ran-booster-source-choice' . ( 'edit' === $source_choice_mode ? ' ran-booster-source-choice--navigation ' . \RAN\Admin\Component\SectionTabs::TAB_CLASS : '' ) . ( $is_selected ? ' is-selected' : '' ) . ( 'edit' === $source_choice_mode && $is_selected ? ' current' : '' ) . ( $is_choice_disabled ? ' is-disabled' : '' );
			$source_heading          = $source_choice['heading'];
			$source_slug             = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $source_key ) );
			$tab_id                  = 'ran-booster-source-tab-' . $source_slug;
			$description_id          = $tab_id . '-description';
			$meta_id                 = $tab_id . '-meta';
			$source_url              = wp_make_link_relative( add_query_arg( array_map( 'rawurlencode', $package_return_args ?? array() ), $source_choice['url'] ) );
			$disabled_explanation    = 'edit' === $source_choice_mode && $is_choice_disabled ? (string) $source_choice['description'] : '';
			$has_branch_meta         = 'create' === $source_choice_mode && 'branch' === $source_key;
			$described_by            = $has_branch_meta ? $description_id . ' ' . $meta_id : $description_id;
			$show_selected_pill      = 'create' === $source_choice_mode && $is_selected;
			$source_description_html = 'branch' === $source_key && $source_repository_found && '' !== $source_branch_name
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
			<?php if ( 'create' === $source_choice_mode ) { ?>
				<div class="<?php echo esc_attr( $classes ); ?>" data-ran-booster-source-card="<?php echo esc_attr( $source_key ); ?>">
					<span class="ran-booster-source-choice__radio" aria-hidden="true"></span>
					<div class="ran-booster-source-choice__content">
						<span class="ran-booster-source-choice__header">
							<button id="<?php echo esc_attr( $tab_id ); ?>" aria-pressed="<?php echo $is_selected ? 'true' : 'false'; ?>" aria-labelledby="<?php echo esc_attr( $tab_id . '-heading' ); ?>" aria-describedby="<?php echo esc_attr( $described_by ); ?>"<?php echo $is_choice_disabled ? ' aria-disabled="true"' : ''; ?><?php disabled( $source_choices_disabled ); ?> type="button" class="ran-booster-source-choice__trigger<?php echo $is_selected ? ' is-selected' : ''; ?><?php echo $is_choice_disabled ? ' is-disabled' : ''; ?>" data-ran-booster-source-choice="<?php echo esc_attr( $source_key ); ?>" data-ran-booster-source-hydratable="<?php echo $source_choice['client_hydratable'] ? '1' : '0'; ?>">
								<span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $source_choice_icon, 'ran-booster-icon--muted', 16 ); ?><strong id="<?php echo esc_attr( $tab_id . '-heading' ); ?>" data-ran-booster-source-heading><?php echo esc_html( $source_heading ); ?></strong></span>
							</button>
							<span class="ran-booster-source-choice__badge" data-ran-booster-source-badge<?php echo $show_selected_pill ? '' : ' hidden'; ?>><?php echo $show_selected_pill ? \RAN\Admin\Component\StatusBadge::for_intent( __( 'Selected', 'ran-booster' ), 'informational' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?></span>
						</span>
						<small id="<?php echo esc_attr( $description_id ); ?>" data-ran-booster-source-description><?php echo $source_description_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above with wp_kses() or esc_html(). ?></small>
						<?php if ( $has_branch_meta ) { ?>
							<div class="ran-booster-popover-anchor">
								<span id="<?php echo esc_attr( $meta_id ); ?>" class="ran-booster-source-choice__meta" data-ran-booster-source-meta><?php echo esc_html( $branch_committed_note ); ?></span>
								<?php \RAN\Admin\Component\Popover::print( __( 'About branch installs', 'ran-booster' ), '<p>' . esc_html__( 'Booster downloads committed branch files without running build steps, so built assets must be committed or installed via Releases.', 'ran-booster' ) . '</p>' ); ?>
							</div>
						<?php } else { ?>
							<span id="<?php echo esc_attr( $meta_id ); ?>" class="ran-booster-source-choice__meta" data-ran-booster-source-meta hidden></span>
						<?php } ?>
					</div>
				</div>
			<?php } else { ?>
				<li>
				<?php if ( $is_navigation_link ) { ?>
					<a id="<?php echo esc_attr( $tab_id ); ?>" class="<?php echo esc_attr( $classes ); ?>" href="<?php echo esc_url( $source_url . '#ran-booster-advanced-source-settings' ); ?>" hx-get="<?php echo esc_url( $source_url ); ?>" hx-target="#wpbody-content" hx-select="#wpbody-content" hx-swap="outerHTML show:none" hx-push-url="true" hx-history="false" hx-sync="closest [data-ran-booster-source-controls]:replace" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-package-mutation-error" data-ran-booster-source-choice="<?php echo esc_attr( $source_key ); ?>">
				<?php } elseif ( $is_current_view ) { ?>
					<span id="<?php echo esc_attr( $tab_id ); ?>" aria-current="page" tabindex="-1" class="<?php echo esc_attr( $classes ); ?>" data-ran-booster-source-choice="<?php echo esc_attr( $source_key ); ?>">
				<?php } else { ?>
					<button id="<?php echo esc_attr( $tab_id ); ?>" aria-pressed="<?php echo $is_selected ? 'true' : 'false'; ?>" aria-labelledby="<?php echo esc_attr( $tab_id . '-heading' ); ?>"<?php echo $is_choice_disabled ? ' aria-disabled="true"' : ''; ?><?php echo '' !== $disabled_explanation ? ' title="' . esc_attr( $disabled_explanation ) . '"' : ''; ?> type="button" class="<?php echo esc_attr( $classes ); ?>" data-ran-booster-source-choice="<?php echo esc_attr( $source_key ); ?>" data-ran-booster-source-hydratable="<?php echo $source_choice['client_hydratable'] ? '1' : '0'; ?>">
				<?php } ?>
					<span class="ran-booster-source-choice__content">
						<span class="ran-booster-inline-label"><?php \RAN\Admin\Component\AdminIcon::print( $source_choice_icon, 'ran-booster-icon--muted', 16 ); ?><strong id="<?php echo esc_attr( $tab_id . '-heading' ); ?>" data-ran-booster-source-heading><?php echo esc_html( $source_heading ); ?></strong></span>
					</span>
					<?php if ( $is_current ) { ?>
						<?php \RAN\Admin\Component\SectionTabs::print_in_use_marker(); ?>
					<?php } ?>
				<?php if ( $is_navigation_link ) { ?>
					</a>
				<?php } elseif ( $is_current_view ) { ?>
					</span>
				<?php } else { ?>
					</button>
				<?php } ?>
				</li>
			<?php } ?>
		<?php } ?>
		<?php if ( 'edit' === $source_choice_mode ) { ?>
			</ul>
			<p class="ran-booster-provider-task-progress" data-ran-booster-source-progress hidden><span class="spinner is-active" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Loading source settings…', 'ran-booster' ); ?></span></p>
		<?php } ?>
	</div>
</div>
