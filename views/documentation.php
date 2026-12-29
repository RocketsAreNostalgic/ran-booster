<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by Dashboard::render().
 *
 * @var list<array{key: string, label: string, url: string, active: bool, provider: bool}> $tabs
 * @var array<string, \RAN\Extension\ExtensionMetadata> $provider_extensions
 * @var array<string, \RAN\Extension\ExtensionMetadata> $add_on_extensions
 */
defined( 'WPINC' ) || die;
$provider_documentation = isset( $provider_documentation ) && is_array( $provider_documentation ) ? $provider_documentation : array();
$documentation_url      = isset( $documentation_url ) && is_string( $documentation_url ) ? $documentation_url : '';
$documentation_scope    = isset( $documentation_scope ) && is_string( $documentation_scope ) ? $documentation_scope : 'site';
$documentation_hooks    = new \RAN\Admin\DocumentationHookRenderer();
$tab_urls               = array();
foreach ( $tabs as $documentation_tab ) {
	if ( isset( $documentation_tab['key'], $documentation_tab['url'] ) && is_string( $documentation_tab['key'] ) && is_string( $documentation_tab['url'] ) ) {
		$tab_urls[ $documentation_tab['key'] ] = $documentation_tab['url'];
	}
}
$admin_url            = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
$install_plugin_url   = $admin_url . '?page=ran-booster-plugins-create';
$install_theme_url    = $admin_url . '?page=ran-booster-themes-create';
$manage_plugins_url   = $admin_url . '?page=ran-booster-plugins';
$manage_themes_url    = $admin_url . '?page=ran-booster-themes';
$portability_url      = $tab_urls['portability'] ?? $admin_url . '?page=ran-booster-transporter';
$troubleshooting_url  = $tab_urls['troubleshooting'] ?? $admin_url . '?page=ran-booster&tab=troubleshooting';
$archive_limit_status = array(
	'valid'      => true,
	'compressed' => null,
	'expanded'   => null,
);
try {
	$archive_limit_status['compressed'] = \RAN\PackageArtifactLimit::resolve();
	$archive_limit_status['expanded']   = $archive_limit_status['compressed'] * 4;
} catch ( \InvalidArgumentException ) {
	$archive_limit_status['valid'] = false;
}
$compressed_limit_mi_b      = is_int( $archive_limit_status['compressed'] ) ? intdiv( $archive_limit_status['compressed'], 1048576 ) : null;
$expanded_limit_mi_b        = is_int( $archive_limit_status['expanded'] ) ? intdiv( $archive_limit_status['expanded'], 1048576 ) : null;
$archive_providers          = array_values(
	array_filter(
		array_map(
			static fn ( mixed $provider ): string => is_array( $provider ) && is_string( $provider['label'] ?? null ) ? $provider['label'] : '',
			$provider_documentation
		)
	)
);
$archive_provider_labels    = 0 === count( $archive_providers )
	? __( 'Git providers', 'ran-booster' )
	: ( 1 === count( $archive_providers ) ? $archive_providers[0] : implode( ' and ', $archive_providers ) );
$documentation_index        = array();
$documentation_ids          = array();
$reserved_documentation_ids = array_fill_keys(
	array(
		'ran-booster-documentation-heading',
		'ran-booster-documentation-index-heading',
		'ran-booster-quick-start',
		'ran-booster-requirements',
		'ran-booster-portability-guidance',
		'ran-booster-file-protection',
		'ran-booster-working-copies',
		'ran-booster-credential-storage',
		'ran-booster-manual-storage-override',
		'ran-booster-installing-and-managing-packages',
		'ran-booster-connecting-packages',
		'ran-booster-package-requirements',
		'ran-booster-release-requirements',
		'ran-booster-automatic-release-updates',
		'ran-booster-skipped-releases',
		'ran-booster-release-runtime',
		'ran-booster-deployment-recovery',
		'ran-booster-push-to-deploy',
		'ran-booster-webhook-cleanup',
		'ran-booster-fix-addon-paused',
		'ran-booster-documentation-published-releases',
		'ran-booster-about',
	),
	true
);

$reserved_chapter_heading_ids = array(
	'ran-booster-documentation-chapter-core'      => true,
	'ran-booster-documentation-chapter-reference' => true,
);

foreach ( $provider_documentation as $provider_guide ) {
	if ( isset( $provider_guide['code'] ) && is_string( $provider_guide['code'] ) && '' !== $provider_guide['code'] ) {
		$reserved_documentation_ids[ 'ran-booster-documentation-provider-' . $provider_guide['code'] ]              = true;
		$reserved_documentation_ids[ 'ran-booster-documentation-webhook-' . $provider_guide['code'] ]               = true;
		$reserved_documentation_ids[ 'ran-booster-repository-webhook-management-guide-' . $provider_guide['code'] ] = true;
		$reserved_chapter_heading_ids[ 'ran-booster-documentation-chapter-provider-' . $provider_guide['code'] ]    = true;
	}
}
$reserved_documentation_ids += $reserved_chapter_heading_ids;

$add_documentation_item = static function ( string $id, string $summary ) use ( &$documentation_index, &$documentation_ids ): bool {
	if ( '' === $id || isset( $documentation_ids[ $id ] ) ) {
		return false;
	}

	$documentation_ids[ $id ] = true;
	$documentation_index[]    = array(
		'id'      => $id,
		'summary' => $summary,
	);

	return true;
};

$add_documentation_item( 'ran-booster-quick-start', __( 'Quick start', 'ran-booster' ) );
$add_documentation_item( 'ran-booster-requirements', __( 'Requirements', 'ran-booster' ) );
$add_documentation_item( 'ran-booster-portability-guidance', __( 'Move packages between sites', 'ran-booster' ) );
$add_documentation_item( 'ran-booster-file-protection', __( 'Protect your files and know what actually moves', 'ran-booster' ) );
$add_documentation_item( 'ran-booster-credential-storage', __( 'Credential storage, retention and removal', 'ran-booster' ) );
$prepared_provider_documentation = array();

foreach ( $provider_documentation as $provider_guide ) {
	$provider_code  = isset( $provider_guide['code'] ) && is_string( $provider_guide['code'] ) ? $provider_guide['code'] : '';
	$provider_label = isset( $provider_guide['label'] ) && is_string( $provider_guide['label'] ) ? $provider_guide['label'] : '';
	$provider_id    = 'ran-booster-documentation-provider-' . $provider_code;
	/* translators: %s: Repository provider name. */
	$provider_title = sprintf( __( '%s credentials and access', 'ran-booster' ), $provider_label );

	if ( ! $add_documentation_item( $provider_id, $provider_title ) ) {
		continue;
	}

	$sections                          = $documentation_hooks->prepare_sections(
		'ran_booster_documentation_sections_after_provider_' . $provider_code,
		$documentation_url,
		$documentation_scope,
		$provider_code,
		$provider_guide['metadata'] ?? null,
		$reserved_documentation_ids,
		static fn (): ?array => \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls::take_core_documentation_section( $provider_code )
	);
	$sections                          = array_values(
		array_filter(
			$sections,
			static fn ( array $section ): bool => $add_documentation_item( $section['id'], $section['summary'] )
		)
	);
	$prepared_provider_documentation[] = array(
		'guide'    => $provider_guide,
		'sections' => $sections,
	);
}

$add_documentation_item( 'ran-booster-installing-and-managing-packages', __( 'Installing and managing packages', 'ran-booster' ) );
$add_documentation_item( 'ran-booster-push-to-deploy', __( 'Push-to-Deploy', 'ran-booster' ) );
$add_documentation_item( 'ran-booster-fix-addon-paused', __( 'When an add-on is paused', 'ran-booster' ) );
$prepared_global_sections = $documentation_hooks->prepare_sections(
	'ran_booster_documentation_sections_before_about',
	$documentation_url,
	$documentation_scope,
	null,
	null,
	$reserved_documentation_ids,
	static fn (): ?array => \RAN\Admin\ReleaseManagement\ReleaseManagementControls::take_core_documentation_section()
);
$prepared_global_sections = array_values(
	array_filter(
		$prepared_global_sections,
		static fn ( array $section ): bool => $add_documentation_item( $section['id'], $section['summary'] )
	)
);
// Keep saved migration links useful when no extension guide was accepted.
$migration_summary = __( 'Migrate from WP Pusher', 'ran-booster' );
if ( $add_documentation_item( 'ran-booster-wp-pusher-migration', $migration_summary ) ) {
	$prepared_global_sections[] = array(
		'id'      => 'ran-booster-wp-pusher-migration',
		'summary' => $migration_summary,
		'content' => '<p>' . esc_html__( 'The detailed migration guide is supplied by a compatible Booster WP Pusher Migrator. If it is unavailable here, check the extension and consult its installation and compatibility guidance.', 'ran-booster' ) . '</p><p><a href="' . esc_url( 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator#readme' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Read the Migrator guidance', 'ran-booster' ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup() . '</a> ' . esc_html__( 'Repository access may be required.', 'ran-booster' ) . '</p>',
		'open'    => false,
		'chapter' => null,
	);
}
$add_documentation_item( 'ran-booster-about', __( 'About Booster', 'ran-booster' ) );

// Collect first so duplicate article precedence does not depend on display order.
/** @var array<string, array{title: string, items: list<array{id: string, summary: string}>, sections: list<array{id: string, summary: string, content: string, open: bool, chapter: ?string}>, heading_id?: string}> $chapters */
$chapters                          = array(
	'core' => array(
		'title'    => __( 'Booster Core concepts', 'ran-booster' ),
		'items'    => array_values( array_filter( $documentation_index, static fn ( array $item ): bool => in_array( $item['id'], array( 'ran-booster-quick-start', 'ran-booster-requirements', 'ran-booster-portability-guidance', 'ran-booster-file-protection', 'ran-booster-credential-storage', 'ran-booster-installing-and-managing-packages', 'ran-booster-push-to-deploy', 'ran-booster-fix-addon-paused' ), true ) ) ),
		'sections' => array(),
	),
);
$documentation_provider_extensions = isset( $provider_extensions ) && is_array( $provider_extensions ) ? $provider_extensions : array();
$documentation_add_on_extensions   = isset( $add_on_extensions ) && is_array( $add_on_extensions ) ? $add_on_extensions : array();
$documentation_provider_extension  = static function ( array $guide ) use ( $documentation_provider_extensions ): ?\RAN\Extension\ExtensionMetadata {
	$metadata = $guide['metadata'] ?? null;
	if ( $metadata instanceof \RAN\RepositoryProvider\ProviderMetadata && null !== $metadata->extension ) {
		return $metadata->extension;
	}
	$code = is_string( $guide['code'] ?? null ) ? $guide['code'] : '';
	if ( '' !== $code && ( $documentation_provider_extensions[ $code ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata ) {
		return $documentation_provider_extensions[ $code ];
	}
	return null;
};
$documentation_chapter_extensions  = array();
foreach ( $prepared_provider_documentation as $prepared_provider_guide ) {
	$guide                           = $prepared_provider_guide['guide'];
	$code                            = $guide['code'];
	$ids                             = array_merge( array( 'ran-booster-documentation-provider-' . $code ), array_column( $prepared_provider_guide['sections'], 'id' ) );
	$chapters[ 'provider-' . $code ] = array(
		'title'    => $guide['label'],
		'items'    => array_values( array_filter( $documentation_index, static fn ( array $item ): bool => in_array( $item['id'], $ids, true ) ) ),
		'sections' => array(),
	);
	$documentation_chapter_extensions[ 'provider-' . $code ] = $documentation_provider_extension( $guide );
}
try {
	$definitions = apply_filters( 'ran_booster_documentation_chapters', array(), $documentation_url, $documentation_scope );
} catch ( \Throwable $failure ) {
	\RAN\Logging\BoosterLogger::log_exception(
		'documentation chapter filter failed',
		$failure,
		array(
			'source' => 'admin',
			'step'   => 'documentation_chapter_filter',
			'event'  => 'ran_booster_documentation_chapters',
		)
	);
	$definitions = array();
}
if ( is_array( $definitions ) ) {
	foreach ( $definitions as $definition ) {
		if ( ! is_array( $definition ) || ! is_string( $definition['id'] ?? null ) || ! is_string( $definition['title'] ?? null ) ) {
			continue;
		}
		$definition_id    = $definition['id'];
		$definition_title = trim( $definition['title'] );
		if ( strlen( $definition_id ) > 128 || 1 !== preg_match( '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)+\z/', $definition_id ) || str_starts_with( $definition_id, 'provider-' ) || isset( $chapters[ $definition_id ] ) || '' === $definition_title || strlen( $definition_title ) > 200 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $definition['title'] ) ) {
			continue;
		}
		$chapters[ $definition_id ] = array(
			'title'    => $definition_title,
			'items'    => array(),
			'sections' => array(),
		);
		$chapter_add_on_slug        = is_string( $definition['add_on_slug'] ?? null ) ? trim( $definition['add_on_slug'] ) : '';
		$chapter_extension          = null;
		if ( '' !== $chapter_add_on_slug && ( $documentation_add_on_extensions[ $chapter_add_on_slug ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata ) {
			$chapter_extension = $documentation_add_on_extensions[ $chapter_add_on_slug ];
		} elseif ( ( $documentation_add_on_extensions[ $definition_id ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata ) {
			$chapter_extension = $documentation_add_on_extensions[ $definition_id ];
		}
		$documentation_chapter_extensions[ $definition_id ] = $chapter_extension;
	}
}
$chapters['reference'] = array(
	'title'    => __( 'Reference', 'ran-booster' ),
	'items'    => array(),
	'sections' => array(),
);
foreach ( $prepared_global_sections as $section ) {
	$chapter = $section['chapter'];
	if ( null === $chapter || ! isset( $chapters[ $chapter ] ) || 'core' === $chapter || 'reference' === $chapter || str_starts_with( $chapter, 'provider-' ) ) {
		$chapter = 'reference';
	}
	$chapter_content               = $chapters[ $chapter ];
	$chapter_content['items'][]    = array(
		'id'      => $section['id'],
		'summary' => $section['summary'],
	);
	$chapter_content['sections'][] = $section;
	$chapters[ $chapter ]          = $chapter_content;
}
$chapters['reference']['items'][] = array(
	'id'      => 'ran-booster-about',
	'summary' => __( 'About Booster', 'ran-booster' ),
);
$chapters                         = array_filter( $chapters, static fn ( array $chapter ): bool => array() !== $chapter['items'] );
$heading_ids                      = $reserved_documentation_ids + $documentation_ids;
foreach ( $chapters as $chapter_id => &$chapter ) {
	$base       = 'ran-booster-documentation-chapter-' . $chapter_id;
	$heading_id = $base;
	if ( ! isset( $reserved_chapter_heading_ids[ $base ] ) ) {
		$suffix = 2;
		while ( isset( $heading_ids[ $heading_id ] ) ) {
			$heading_id = $base . '-' . ( $suffix++ );
		}
	}
	$heading_ids[ $heading_id ] = true;
	$chapter['heading_id']      = $heading_id;
}
unset( $chapter );

// Honor the first requested open article in final display order.
$documentation_initial_open = false;
foreach ( $prepared_provider_documentation as &$prepared_provider_guide ) {
	foreach ( $prepared_provider_guide['sections'] as &$prepared_section ) {
		$prepared_section['open']   = $prepared_section['open'] && ! $documentation_initial_open;
		$documentation_initial_open = $documentation_initial_open || $prepared_section['open'];
	}
	unset( $prepared_section );
}
unset( $prepared_provider_guide );
foreach ( $chapters as &$chapter ) {
	foreach ( $chapter['sections'] as &$prepared_section ) {
		$prepared_section['open']   = $prepared_section['open'] && ! $documentation_initial_open;
		$documentation_initial_open = $documentation_initial_open || $prepared_section['open'];
	}
	unset( $prepared_section );
}
unset( $chapter );

?>
<section class="ran-booster-page-shell ran-booster-documentation" data-ran-booster-ui-documentation aria-labelledby="ran-booster-documentation-heading">
	<header class="ran-booster-page-shell__header ran-booster-documentation__header ran-booster-identity-header">
		<?php \RAN\Admin\Component\AdminIcon::print_identity_mark( 'book' ); ?>
		<div class="ran-booster-identity-header__title-row">
			<h2 id="ran-booster-documentation-heading" class="ran-booster-page-heading__title"><?php esc_html_e( 'Documentation', 'ran-booster' ); ?></h2>
		</div>
		<p class="ran-booster-page-heading__description ran-booster-identity-header__meta"><?php esc_html_e( 'Install from a public repository first. Add private access and Push-to-Deploy only when you need them.', 'ran-booster' ); ?></p>
	</header>
<div class="ran-booster-documentation__layout" data-ran-booster-documentation-layout>
<div class="ran-booster-documentation__index" data-ran-booster-documentation-index>
<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
	<nav aria-labelledby="ran-booster-documentation-index-heading">
		<h3 id="ran-booster-documentation-index-heading" class="ran-booster-documentation__index-heading"><?php esc_html_e( 'On this page', 'ran-booster' ); ?></h3>
		<div class="ran-booster-documentation__chapters">
			<?php foreach ( $chapters as $chapter_id => $chapter ) { ?>
				<div class="ran-booster-documentation__index-chapter">
					<h4>
						<?php
						if ( 'core' === $chapter_id ) {
							\RAN\Admin\Component\AdminIcon::print( 'compass', 'ran-booster-icon--muted', 14 );
						} elseif ( 'reference' === $chapter_id ) {
							\RAN\Admin\Component\AdminIcon::print( 'bookmark', 'ran-booster-icon--muted', 14 );
						} elseif ( str_starts_with( $chapter_id, 'provider-' ) ) {
							\RAN\Admin\Component\AdminIcon::print_provider( $documentation_chapter_extensions[ $chapter_id ] ?? null, '', 14, true );
						} else {
							\RAN\Admin\Component\AdminIcon::print_extension( $documentation_chapter_extensions[ $chapter_id ] ?? null, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 14, true );
						}
						?>
						<span><?php echo esc_html( $chapter['title'] ); ?></span>
					</h4>
					<ul class="ran-booster-documentation__index-list">
						<?php foreach ( $chapter['items'] as $documentation_index_item ) { ?>
							<li><a class="ran-booster-documentation__index-link" href="#<?php echo esc_attr( $documentation_index_item['id'] ); ?>"><?php echo esc_html( $documentation_index_item['summary'] ); ?></a></li>
						<?php } ?>
					</ul>
				</div>
			<?php } ?>
		</div>
		<p class="ran-booster-documentation__search-hint">
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: 1: macOS search shortcut formatted in kbd, 2: Windows and Linux search shortcut formatted in kbd. */
					esc_html__( 'Search this page with %1$s or %2$s', 'ran-booster' ),
					'<kbd>⌘F</kbd>',
					'<kbd>Ctrl+F</kbd>'
				)
			);
			?>
		</p>
	</nav>
</div></div></div>
</div>
<section class="ran-booster-documentation__main">
	<div class="ran-booster-page-shell__body">
		<div class="ran-booster-documentation__sections">
		<section class="ran-booster-documentation__chapter" aria-labelledby="<?php echo esc_attr( $chapters['core']['heading_id'] ); ?>">
			<h3 id="<?php echo esc_attr( $chapters['core']['heading_id'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'compass', 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $chapters['core']['title'] ); ?></span></h3>
		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-quick-start" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1"<?php echo $documentation_initial_open ? '' : ' open'; ?>>
			<summary><?php esc_html_e( 'Quick start', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<p><a href="#ran-booster-requirements"><?php esc_html_e( 'Check the requirements before you start.', 'ran-booster' ); ?></a></p>
				<ol>
					<li>
						<strong><?php esc_html_e( 'Install a package.', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: 1: Install a plugin link, 2: install a theme link. */
								esc_html__( '%1$s or %2$s, then choose a public repository and branch. No credential is required.', 'ran-booster' ),
								'<a href="' . esc_url( $install_plugin_url ) . '">' . esc_html__( 'Install a plugin', 'ran-booster' ) . '</a>',
								'<a href="' . esc_url( $install_theme_url ) . '">' . esc_html__( 'install a theme', 'ran-booster' ) . '</a>'
							)
						);
						?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Add private access only if needed.', 'ran-booster' ); ?></strong>
						<?php esc_html_e( 'If anonymous access fails, open the Git provider settings and save the narrowest credential that works for this site.', 'ran-booster' ); ?>
						<?php if ( array() !== $provider_documentation ) { ?>
							<ul class="ran-booster-documentation__inline-links">
								<?php foreach ( $provider_documentation as $provider_guide ) { ?>
									<?php if ( isset( $provider_guide['code'], $provider_guide['label'], $tab_urls[ $provider_guide['code'] ] ) ) { ?>
										<li><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $tab_urls[ $provider_guide['code'] ] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print_provider( $documentation_provider_extension( $provider_guide ), '', 15, true ); ?><span><?php echo esc_html( $provider_guide['label'] ); ?></span></a></li>
									<?php } ?>
								<?php } ?>
							</ul>
						<?php } ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Verify the result.', 'ran-booster' ); ?></strong>
						<?php esc_html_e( 'Use Troubleshooting to check this site, then enable Push-to-Deploy only for packages that should update from signed webhooks.', 'ran-booster' ); ?>
						<a href="<?php echo esc_url( $troubleshooting_url ); ?>"><?php esc_html_e( 'Open Troubleshooting', 'ran-booster' ); ?></a>.
					</li>
				</ol>
			</div>
		</details>
		</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-requirements" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'Requirements', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<p><strong><?php esc_html_e( 'Current limitation:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'This plugin currently supports single-site WordPress installations only. Multisite and network activation are not supported at this time.', 'ran-booster' ); ?></p>
				<p><strong><?php esc_html_e( 'Database:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Use MySQL 8.0 or newer or MariaDB 10.11 or newer with InnoDB available. MySQL 8.4 LTS is recommended for production. SQLite, PostgreSQL and unverified database-translation drop-ins are not supported.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'If an active site moves outside that database envelope, Booster leaves its stored data unchanged and pauses package storage, Transporter and deployments. Restore a supported database, then use read-only Troubleshooting to confirm compatibility. For planned moves, keep the normal site backup and a current Transporter Blueprint; Booster does not convert custom tables between database engines.', 'ran-booster' ); ?></p>
				<p><strong><?php esc_html_e( 'PHP:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'PHP 8.3 or newer is required. PHP 8.4 or newer is recommended.', 'ran-booster' ); ?></p>
			</div>
		</details>
		</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-portability-guidance" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'Move packages between sites', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<h4><?php esc_html_e( 'Move managed packages without copying a development checkout', 'ran-booster' ); ?></h4>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: node_modules folder name formatted as code. */
							esc_html__( 'A Transporter Blueprint is a ZIP file that records the Booster-managed packages you select on this site and where their repos live. It is not a copy of the plugin or theme files installed here. The site that opens the Blueprint downloads its files from the committed repository, so local uncommitted changes, and local-only %s folders, and other ignored and uncommitted dependencies are never included.', 'ran-booster' ),
							'<code>node_modules</code>'
						)
					);
					?>
				</p>
				<h4><?php esc_html_e( 'Before a database or environment move', 'ran-booster' ); ?></h4>
				<ol>
					<li><?php esc_html_e( 'Export a current Transporter Blueprint containing every managed package.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Optionally include the selected packages’ file-stored repository credentials in the password-protected archive.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Preview the ZIP successfully and retain a copy off-site.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Keep the normal database and filesystem backup.', 'ran-booster' ); ?></li>
				</ol>
				<p><?php esc_html_e( 'Complete database copies inside the supported MySQL or MariaDB and InnoDB envelope are best effort. A Transporter Blueprint is the supported reconstruction route when the copied Booster tables cannot be trusted, but the target database must still satisfy Booster’s requirements. Booster does not convert custom tables between database engines.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Deployment attempts and delivery-replay history, webhook secrets and hooks registered with the Git provider, constants, locks and worker state, and source deployment policy remain target-local. Every installed or connected package starts with deployment Disabled, so an administrator must deliberately choose a new target policy.', 'ran-booster' ); ?></p>
				<p><strong><?php esc_html_e( 'Transporter workflow:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Select packages for a Transporter Blueprint on this site, open it on the other site, review what would change for each package, then apply only the selected changes. Excluded and unchecked packages remain untouched. Reviewing a Transporter Blueprint never installs anything, changes package settings, or stores the uploaded file — nothing happens until you apply it.', 'ran-booster' ); ?></p>
				<p><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $portability_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'transporter', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Open Transporter', 'ran-booster' ); ?></span></a></p>

				<h4><?php esc_html_e( 'Step-by-step: moving a package to another site', 'ran-booster' ); ?></h4>
				<ol>
					<li><?php esc_html_e( 'Commit and push the exact branch, tag or commit you want the other site to install. A Transporter Blueprint never includes uncommitted local changes.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'If you are actively editing a package’s files on this site, set it to Disabled first so the Transporter Blueprint does not propose replacing files you are working on. Use Manual only when you want administrators on the other site to be able to update it through Booster.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Choose which managed plugins and themes to include, then create a Transporter Blueprint. Credential transfer applies only to those selected packages and only when their credential is stored as a file rather than, for example, a constant. A package-only ZIP is unencrypted; including credentials requires a password, which seals them.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'On the other site, upload the ZIP, enter its password if you set one, then select Review Transporter Blueprint. Booster shows which packages it can install or connect and which are already managed, protected, or blocked. An already-managed row can import its verified Blueprint credential without changing package settings; select only the actions you want Booster to apply.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Apply only the changes you choose. Booster re-reads the ZIP and re-checks each package and repository right before applying it, so if something changed since your review, that one change is skipped safely and the others continue.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'On the other site, confirm repository access works and the package behaves as expected. Set up Push-to-Deploy separately, and only once that site is ready to receive automatic deployments.', 'ran-booster' ); ?></li>
				</ol>
			</div>
		</details>
		</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-file-protection" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'Protect your files and know what actually moves', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<h4><?php esc_html_e( 'Local development', 'ran-booster' ); ?></h4>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: .git code literal, 2: .svn code literal, 3: .hg code literal, 4: .bzr code literal. */
							esc_html__( 'Booster never overwrites a package folder that holds %1$s, %2$s, %3$s or %4$s. The check covers the package folder itself, not parent folders. Such a package shows a Working copy badge, and its updates and reinstalls are unavailable.', 'ran-booster' ),
							'<code>.git</code>',
							'<code>.svn</code>',
							'<code>.hg</code>',
							'<code>.bzr</code>'
						)
					);
					?>
				</p>
				<p><?php esc_html_e( 'To let Booster manage the files again, push or back up your local work first, then move the version-control folder out of the package folder — do not delete it, or unpushed commits and local history are lost. Protection stays active until the version-control marker leaves the package folder; once it is gone, the next update or reinstall replaces the files with no need to stop managing or connect again. Folders without version control have no such protection: set Updates to Disabled while you edit them.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'WordPress local or development configuration and localhost addresses provide development context. Debug mode or a nonstandard port alone does not establish that a site is local. These signals do not establish whether incoming webhooks can reach it.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'For folders without version control, Booster can still download and replace managed plugins and themes on a local site. A local site running an official Booster release may also receive updates for Booster itself. Protection of Booster’s own source checkout is a separate policy; review its effective update status in Settings or Troubleshooting. Dismissing local-development guidance changes neither that protection nor any package’s Updates setting.', 'ran-booster' ); ?></p>
				<h4><?php esc_html_e( 'Deployment modes protect files you are editing', 'ran-booster' ); ?></h4>
				<ul>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Disabled deployment mode label formatted as bold. */
								esc_html__( '%s blocks Booster branch reinstalls and push deployments, and suppresses managed release update offers. Use this for a package whose files on disk you are currently editing.', 'ran-booster' ),
								'<strong>' . esc_html( _x( 'Disabled', 'updates policy', 'ran-booster' ) ) . '</strong>'
							)
						);
						?>
					</li>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Manual deployment mode label formatted as bold. */
								esc_html__( '%s allows an administrator-triggered branch reinstall but blocks Push-to-Deploy. For release-managed packages, it preserves WordPress’s existing automatic-update decision; it does not guarantee that automatic updates are disabled.', 'ran-booster' ),
								'<strong>' . esc_html__( 'Manual', 'ran-booster' ) . '</strong>'
							)
						);
						?>
					</li>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Automatic deployment mode label formatted as bold. */
								esc_html__( '%s allows authenticated matching branch pushes to deploy, or enables WordPress automatic updates for validated published releases, according to the package’s source.', 'ran-booster' ),
								'<strong>' . esc_html__( 'Automatic', 'ran-booster' ) . '</strong>'
							)
						);
						?>
					</li>
				</ul>
				<p><?php esc_html_e( 'Booster never changes a package’s mode on its own. It may show a reminder when WordPress reports a local or development environment, plugin or theme development mode is active, WP_DEBUG is enabled, the site uses localhost or a loopback address, or its URL has a nonstandard port. These are safety hints only: Booster will not switch a package to Disabled or Manual for you. Choose each package’s mode explicitly.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'These settings govern Booster-managed replacement paths; they do not lock files against other tools. Manual and Automatic can replace local edits. Choose Disabled for each package you are editing.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Incoming branch-deployment webhooks are generally unavailable on local or private domains. A public tunnel can make a local site reachable when the actual configured callback meets the existing public HTTPS requirements. URL acceptance is not a reachability test or proof of authenticated delivery.', 'ran-booster' ); ?> <a href="<?php echo esc_url( $admin_url . '?page=ran-booster&tab=documentation#ran-booster-push-to-deploy' ); ?>"><?php esc_html_e( 'Read the Push-to-Deploy guide.', 'ran-booster' ); ?></a></p>

				<h4 id="ran-booster-working-copies" tabindex="-1"><?php esc_html_e( 'Working copies', 'ran-booster' ); ?></h4>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: .git code literal, 2: .svn code literal, 3: .hg code literal, 4: .bzr code literal. */
							esc_html__( 'Booster checks each installed plugin or theme folder for local version-control markers: %1$s, %2$s, %3$s or %4$s — whether stored as a directory, a file (such as a Git worktree or submodule pointer) or a symlink.', 'ran-booster' ),
							'<code>.git</code>',
							'<code>.svn</code>',
							'<code>.hg</code>',
							'<code>.bzr</code>'
						)
					);
					?>
				</p>
				<p><?php esc_html_e( 'Using the optional Connect an installed plugin or Connect an installed theme selector on Add a plugin or Add a theme, you can still connect a version-controlled working copy without changing any files so it appears in your inventory and can be included in a Transporter Blueprint. Initial Connect locks Updates to Disabled for a working copy; on the package edit screen Updates remains editable, while Booster continues to disable and refuse branch reinstalls, Push-to-Deploy replacements and published release updates until the version-control marker is gone so uncommitted edits and local repository history are never overwritten.', 'ran-booster' ); ?></p>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: .git code literal. */
							esc_html__( 'Do not delete %s or another version-control folder in place — doing so destroys local history and unpushed commits. To let Booster manage updates on this site, push or back up your local work first, then either move the version-control folder out of the plugin or theme directory, or remove the Booster connection, move the working copy out of the plugins or themes directory and install a clean copy through Booster. Once a clean, non-version-controlled copy is in place, set Updates to Manual or Automatic.', 'ran-booster' ),
							'<code>.git</code>'
						)
					);
					?>
				</p>

				<h4><?php esc_html_e( 'What a Transporter Blueprint includes', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'A Transporter Blueprint records only the Booster-managed plugins and themes selected on the source site. It can optionally include file-stored repository credentials used by those selected packages inside a password-protected ZIP. The ZIP password is only used for that one request and is never saved anywhere. When a package is installed or connected from a Transporter Blueprint, it starts with deployment Disabled.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'A Transporter Blueprint does not include WordPress content, uploads, the database, the package files themselves, constants, webhook secrets, hooks registered with the Git provider, deployment attempts or delivery-replay history, locks or worker state, or source deployment policy. Push-to-Deploy is always configured separately on each site.', 'ran-booster' ); ?></p>

				<h4><?php esc_html_e( 'Prepare the branch you are deploying', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Booster installs exactly what is committed to the repository ref you select. It does not remove files, run build tools or install dependencies on the target site.', 'ran-booster' ); ?></p>
				<ul>
					<li><?php esc_html_e( 'You, or the package’s maintainer, are responsible for what the repository’s ignore, build and release process leaves in that ref.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Include compiled or built assets and anything the package needs at runtime.', 'ran-booster' ); ?></li>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: node_modules folder name formatted as code. */
								esc_html__( '%s is normally only needed to build the package, so it should usually be excluded from the ref.', 'ran-booster' ),
								'<code>node_modules</code>'
							)
						);
						?>
					</li>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: vendor directory name formatted as code. */
								esc_html__( 'Include the Composer %s directory if the package needs it at runtime and does not install it itself.', 'ran-booster' ),
								'<code>vendor</code>'
							)
						);
						?>
					</li>
				</ul>
			</div>
		</details>
		</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-credential-storage" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'Credential storage, retention and removal', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<h4><?php esc_html_e( 'Where credentials are stored', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Prerelease restart required: before installing this version on an installation using secrets.json, export any configuration and repository credentials you want to keep, remove the old Booster stack and verify its owned state has been cleared. Provision fresh storage, then review a Transporter import or connect existing packages again. Old files are never discovered, renamed or deleted automatically. Transporter does not restore webhook secrets or remote hooks.', 'ran-booster' ); ?></p>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: RAN_BOOSTER_ENCRYPTED_SECRETS_DIR constant formatted as code, 2: example PHP path expression formatted as code. */
							esc_html__( 'Booster stores repository credentials and webhook secrets as authenticated ciphertext in a private JSON file outside the WordPress and plugin directories. On single-site POSIX installations, Settings offers automatic setup when Booster can establish a private location from the reported web-server root and local checks. If automatic setup is unavailable, define %1$s as a private directory on durable local storage. The configured value must evaluate to an absolute canonical path. In wp-config.php, an expression such as %2$s resolves relative to the configuration file. Verify the resulting location before using it. The directory must be owned by PHP, readable and writable by PHP, and mode 0700; Booster manages ran-booster-store.json inside it. Raw unanchored relative strings are rejected because web, cron and CLI processes may have different working directories. Booster never displays a saved secret back to you once it is stored.', 'ran-booster' ),
							'<code>RAN_BOOSTER_ENCRYPTED_SECRETS_DIR</code>',
							"<code>dirname( __DIR__ ) . '/private/ran-booster'</code>"
						)
					);
					?>
				</p>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: ran_booster_secrets_key_v1 option name formatted as code. */
							esc_html__( 'The file and lock are owner-only. Its independent encryption key is held in the non-autoloaded %s WordPress option, so neither the filesystem nor database alone contains usable credentials. Restore the matching encrypted file and database key from the same backup, and protect that backup as secret material.', 'ran-booster' ),
							'<code>ran_booster_secrets_key_v1</code>'
						)
					);
					?>
				</p>
				<p><?php esc_html_e( 'Booster records this site’s normalized address inside the encrypted credentials file when credentials are saved or confirmed. If a different site address opens that file (for example after copying a live site to staging on the same server), Booster warns in Overview, Settings → Secure credential storage, and WordPress Site Health without showing the other site’s address or blocking operations. If another site shares the storage folder, give this site its own folder before changing credentials or deleting Booster; if this site already has its own folder (including after copying the encrypted file into a separate folder) or its address changed, open Settings → Secure credential storage and select This storage belongs to this site to record this site’s address and clear the warning. The check does not catch a copy that keeps the same site address, and the first site to save a credential after updating is the one recorded (if that is a copy, the original site shows the warning instead). If two sites still share one file, confirming on one clears the warning there and causes the other site to show it.', 'ran-booster' ); ?></p>

				<p><?php esc_html_e( 'Each administrator can dismiss their own credential expiry reminders. A five-day snooze is available only when every credential in the reminder expires more than five days from now. A new or replaced expiry will warn you again. Acknowledging a deployment failure banner does not resolve the incident.', 'ran-booster' ); ?></p>

					<h4 id="ran-booster-manual-storage-override" tabindex="-1"><?php esc_html_e( 'Use a different storage location', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'When you configure credential storage yourself, you are responsible for keeping it private. Choose a directory outside every location the web server serves, including aliases, and verify it stays private.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Use a durable directory owned by the same PHP process user used by WordPress web, cron and CLI requests. The directory must use mode 0700. Do not add group access as a workaround: Booster deliberately requires owner-only access. Define the preferred directory constant in wp-config.php before WordPress loads plugins; Booster creates and manages ran-booster-store.json and ran-booster-store.json.lock inside it with mode 0600:', 'ran-booster' ); ?></p>
				<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: storage directory constant', 'ran-booster' ); ?>"><code>define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/absolute/private/path' );</code></pre>
				<p><?php esc_html_e( 'In wp-config.php, __DIR__ is the directory containing wp-config.php and dirname( __DIR__ ) is its parent. If wp-config.php is in public_html, do not append public_html again: choose a sibling directory outside it. Every existing parent directory must let the PHP process traverse it; on shared hosting that may require a host-managed execute permission or ACL on an ancestor. The final Booster storage directory must still be owned by PHP and mode 0700.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'To use a hosting environment variable, bridge it to the PHP constant in wp-config.php. An environment variable by itself is not read by Booster:', 'ran-booster' ); ?></p>
				<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: storage directory from an environment variable', 'ran-booster' ); ?>"><code>$ran_booster_secrets_dir = getenv( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' );
if ( is_string( $ran_booster_secrets_dir ) &amp;&amp; '' !== trim( $ran_booster_secrets_dir ) ) {
	define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $ran_booster_secrets_dir );
}</code></pre>
				<p>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: require keyword, 2: wp-cron.php filename. */
							esc_html__( 'Booster accepts a path set this way, or after a %1$s, computed definition, or custom PHP, only when PHP knows the site’s document root. A server cron job that runs %2$s directly with PHP doesn’t, so it will refuse the path. If you use one, write the path as plain text before any %1$s, computed definition, or custom PHP instead.', 'ran-booster' ),
							'<code>require</code>',
							'<code>wp-cron.php</code>'
						),
						array( 'code' => array() )
					);
					?>
				</p>
				<p><?php esc_html_e( 'If credentials already exist, move or restore ran-booster-store.json, ran-booster-store.json.lock and the matching database key together. If another site still uses this folder, copy the file and its lock instead, and leave the originals in place. Do not create an empty secrets file or copy only the encrypted file. When a Booster-managed path is configured and either the file or database key is permanently unavailable, the protected Settings storage section can offer an explicit typed reset after Booster verifies the remaining filesystem material and private path; when no storage path constant is configured on a copied or staging site, Settings instead offers an explicit typed database-key reset (RESET DATABASE KEY) that removes only the database encryption key option without checking or changing any files on disk, discarding unrecoverable credentials and webhook secrets before fresh isolated storage can be initialized.', 'ran-booster' ); ?></p>
				<h4><?php esc_html_e( 'Moving credentials between sites', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'A plugin ZIP export or a database-only site migration cannot recreate the encrypted store. Transporter, described above, is the supported way to move selected repository credentials: it protects them inside the Transporter Blueprint ZIP, confirms repository identity and access on the target, and re-encrypts them with the target site’s key. Installing or connecting a package associates the imported credential with that package. Credential-only recovery for an already-managed package imports the credential under a new target-local ID but deliberately leaves the package’s saved credential selection unchanged; assign the recovered credential through the package settings if needed. Constants, webhook secrets and credentials already saved on the target are never exported. When Transporter is not the right fit, add credentials directly through the Git provider settings screens on the target site, or use the supported deployment constants instead.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Do not overwrite an existing target site’s credentials file. If you ever need to restore the whole file as a recovery step, keep a copy of the target’s existing file first, and treat that restore as something only an approved recovery process should do.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Keep the encrypted file and key protected, and exclude the file from version control and from any release archive.', 'ran-booster' ); ?></p>

				<h4><?php esc_html_e( 'What happens on uninstall', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Deactivating Booster keeps all credentials, package settings and deployment history in place. Deleting Booster through WordPress is the permanent local cleanup action: it removes both Booster custom tables, the encrypted credentials file and its separate database key, other Booster options, user notices, scheduled work, locks and temporary Logging capture. If Booster cannot verify or remove one of those artifacts safely, WordPress keeps the plugin files so an administrator can correct the problem and retry.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Before deleting Booster, export a password-protected Transporter Blueprint with the selected packages and any file-stored repository credentials they use that you may need. A Transporter Blueprint does not include webhook secrets, webhook registrations on the Git provider, deployment history or constants, and every restored package starts with deployment Disabled.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Uninstall cannot revoke Git provider credentials or remove remote webhooks. Revoke credentials with each Git provider and remove remote hooks before uninstalling. Booster removes only the exact wp-config.php storage definition it created; any manually authored storage definition remains under the site operator’s control.', 'ran-booster' ); ?></p>
			</div>
		</details>
		</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-installing-and-managing-packages" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'Installing and managing packages', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<p><?php esc_html_e( 'Choose a Git provider, then search for a repository or enter its account and name manually. Booster resolves repository visibility, stable identity, and the default branch before installation.', 'ran-booster' ); ?></p>
				<ul>
					<li><a href="<?php echo esc_url( $install_plugin_url ); ?>"><?php esc_html_e( 'Install a plugin', 'ran-booster' ); ?></a></li>
					<li><a href="<?php echo esc_url( $install_theme_url ); ?>"><?php esc_html_e( 'Install a theme', 'ran-booster' ); ?></a></li>
					<li><a href="<?php echo esc_url( $manage_plugins_url ); ?>"><?php esc_html_e( 'Manage deployed plugins', 'ran-booster' ); ?></a></li>
					<li><a href="<?php echo esc_url( $manage_themes_url ); ?>"><?php esc_html_e( 'Manage deployed themes', 'ran-booster' ); ?></a></li>
				</ul>
				<p><?php esc_html_e( 'A saved credential is required only when the selected repository is private or otherwise inaccessible anonymously. Keep the configured branch aligned with the branch you intend to deploy.', 'ran-booster' ); ?></p>

				<h4 id="ran-booster-connecting-packages" tabindex="-1"><?php esc_html_e( 'Connecting an installed plugin or theme', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Use the optional Connect an installed plugin or Connect an installed theme selector on Add a plugin or Add a theme to connect a package that is already installed on this site. On a normal installation, connecting replaces the installed files from the verified branch or release package; for a version-controlled working copy, connecting leaves files untouched with Updates locked to Disabled.', 'ran-booster' ); ?> <a href="#ran-booster-working-copies"><?php esc_html_e( 'Read about working copies.', 'ran-booster' ); ?></a></p>
				<p><?php esc_html_e( 'When connecting on Branch, Booster verifies that the chosen branch contains the installed plugin’s main .php file (matching its WordPress plugin basename) or the theme’s style.css at the repository root or in the configured Subdirectory. If Booster reports that the main file is missing, check three things:', 'ran-booster' ); ?></p>
				<ul>
					<li><?php esc_html_e( 'Confirm that the Branch name matches the branch where the package lives.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Confirm the Subdirectory path if the plugin or theme is stored inside a repository subdirectory.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'If the main plugin .php file was renamed in the repository compared with the installed copy, restore the matching filename in the repository or install the package cleanly from the repository instead of connecting the older copy.', 'ran-booster' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'Installed WordPress.org plugins and themes without an Update URI header can be connected to a tracked Branch when Branch sources are allowed in Settings or by constant. WordPress.org updates pause while Booster manages the package; for a normal (non-working-copy) installation, replacing an active plugin’s or theme’s files runs the branch code immediately. If you stop managing it or deactivate Booster, Booster stops pausing WordPress.org updates — if the installed package is still eligible on WordPress.org, updates can return and replace the branch copy. Releases can’t connect a WordPress.org package. To use Releases, first upload a release ZIP whose Update URI header names its repository, replacing the installed copy, then connect it.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Some installed plugins and themes appear disabled under Can’t be connected because Booster cannot safely manage or replace them: packages already managed by Booster, Booster itself, loose single-file plugins placed directly in wp-content/plugins/ without their own folder, must-use plugins or drop-ins, WordPress.org packages while branch sources are paused or with an explicit Update URI header, packages updated by another updater or an inactive Git provider, and packages that WordPress has not yet checked for updates.', 'ran-booster' ); ?></p>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Update URI: false package header formatted as code. */
							esc_html__( 'Opening Add a plugin or Add a theme runs WordPress’s update check automatically when an installed package without an Update URI header has not been checked yet. When that check cannot run (for example, if the site cannot reach WordPress.org or on a multisite subsite), run Dashboard → Updates → Check again, or add %s to the package header, so the package becomes connectable.', 'ran-booster' ),
							'<code>Update URI: false</code>'
						)
					);
					?>
				</p>

				<h4><?php esc_html_e( 'Large repository archives', 'ran-booster' ); ?></h4>
					<p>
					<?php
						/* translators: %s: registered repository provider labels. */
						echo esc_html( sprintf( __( '%s provide Booster with a ZIP of the whole repository. Choosing a plugin or theme subdirectory does not make that download smaller. Keep development-only trees such as committed node_modules, caches, test artifacts and unused build output out of the deployed repository ref.', 'ran-booster' ), $archive_provider_labels ) );
					?>
						</p>
				<?php if ( $archive_limit_status['valid'] && null !== $compressed_limit_mi_b && null !== $expanded_limit_mi_b ) { ?>
					<p>
						<?php
						$archive_limit_message = sprintf(
							/* translators: 1: compressed ZIP limit in MiB, 2: expanded ZIP limit in MiB. */
							__( 'This site currently allows repository ZIPs up to %1$d MiB compressed and %2$d MiB expanded.', 'ran-booster' ),
							$compressed_limit_mi_b,
							$expanded_limit_mi_b
						);
						echo esc_html( $archive_limit_message );
						?>
					</p>
				<?php } else { ?>
					<p><strong><?php esc_html_e( 'Archive deployments are currently blocked:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES must be an integer from 1 MiB through 536,870,911 bytes (just under 512 MiB).', 'ran-booster' ); ?></p>
				<?php } ?>
				<p><?php esc_html_e( 'Adjust the compressed limit in Booster Settings. A target-local constant overrides and locks that preference:', 'ran-booster' ); ?></p>
				<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: download limit constant', 'ran-booster' ); ?>"><code>define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 150 * 1024 * 1024 );</code></pre>
				<p><?php esc_html_e( 'The value may range from 1 MiB through 536,870,911 bytes (just under 512 MiB). Booster derives a separate expanded-content limit four times as large and still applies entry-count, path, identity and free-space checks. It does not set installed size or History retention. It affects branch-source manual installs and updates, webhook updates, and package installation from a Transporter Blueprint. GitHub release inspection, installation and managed updates also use the compressed limit; the release updater has separate expansion safeguards. Extension downloads and Blueprint file imports have independent bounds.', 'ran-booster' ); ?></p>

				<h4 id="ran-booster-package-requirements" tabindex="-1"><?php esc_html_e( 'Plugin and theme requirements', 'ran-booster' ); ?></h4>
				<ul>
					<li><strong><?php esc_html_e( 'Owned directory required:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Plugins must live in their own folder (wp-content/plugins/<folder>/<main-file>.php). A single-file plugin inside its own folder is supported; loose single-file plugins placed directly in wp-content/plugins/my-plugin.php with no folder are not supported because Booster deploys, verifies, locks and rolls back an owned directory. Themes must live in their own folder (wp-content/themes/<folder>/style.css).', 'ran-booster' ); ?></li>
					<li><strong><?php esc_html_e( 'Folder name and repository alignment:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'For new installs, Booster creates a valid package folder derived from the repository name (or the configured Branch subdirectory name). When connecting an installed package on Branch, the installed folder name does not need to match the repository name; Booster targets the installed package’s own folder. For Published releases, the release ZIP’s single top-level folder must match the installed folder name, as WordPress requires.', 'ran-booster' ); ?></li>
					<li>
						<strong><?php esc_html_e( 'Minimum WordPress headers:', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: link to the Published release requirements section. */
								esc_html__( 'Plugins need at least one valid top-level .php file inside the package folder with a Plugin Name header and unambiguous main-file discovery. Themes need a style.css file at the package root with a Theme Name header. See %s for the additional headers (Version, Update URI, Requires PHP and Requires at least) and repository-root rule needed for Releases.', 'ran-booster' ),
								'<a href="#ran-booster-release-requirements">' . esc_html__( 'Published release requirements', 'ran-booster' ) . '</a>'
							)
						);
						?>
					</li>
					<li><strong><?php esc_html_e( 'Monorepo subdirectories:', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Repository subdirectories are supported on Branch only. Published releases require the plugin or theme at the repository root.', 'ran-booster' ); ?></li>
					<li>
						<strong><?php esc_html_e( 'Exclusions:', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: link to the Working copies section. */
								esc_html__( 'Booster does not manage its own plugin directory as a package. For folders under local version control (.git, .svn, .hg or .bzr), see %s.', 'ran-booster' ),
								'<a href="#ran-booster-working-copies">' . esc_html__( 'Working copies', 'ran-booster' ) . '</a>'
							)
						);
						?>
					</li>
				</ul>

				<h4 id="ran-booster-release-requirements" tabindex="-1"><?php esc_html_e( 'Published release requirements', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Booster accepts a GitHub release when:', 'ran-booster' ); ?></p>
				<ol>
					<li><?php esc_html_e( 'The plugin or theme is at the repository root. Managed Published releases and connecting a version-controlled working copy without replacing files require an exact Update URI of https://github.com/owner/repo on the installed copy as well as inside the release ZIP. When connecting an installed plugin or theme by replacing its files from a release, Booster validates that exact Update URI inside the release ZIP rather than requiring it on the existing files beforehand.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'The release is published, not a draft, and tagged like v1.2.3 or 1.2.3, optionally with a suffix such as -rc.1.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'It has exactly one .zip asset, named with letters, digits, dots, underscores or hyphens (starting with a letter or digit, 220 characters at most) and within this site’s compressed size limit, 50 MiB by default. Other asset types are allowed.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'The ZIP has one top-level folder named exactly like the installed folder, holding the main plugin file or style.css.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Inside, the Plugin Name or Theme Name, Version, Update URI, Requires PHP and Requires at least headers are present. Version matches the tag without its leading v, so tag v1.2.3 needs Version: 1.2.3.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'File paths are plain ASCII and avoid \\ : < > " | ? *.', 'ran-booster' ); ?></li>
				</ol>
				<p><?php esc_html_e( 'Immutable releases, manifests, checksums and signatures are not required for Manual updates. GitHub’s automatic source archives are not used, so a release without an uploaded ZIP is not accepted. If your workflow builds the ZIP, attach it with:', 'ran-booster' ); ?></p>
				<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: attach the release ZIP', 'ran-booster' ); ?>"><code>gh release upload "$TAG" my-package.zip</code></pre>
				<p><?php esc_html_e( 'For a GitHub repository-root package, its package settings also offer an optional Set up automated releases with GitHub Actions workflow you can copy into .github/workflows/release.yml. Pushing a v* tag builds a ZIP from committed files only, verifies the package headers and PHP syntax, and publishes the GitHub release (marking hyphenated tags such as v1.2.3-rc.1 as prereleases). Adapt its build step if your package needs Composer dependencies or compiled assets, or use any release workflow that attaches one valid ZIP.', 'ran-booster' ); ?></p>
				<h4 id="ran-booster-automatic-release-updates" tabindex="-1"><?php esc_html_e( 'Automatic updates from releases', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'By default, Automatic installs a release only if the Git host has locked it, so its files can’t be replaced. The host must also report the exact commit and the ZIP’s SHA-256, and vouch for the release. GitHub does all of this for an immutable release.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Allow automatic updates from mutable releases skips those checks for every package on this site that uses Releases and Automatic. Someone with write access to a repository could then replace a ZIP after it’s published, and your site would install it without asking. If your Git host can lock releases, do that instead. The setting turns itself off if the site’s address changes.', 'ran-booster' ); ?></p>
				<h4 id="ran-booster-skipped-releases" tabindex="-1"><?php esc_html_e( 'Why published releases may be skipped', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'The release picker shows observations from its current bounded search, including skipped releases and whether the search stopped early. An empty search does not prove that the repository has no releases.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Listing checks release metadata. Selecting a release inspects its exact ZIP, including its published digest. Automatic preflight considers at most two candidates and continues only after incompatibility.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Open a managed package’s Releases settings or choose Releases while adding a package to see its current search. Troubleshooting does not fetch or retain that list.', 'ran-booster' ); ?></p>
				<p><a href="<?php echo esc_url( $manage_plugins_url ); ?>"><?php esc_html_e( 'Manage plugins', 'ran-booster' ); ?></a> · <a href="<?php echo esc_url( $manage_themes_url ); ?>"><?php esc_html_e( 'Manage themes', 'ran-booster' ); ?></a></p>
				<h4 id="ran-booster-release-runtime" tabindex="-1"><?php esc_html_e( 'Published release runtime and protocol conflicts', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Booster shares one published-release updater runtime with WordPress and any other plugin bundling a compatible RAN updater library. If another active plugin loads an incompatible updater protocol, or if runtime selection or handoff fails, Booster keeps published-release updates inactive for affected packages instead of running a conflicting update.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'No package setting can clear a runtime or protocol conflict. Confirm this site meets PHP and WordPress requirements, update Booster and any plugin bundling a RAN updater to compatible versions, and review Troubleshooting → Installation for active component versions.', 'ran-booster' ); ?> <a href="<?php echo esc_url( add_query_arg( 'panel', 'installation', $troubleshooting_url ) ); ?>"><?php esc_html_e( 'Open Troubleshooting installation', 'ran-booster' ); ?></a>.</p>
				<h4><?php esc_html_e( 'Branch sources, preview releases and older releases', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'On a local or development site, Branch sources are always enabled. On any other site, Branch sources are paused until an administrator turns on Allow branch sources in Booster Settings. That saved setting is bound to the site’s address, ignoring the http/https scheme, a leading www. on a multi-label host and a trailing slash. A database copied from staging to live therefore arrives with Branch sources off. Overview shows a Needs attention entry while Branch packages are paused, until you turn the setting on again for the live address.', 'ran-booster' ); ?></p>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: RAN_BOOSTER_ALLOW_BRANCH_SOURCES constant formatted as code. */
							esc_html__( 'To control Branch sources in code, define %s in wp-config.php: set it to false to lock production off regardless of database copies, or true to keep an environment enabled:', 'ran-booster' ),
							'<code>RAN_BOOSTER_ALLOW_BRANCH_SOURCES</code>'
						)
					);
					?>
				</p>
				<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: branch sources constant', 'ran-booster' ); ?>"><code>define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', false );</code></pre>
				<p><?php esc_html_e( 'Published releases — including Preview releases — are never paused by a site setting. Preview releases work on every site by enabling Include preview releases on the package. To install an older release from a package’s release list, set Updates to Manual and confirm the “I understand the database won’t be rolled back.” checkbox at the moment of choice, because replacing code cannot roll back database schema or option changes.', 'ran-booster' ); ?></p>
				<h4 id="ran-booster-deployment-recovery" tabindex="-1"><?php esc_html_e( 'When a deployment stops part-way', 'ran-booster' ); ?></h4>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: Needs attention state label formatted as bold, 2: Unconfirmed state label formatted as bold, 3: .maintenance filename formatted as code. */
							esc_html__( 'If an update stops after files may have changed, Activity marks it %1$s (Branch deployments) or %2$s (Releases updates). For a %1$s Branch deployment, Booster also blocks further deployments until you review it. For a Releases update or a failed %3$s attempt, there is no retry block to clear and only the first two steps apply.', 'ran-booster' ),
							'<strong>' . esc_html__( 'Needs attention', 'ran-booster' ) . '</strong>',
							'<strong>' . esc_html__( 'Unconfirmed', 'ran-booster' ) . '</strong>',
							'<code>.maintenance</code>'
						)
					);
					?>
				</p>
				<ol>
					<li>
						<strong><?php esc_html_e( 'Check the package first:', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Needs attention state label formatted as bold. */
								esc_html__( 'Open Plugins or Themes in WordPress and confirm the package is present, shows the expected version, has the expected activation state, and works on the site. If files are missing or broken, restore the package from a backup before you go on (for a %s Branch deployment, Booster’s Reinstall stays blocked until you allow a retry).', 'ran-booster' ),
								'<strong>' . esc_html__( 'Needs attention', 'ran-booster' ) . '</strong>'
							)
						);
						?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Check for a leftover maintenance file:', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: .maintenance filename formatted as code. */
								esc_html__( 'WordPress creates a %s file in the WordPress root directory while it updates and deletes it when it finishes. A stopped update can leave it behind. WordPress ignores one older than ten minutes, but Booster will not deploy while it exists. Treat the file as in use if it is less than ten minutes old or Activity shows a running deployment; otherwise delete it, then check the package again. Deleting the file does not repair the package.', 'ran-booster' ),
								'<code>.maintenance</code>'
							)
						);
						?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Allow another deployment when ready:', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Needs attention state label formatted as bold. */
								esc_html__( 'For a %s Branch deployment, once the package is in a known state and no deployment is running: if Updates is set to Automatic and you aren’t ready for another deployment, switch it to Manual first. Then open the deployment from Last activity → View details, check the confirmation box, and choose Allow retry. This only clears the block; it does not change package files or replay missed pushes.', 'ran-booster' ),
								'<strong>' . esc_html__( 'Needs attention', 'ran-booster' ) . '</strong>'
							)
						);
						?>
					</li>
				</ol>
				<p><?php esc_html_e( 'If this keeps happening, turn on Logging in Troubleshooting, try again, then review the captured events using the reference from Activity.', 'ran-booster' ); ?> <a href="<?php echo esc_url( $troubleshooting_url ); ?>"><?php esc_html_e( 'Open Troubleshooting', 'ran-booster' ); ?></a>.</p>
			</div>
		</details>
		</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-push-to-deploy" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'Push-to-Deploy', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<p><?php esc_html_e( 'Push-to-Deploy is optional and configured separately on every target site. Use the matching Git provider tab as the source of truth for the secret scope, payload URL, content type and event. Follow that Git provider’s webhook instructions, test delivery, and only then deliberately set the installed package to Automatic. The Push-to-Deploy tab shows one shared receiver: Automated setup opens a repository’s webhook controls, and Manual setup lists the payload URL, content type, event and detailed instructions.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'The Git provider screen reports site readiness, stable repository identity and whether a local webhook secret applies. Local secret coverage means Booster can authenticate a matching delivery; it does not prove that a remote Git provider webhook exists. Configure and verify every remote webhook separately.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'When a Git provider supports automated webhook management, Booster matches the repository’s remote webhook by this site’s exact callback URL — whether Booster set it up or you created it yourself — without storing remote hook IDs. The controls offer three buttons: Set up, Validate and Remove. A button that is unavailable stays visible but disabled, with a reason. While an operation runs its button shows a busy state, and the result appears directly under the buttons. Set up creates or updates the matching hook and requests a ping. Validate checks the remote settings without changing anything and, only if they match, requests a ping; the result shows Settings and Ping lines. An accepted ping request is not proof of signed delivery; only a verified signed delivery is. Remove asks for confirmation, deletes the matching hook at the Git provider, clears Booster’s local verification timestamp, and removes any unchanged webhook secret Booster created for it.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'When Booster has received a verified signed delivery for a repository, the Git provider screen shows Signed delivery received with its timestamp. That is delivery evidence, not proof that a remote webhook still exists: removing a webhook clears its verification timestamp on the repository row while earlier deliveries remain in Activity history.', 'ran-booster' ); ?></p>
				<h4><?php esc_html_e( 'Security, delivery history and hosting', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'HMAC verification authorizes deployment after WordPress accepts the request; it is not DDoS protection for the network, web server, PHP workers or WordPress bootstrap. Use public HTTPS with certificate verification enabled, a unique generated secret for each repository, the Git provider’s JSON delivery option and only the required push event. Rotate or disable a suspected secret.', 'ran-booster' ); ?></p>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: this site's webhook-secret limit per Git provider. */
							__( 'Each Git provider can store 16 webhook secrets by default; this site allows %d. Booster checks a delivery’s signature against every saved secret, plus any secret defined as a constant, before it parses the payload: at most 17 checks by default and 65 at the ceiling. The limit bounds the work an unsigned request can cause. One shared owner secret verifies every repository under that owner, so prefer it when you manage many repositories. If you still need more, raise the limit in wp-config.php, up to 64:', 'ran-booster' ),
							\RAN\Secrets\SecretsFile::webhook_profile_limit()
						)
					);
					?>
				</p>
				<pre tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Code example: webhook-secret limit constant', 'ran-booster' ); ?>"><code>define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 32 );</code></pre>
				<p><?php esc_html_e( 'Any other value uses 16. If the limit falls below the number already saved, Booster refuses that Git provider’s deliveries until you remove secrets. Saved secrets stay editable, except one whose scope the Git provider no longer offers, which can only be removed.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Do not cache, challenge, redirect or transform either accepted callback form: the pretty /wp-json/ route or the equivalent ?rest_route= query route. Proxies must preserve the raw body and signature headers. WordPress may already have buffered the body before Booster runs, so Core enforces its measured 512 KiB limit but does not trust or parse Content-Length as transport protection.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'A Git provider can time out after Booster has durably admitted work. Git provider delivery history remains authoritative for request duration, response status and redelivery. Compare the Git provider identifier with the Git provider request ID shown on a webhook attempt in Booster Activity. Probes, ignored events and zero-target deliveries may create no attempt, so absence from Activity is inconclusive.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'At a trusted edge or host, you may bound body and header size, read time and connections for both callback forms. IP ranges published by the Git provider are optional defense in depth only where the real peer address is trustworthy; keep them current and retain HMAC. Host, Origin, Referer, forwarded headers, reverse DNS, hidden paths and in-WordPress IP checks do not prove webhook identity.', 'ran-booster' ); ?></p>
				<h4 id="ran-booster-webhook-cleanup" tabindex="-1"><?php esc_html_e( 'Retained webhook setup and cleanup', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Switching a package to Published releases does not remove any existing remote webhook or local webhook-secret setup. That package ignores pushes while it remains release-managed, while any branch-managed package using the same repository can continue to need the webhook. Keeping the setup is useful for a temporary switch back and forth.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'For a long-term move to Published releases, a retired site or repository, or a changed callback or credential, review the retained setup. Confirm that no branch-managed package still needs the repository hook or its shared owner secret. Remove the remote Git provider webhook first, then remove only a local webhook secret that is no longer used. Never remove an owner-shared secret merely because one package changed source.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Open the repository webhook settings from the Git provider screen, remove the hook at the Git provider, then use Manage webhook secrets to remove an unused local secret. If ownership or remaining use is uncertain, leave the setup in place.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'The Git provider must be able to reach this WordPress site over public HTTPS. Localhost sites need a development tunnel. Test delivery from the Git provider, then review Deployment activity in Troubleshooting for Booster-managed results.', 'ran-booster' ); ?> <a href="<?php echo esc_url( $troubleshooting_url ); ?>"><?php esc_html_e( 'Open Troubleshooting', 'ran-booster' ); ?></a>.</p>
				<?php foreach ( $provider_documentation as $provider_guide ) { ?>
					<?php if ( ! empty( $provider_guide['setup_available'] ) && isset( $provider_guide['code'], $provider_guide['label'], $provider_guide['webhook'] ) && is_array( $provider_guide['webhook'] ) ) { ?>
						<?php $webhook = $provider_guide['webhook']; ?>
						<section class="ran-booster-documentation__provider-webhook" aria-labelledby="ran-booster-documentation-webhook-<?php echo esc_attr( $provider_guide['code'] ); ?>">
							<h4 id="ran-booster-documentation-webhook-<?php echo esc_attr( $provider_guide['code'] ); ?>" tabindex="-1">
								<?php \RAN\Admin\Component\AdminIcon::print_provider( $documentation_provider_extension( $provider_guide ), '', 16, true ); ?>
								<span>
								<?php
								/* translators: %s: Repository provider name. */
								echo esc_html( sprintf( __( '%s webhook settings', 'ran-booster' ), $provider_guide['label'] ) );
								?>
								</span>
							</h4>
							<dl>
								<dt><?php esc_html_e( 'Git provider location', 'ran-booster' ); ?></dt>
								<dd><?php echo esc_html( $webhook['location'] ?? '' ); ?></dd>
								<dt><?php esc_html_e( 'Payload URL', 'ran-booster' ); ?></dt>
								<dd><code><?php echo esc_html( rest_url( 'ran-booster/v1/webhooks/' . rawurlencode( $provider_guide['code'] ) ) ); ?></code></dd>
								<dt><?php esc_html_e( 'Content type', 'ran-booster' ); ?></dt>
								<dd><code>application/json</code></dd>
								<dt><?php esc_html_e( 'Event', 'ran-booster' ); ?></dt>
								<dd><?php echo esc_html( $webhook['event'] ?? '' ); ?></dd>
							</dl>
							<p>
								<a href="<?php echo esc_url( $webhook['documentation_url'] ?? '' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Webhook setup instructions', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
								<span aria-hidden="true"> · </span>
								<a href="<?php echo esc_url( $webhook['delivery_documentation_url'] ?? '' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Delivery troubleshooting', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
							</p>
							<?php if ( 'bb' === $provider_guide['code'] ) { ?>
								<p><?php esc_html_e( 'For Bitbucket, enable Request History before you need it and treat its request UUID only as a cross-reference; do not assume it remains stable across automatic attempts.', 'ran-booster' ); ?></p>
							<?php } ?>
						</section>
					<?php } ?>
				<?php } ?>
			</div>
			</details>
			</div></div></div>

		<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
		<details id="ran-booster-fix-addon-paused" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'When an add-on is paused', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<p><?php esc_html_e( 'When an add-on’s version does not match Booster’s, the add-on pauses itself and its own help chapter is hidden until both versions match again. Your plugins and themes keep running, but Booster can’t update packages that need the add-on.', 'ran-booster' ); ?></p>
				<ol>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: WordPress Plugins screen name formatted as bold. */
								esc_html__( 'Update the plugin the notice names, under %s in WordPress.', 'ran-booster' ),
								'<strong>' . esc_html__( 'Plugins', 'ran-booster' ) . '</strong>'
							)
						);
						?>
					</li>
					<li><?php esc_html_e( 'If there is no update yet, wait for one. Don’t delete Booster to clear the notice, because that also deletes your saved credentials.', 'ran-booster' ); ?></li>
				</ol>
			</div>
		</details>
		</div></div></div>

		</section>

		<?php foreach ( $prepared_provider_documentation as $prepared_provider_guide ) { ?>
			<?php
			$provider_guide  = $prepared_provider_guide['guide'];
			$provider_code   = isset( $provider_guide['code'] ) && is_string( $provider_guide['code'] ) ? $provider_guide['code'] : '';
			$provider_label  = isset( $provider_guide['label'] ) && is_string( $provider_guide['label'] ) ? $provider_guide['label'] : '';
			$setup_available = ! empty( $provider_guide['setup_available'] );
			$credentials     = isset( $provider_guide['credentials'] ) && is_array( $provider_guide['credentials'] ) ? $provider_guide['credentials'] : array();
			$settings_url    = $tab_urls[ $provider_code ] ?? '';
			?>
			<section class="ran-booster-documentation__chapter" aria-labelledby="<?php echo esc_attr( $chapters[ 'provider-' . $provider_code ]['heading_id'] ); ?>">
				<h3 id="<?php echo esc_attr( $chapters[ 'provider-' . $provider_code ]['heading_id'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print_provider( $documentation_provider_extension( $provider_guide ), '', 16, true ); ?><span><?php echo esc_html( $provider_label ); ?></span></h3>
			<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<details class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" id="ran-booster-documentation-provider-<?php echo esc_attr( $provider_code ); ?>" tabindex="-1">
				<summary>
					<?php
					/* translators: %s: Repository provider name. */
					echo esc_html( sprintf( __( '%s credentials and access', 'ran-booster' ), $provider_label ) );
					?>
				</summary>
				<div class="ran-booster-documentation__content ran-booster-disclosure__body">
					<?php if ( $setup_available ) { ?>
						<h4><?php esc_html_e( 'Minimum credential permissions', 'ran-booster' ); ?></h4>
						<p><?php echo esc_html( $credentials['summary'] ?? '' ); ?></p>
						<?php if ( '' !== $settings_url ) { ?>
							<p><a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $settings_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print_provider( $documentation_provider_extension( $provider_guide ), '', 15, true ); ?><span>
								<?php
								/* translators: %s: Repository provider name. */
								echo esc_html( sprintf( _x( 'Open %s settings', 'Repository provider settings link', 'ran-booster' ), $provider_label ) );
								?>
							</span></a></p>
						<?php } ?>
						<?php if ( ! empty( $credentials['links'] ) && is_array( $credentials['links'] ) ) { ?>
							<h4><?php esc_html_e( 'Provider setup guidance', 'ran-booster' ); ?></h4>
							<ul>
								<?php foreach ( $credentials['links'] as $credential_link ) { ?>
									<?php if ( isset( $credential_link['label'], $credential_link['url'] ) ) { ?>
										<li>
											<a href="<?php echo esc_url( $credential_link['url'] ); ?>" target="_blank" rel="noopener noreferrer">
												<?php echo esc_html( $credential_link['label'] ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?>
											</a>
										</li>
									<?php } ?>
								<?php } ?>
							</ul>
						<?php } ?>
					<?php } else { ?>
						<p><?php echo esc_html( $credentials['summary'] ?? __( 'Setup guidance is not available for this Git provider yet.', 'ran-booster' ) ); ?></p>
						<p><?php esc_html_e( 'You can still use a public repository or enter repository details manually when the Git provider supports package deployment.', 'ran-booster' ); ?></p>
					<?php } ?>
				</div>
				</details>
				</div></div></div>
					<?php $documentation_hooks->render_prepared_sections( $prepared_provider_guide['sections'] ); ?>
			</section>
				<?php } ?>

		<?php foreach ( $chapters as $chapter_id => $chapter ) { ?>
			<?php
			if ( 'core' === $chapter_id || 'reference' === $chapter_id || str_starts_with( $chapter_id, 'provider-' ) ) {
				continue; }
			?>
			<section class="ran-booster-documentation__chapter" aria-labelledby="<?php echo esc_attr( $chapter['heading_id'] ); ?>">
				<h3 id="<?php echo esc_attr( $chapter['heading_id'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print_extension( $documentation_chapter_extensions[ $chapter_id ] ?? null, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 16, true ); ?><span><?php echo esc_html( $chapter['title'] ); ?></span></h3>
				<?php $documentation_hooks->render_prepared_sections( $chapter['sections'] ); ?>
			</section>
		<?php } ?>
		<section class="ran-booster-documentation__chapter" aria-labelledby="<?php echo esc_attr( $chapters['reference']['heading_id'] ); ?>">
			<h3 id="<?php echo esc_attr( $chapters['reference']['heading_id'] ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'bookmark', 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $chapters['reference']['title'] ); ?></span></h3>
			<?php $documentation_hooks->render_prepared_sections( $chapters['reference']['sections'] ); ?>

			<div class="ran-booster-card" data-ran-booster-card="documentation"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<details id="ran-booster-about" class="ran-booster-documentation__section ran-booster-disclosure" data-ran-booster-documentation-section name="ran-booster-documentation" tabindex="-1">
			<summary><?php esc_html_e( 'About Booster', 'ran-booster' ); ?></summary>
			<div class="ran-booster-documentation__content ran-booster-disclosure__body">
				<h4><?php esc_html_e( 'Where this came from', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Booster is a developer-focused repository deployment plugin for WordPress. It originated as a fork of WP Pusher 3.0.13, created by Peter Suhm under GPLv2, and all inherited upstream source code has since been replaced. We remain grateful for Peter’s original work and its central idea: use WordPress’s updater to deploy plugins and themes from version-controlled repositories.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'WP Pusher changed ownership in 2021 and is a separate product. Booster is an independent fork maintained by Rockets Are Nostalgic. It is not affiliated with or endorsed by Peter Suhm, WP Pusher or its owners. The distributed NOTICE.md and license.txt record the full source provenance and license.', 'ran-booster' ); ?></p>

				<h4><?php esc_html_e( 'Why we built this', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'The inherited release depended on a vendor-hosted licensing, OAuth and repository-picker service just to work at all — repository access, credential storage and even the repository browser all ran through that service. We forked it to remove that dependency. Every credential, webhook and deployment decision now lives on your own site, not a third party’s.', 'ran-booster' ); ?></p>

				<h4><?php esc_html_e( 'What’s different', 'ran-booster' ); ?></h4>
				<ul>
					<li>
						<strong><?php esc_html_e( 'Safety.', 'ran-booster' ); ?></strong>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: 0600 file permission mode formatted as code. */
								esc_html__( 'Booster verifies a repository’s identity and an archive’s contents before it touches a file, and will not let a delayed or out-of-order webhook roll back code that has already been updated. Saved credentials use authenticated encryption in a file with restrictive %s permissions; the independent key remains in the WordPress database, so neither a file-only nor database-only copy contains usable credentials.', 'ran-booster' ),
								'<code>0600</code>'
							)
						);
						?>
					</li>
					<li><strong><?php esc_html_e( 'Transporter.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'A password-protected Transporter Blueprint moves package and repository configuration, and any credentials you choose, between sites without copying a development checkout.', 'ran-booster' ); ?></li>
					<li><strong><?php esc_html_e( 'Independence & security.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'No vendor-hosted licensing, OAuth broker or repository-picker service. Further, the inherited codebase stored a private repository’s access token as a WordPress option in the database; Booster instead saves your repository credential in a file on your own site, never in the WordPress database.', 'ran-booster' ); ?></li>
					<li><strong><?php esc_html_e( 'Extensibility.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Additional Git providers can be added through a documented registration hook without modifying Booster itself.', 'ran-booster' ); ?></li>
				</ul>

				<h4><?php esc_html_e( 'How a deployment stays honest', 'ran-booster' ); ?></h4>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: queued status formatted as code, 2: running status formatted as code, 3: succeeded status formatted as code, 4: failed status formatted as code, 5: needs attention status formatted as code. */
							esc_html__( 'Every deployment is recorded as one attempt with a clear status — %1$s, %2$s, %3$s, %4$s or %5$s — so there is always an honest history and something concrete to point to if something goes wrong. Beyond that record, Booster protects a deployment in a few concrete ways:', 'ran-booster' ),
							'<code>queued</code>',
							'<code>running</code>',
							'<code>succeeded</code>',
							'<code>failed</code>',
							'<code>needs attention</code>'
						)
					);
					?>
				</p>
				<ul>
					<li><strong><?php esc_html_e( 'It will not deploy an old version over a newer one.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'If a webhook arrives late or out of order, Booster checks the repository’s current commit before replacing anything, so a delayed notification cannot roll back code that has already been updated.', 'ran-booster' ); ?></li>
					<li><strong><?php esc_html_e( 'It verifies the download before touching any files.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Before installing anything, Booster checks the downloaded archive’s exact contents, confirms it matches the expected package, and confirms every file it contains stays inside the expected folder.', 'ran-booster' ); ?></li>
					<li><strong><?php esc_html_e( 'WordPress Core does the actual file replacement.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Booster hands the verified files to WordPress’s own updater, which owns backup behavior during the swap. Booster then checks the result and will show you a warning rather than reporting success when the outcome is unclear.', 'ran-booster' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'Booster delegates package replacement to WordPress Core. It does not build, test or make untrusted repository code safe.', 'ran-booster' ); ?></p>
			</div>
		</details>
		</div></div></div>

		</section>
		</div>
	</div>
</section>
</div>
</section>
