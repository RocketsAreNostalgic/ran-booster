<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Curated Extensions catalogue grid and per-extension details dialog hosts.
 *
 * @var list<array<string, mixed>> $extensions
 * @var string $plugins_url
 * @var array<string, \RAN\Extension\ExtensionMetadata> $provider_extensions
 * @var array<string, \RAN\Extension\ExtensionMetadata> $add_on_extensions
 */

defined( 'ABSPATH' ) || exit;

$extension_provider_extensions = isset( $provider_extensions ) && is_array( $provider_extensions ) ? $provider_extensions : array();
$extension_add_on_extensions   = isset( $add_on_extensions ) && is_array( $add_on_extensions ) ? $add_on_extensions : array();
$extension_metadata_for        = static function ( array $extension ) use ( $extension_provider_extensions, $extension_add_on_extensions ): ?\RAN\Extension\ExtensionMetadata {
	$provider_code = is_string( $extension['provider_code'] ?? null ) ? $extension['provider_code'] : '';
	if ( '' !== $provider_code && ( $extension_provider_extensions[ $provider_code ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata ) {
		return $extension_provider_extensions[ $provider_code ];
	}
	$add_on_slug = is_string( $extension['add_on_slug'] ?? null ) && '' !== trim( $extension['add_on_slug'] )
		? trim( $extension['add_on_slug'] )
		: ( is_string( $extension['id'] ?? null ) ? $extension['id'] : '' );
	if ( '' !== $add_on_slug && ( $extension_add_on_extensions[ $add_on_slug ] ?? null ) instanceof \RAN\Extension\ExtensionMetadata ) {
		return $extension_add_on_extensions[ $add_on_slug ];
	}

	return null;
};
$extension_tile_fallback_for   = static function ( array $extension ): string {
	return is_string( $extension['provider_code'] ?? null ) && '' !== $extension['provider_code']
		? \RAN\Admin\Component\AdminIcon::FALLBACK_PROVIDER
		: \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON;
};
$extension_display_title       = static function ( array $extension ): string {
	return is_string( $extension['title'] ?? null ) && '' !== $extension['title']
		? $extension['title']
		: (string) $extension['name'];
};
$extension_state_intents       = array(
	'neutral' => 'none',
	'ok'      => 'stable',
	'error'   => 'high',
);
$extension_state_labels        = array(
	'Not installed'       => __( 'Not installed', 'ran-booster' ),
	'Incompatible'        => __( 'Incompatible', 'ran-booster' ),
	'Active'              => __( 'Active', 'ran-booster' ),
	'Installed, inactive' => __( 'Installed, inactive', 'ran-booster' ),
);
$can_manage_plugins            = is_multisite() ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
$linked_plugins_url            = $can_manage_plugins ? $plugins_url : null;
$allowed_link_tags             = array(
	'a'    => array( 'href' => true ),
	'span' => array( 'class' => true ),
);
// The query carries only a fixed result code and catalogue ID, never error text.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice state; the install POST is independently authorized.
$result = isset( $_GET['ran_booster_extension_result'] ) && is_string( $_GET['ran_booster_extension_result'] ) ? wp_unslash( $_GET['ran_booster_extension_result'] ) : '';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The ID is matched against the fixed catalogue before use.
$result_id        = isset( $_GET['ran_booster_extension_id'] ) && is_string( $_GET['ran_booster_extension_id'] ) ? wp_unslash( $_GET['ran_booster_extension_id'] ) : '';
$result_extension = null;
foreach ( $extensions as $candidate ) {
	if ( $result_id === $candidate['id'] ) {
		$result_extension = $candidate;
		break;
	}
}
$failed_release_url = null !== $result_extension && is_string( $result_extension['manual_install_url'] ?? null )
	? \RAN\RepositoryProvider\ProviderRegistry::canonical_https_web_url( $result_extension['manual_install_url'] )
	: null;
$result_messages    = array(
	'installed'                   => __( 'Extension installed.', 'ran-booster' ),
	'activated'                   => __( 'Extension activated.', 'ran-booster' ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'plugin_php_incompatible'     => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Requires a different PHP version. Review in %1$sPlugins%2$s.', 'ran-booster' ), $linked_plugins_url, true, false ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'plugin_wp_incompatible'      => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Requires a different WordPress version. Review in %1$sPlugins%2$s.', 'ran-booster' ), $linked_plugins_url, true, false ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'plugin_wp_php_incompatible'  => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Requires different WordPress and PHP versions. Review in %1$sPlugins%2$s.', 'ran-booster' ), $linked_plugins_url, true, false ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'plugin_missing_dependencies' => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Requires other plugins to be installed and active. Review in %1$sPlugins%2$s.', 'ran-booster' ), $linked_plugins_url, true, false ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'activation_failed'           => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Activation could not be confirmed. Check its status in %1$sPlugins%2$s and try again.', 'ran-booster' ), $linked_plugins_url, true, false ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'already_installed'           => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'The extension or its destination already exists. Review %1$sPlugins%2$s and the plugin folder before trying again.', 'ran-booster' ), $linked_plugins_url, true, false ),
	'incompatible'                => esc_html__( 'This extension is not compatible with this version of Booster.', 'ran-booster' ),
	/* translators: 1: opening link tag to the extension release page, or nothing; 2: closing link tag, or nothing. */
	'failed'                      => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'The extension could not be installed. Try again or use its %1$srelease page%2$s.', 'ran-booster' ), $failed_release_url, true, true ),
	/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
	'uncertain'                   => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'The installation result could not be confirmed. Check %1$sPlugins%2$s before trying again.', 'ran-booster' ), $linked_plugins_url, true, false ),
);
?>
<section class="ran-booster-page-shell ran-booster-extensions plugin-install-php" aria-labelledby="ran-booster-extensions-heading">
	<?php \RAN\Admin\Component\PageHeader::print( 'extensions', __( 'Extensions', 'ran-booster' ), 'ran-booster-extensions-heading', __( 'Add focused capabilities to Booster.', 'ran-booster' ) ); ?>
	<div class="ran-booster-page-shell__body ran-booster-extensions__body">
		<?php if ( null !== $result_extension && isset( $result_messages[ $result ] ) ) : ?>
			<?php
			$confirmed = ( 'activated' === $result && $result_extension['active'] )
				|| ( 'installed' === $result && 'Installed, inactive' === $result_extension['state'] && ( $result_extension['selected_release_is_installed'] ?? false ) );
			if ( $confirmed ) {
				// A confirmed success goes to the snackbar host; without JavaScript it is this static notice.
				echo \RAN\Admin\Feedback\FeedbackFlash::container( \RAN\Admin\Feedback\FeedbackFlash::item( 'extension_' . $result, 'success', $result_messages[ $result ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by item(); the key is a closed code.
			} else {
				$unconfirmed  = in_array( $result, array( 'installed', 'activated' ), true );
				$intent       = $unconfirmed ? 'info' : 'warning';
				$message_html = $unconfirmed
					? \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
						/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
						__( 'Check the current extension status in %1$sPlugins%2$s.', 'ran-booster' ),
						$linked_plugins_url,
						true,
						false
					)
					: $result_messages[ $result ];
				\RAN\Admin\Component\AdminNotice::print(
					$intent,
					'<p>' . wp_kses( $message_html, \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::LINK_ALLOWED_HTML ) . '</p>',
					array(
						'attributes' => array(
							'data-feedback-key' => 'extension_result',
							'role'              => 'status',
						),
					)
				);
			}
			?>
		<?php endif; ?>
		<div id="the-list" class="plugin-group ran-booster-extensions__grid">
		<?php foreach ( $extensions as $extension ) : ?>
			<?php
			$details_id                = 'ran-booster-extension-details-' . $extension['id'];
			$details_url               = '#' . $details_id;
			$availability_label        = $extension['availability'];
			$state_label               = $extension_state_labels[ $extension['state'] ] ?? $extension['state'];
			$manual_install_url        = is_string( $extension['manual_install_url'] ?? null ) ? $extension['manual_install_url'] : '';
			$release_version           = is_string( $extension['release_version'] ?? null ) ? $extension['release_version'] : '';
			$release_is_installed      = (bool) ( $extension['selected_release_is_installed'] ?? true );
			$extension_title           = $extension_display_title( $extension );
			$image_url                 = is_string( $extension['image_url'] ?? null ) ? trim( $extension['image_url'] ) : '';
			$compatibility_label       = $extension['compatibility_label'];
			$compatibility_label_html  = is_string( $extension['compatibility_label_html'] ?? null ) && '' !== $extension['compatibility_label_html']
				? $extension['compatibility_label_html']
				: esc_html( $compatibility_label );
			$compatibility_has_plugins = $extension['compatible'] && in_array( $extension['installed_release_status'] ?? '', array( 'older', 'newer', 'unknown' ), true );
			$more_details_label        = sprintf(
				/* translators: %s: Extension name. */
				__( 'More details about %s', 'ran-booster' ),
				$extension_title
			);
			?>
			<div class="plugin-card plugin-card-<?php echo esc_attr( $extension['id'] ); ?> ran-booster-extension-card ran-booster-card" data-extension="<?php echo esc_attr( $extension['id'] ); ?>" data-ran-booster-card="extensions"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<div class="plugin-card-top">
					<div class="name column-name">
						<h3>
							<a class="ran-booster-extension-details-link" href="<?php echo esc_url( $details_url ); ?>" data-ran-booster-extension-details="<?php echo esc_attr( $extension['id'] ); ?>" data-title="<?php echo esc_attr( $extension_title ); ?>" aria-label="<?php echo esc_attr( $more_details_label ); ?>">
								<?php echo esc_html( $extension_title ); ?>
								<?php if ( '' !== $image_url ) : ?>
									<img class="plugin-icon" src="<?php echo esc_url( $image_url ); ?>" alt="">
								<?php else : ?>
									<?php \RAN\Admin\Component\AdminIcon::print_extension_tile( $extension_metadata_for( $extension ), 'plugin-icon ran-booster-extension-tile', $extension_tile_fallback_for( $extension ) ); ?>
								<?php endif; ?>
							</a>
						</h3>
					</div>
					<div class="action-links">
						<ul class="plugin-action-buttons">
								<li><div id="<?php echo esc_attr( 'ran-booster-extension-action-' . $extension['id'] ); ?>" class="ran-booster-extension-card__action">
								<?php if ( $extension['installed'] && ! $extension['compatible'] ) : ?>
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Incompatible', 'ran-booster' ); ?></button>
								<?php elseif ( $extension['active'] ) : ?>
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Active', 'ran-booster' ); ?></button>
								<?php elseif ( 'Installed, inactive' === $extension['state'] && current_user_can( 'activate_plugin', $extension['plugin'] ) && ! ( is_multisite() && is_network_only_plugin( $extension['plugin'] ) ) ) : ?>
									<form method="post" class="ran-booster-extension-action" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="ran_booster_extension_activate">
										<input type="hidden" name="extension_id" value="<?php echo esc_attr( $extension['id'] ); ?>">
										<?php \RAN\Admin\Component\NonceField::print( 'activate-plugin_' . $extension['plugin'] ); ?>
										<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-pending="<?php esc_attr_e( 'Activating…', 'ran-booster' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: Extension name. */ _x( 'Activate %s', 'extension action', 'ran-booster' ), $extension_title ) ); ?>"><?php esc_html_e( 'Activate', 'ran-booster' ); ?></button>
									</form>
								<?php elseif ( $extension['installed'] ) : ?>
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Inactive', 'ran-booster' ); ?></button>
									<span class="description"><?php echo esc_html( is_multisite() && is_network_only_plugin( $extension['plugin'] ) ? __( 'A network administrator must activate this plugin.', 'ran-booster' ) : __( 'You do not have permission to activate this plugin.', 'ran-booster' ) ); ?></span>
								<?php elseif ( $extension['compatible'] && '' !== $manual_install_url && current_user_can( 'install_plugins' ) ) : ?>
									<form method="post" class="ran-booster-extension-action" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="ran_booster_extension_install">
										<input type="hidden" name="extension_id" value="<?php echo esc_attr( $extension['id'] ); ?>">
										<?php \RAN\Admin\Component\NonceField::print( 'ran_booster_extension_install_' . $extension['id'] ); ?>
										<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-pending="<?php esc_attr_e( 'Installing…', 'ran-booster' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: Extension name. */ _x( 'Install %s', 'extension action', 'ran-booster' ), $extension_title ) ); ?>"><?php esc_html_e( 'Install', 'ran-booster' ); ?></button>
									</form>
								<?php elseif ( $extension['compatible'] && '' !== $manual_install_url ) : ?>
									<span class="description"><?php esc_html_e( 'You do not have permission to install plugins.', 'ran-booster' ); ?></span>
								<?php endif; ?>
								</div></li>
								<li>
									<a class="ran-booster-extension-details-link" href="<?php echo esc_url( $details_url ); ?>" data-ran-booster-extension-details="<?php echo esc_attr( $extension['id'] ); ?>" data-title="<?php echo esc_attr( $extension_title ); ?>" aria-label="<?php echo esc_attr( $more_details_label ); ?>"><?php esc_html_e( 'More details', 'ran-booster' ); ?></a>
								<?php if ( $extension['installed'] && $can_manage_plugins && ! $compatibility_has_plugins ) : ?>
									<br><a href="<?php echo esc_url( add_query_arg( 's', rawurlencode( $extension['installed_name'] ), $plugins_url ) ); ?>"><?php esc_html_e( 'Manage plugin', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $extension_title ); ?></span></a>
								<?php endif; ?>
								</li>
						</ul>
					</div>
					<div class="desc column-description">
						<p><?php echo esc_html( $extension['description'] ); ?></p>
						<p class="authors">
							<cite>
								<?php esc_html_e( 'By', 'ran-booster' ); ?>
								<a href="https://github.com/RocketsAreNostalgic">Rockets Are Nostalgic</a>
								<span aria-hidden="true"> · </span>
								<a href="<?php echo esc_url( $extension['support_url'] ); ?>"><?php esc_html_e( 'Issues', 'ran-booster' ); ?><span class="screen-reader-text">: <?php echo esc_html( $extension_title ); ?></span></a>
							</cite>
						</p>
						<?php if ( $extension['active'] && ! $extension['compatible'] ) : ?>
							<?php
							$active_incompatible_note = '' !== $release_version
								? sprintf(
									/* translators: %s: Selected extension release version. */
									__( 'Active in WordPress. The listed release %s is incompatible with this version of Booster.', 'ran-booster' ),
									$release_version
								)
								: __( 'Active in WordPress. The listed release is incompatible with this version of Booster.', 'ran-booster' );
							?>
							<p class="description"><?php echo esc_html( $active_incompatible_note ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="plugin-card-bottom">
					<div class="vers column-rating ran-booster-extension-card__metadata">
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $availability_label, 'none', array( 'class' => 'ran-booster-extension-card__badge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
						<?php $beta_label = __( 'Beta', 'ran-booster' ); ?>
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $beta_label, 'none', array( 'class' => 'ran-booster-extension-card__badge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $state_label, (string) $extension_state_intents[ $extension['state_kind'] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
						<?php if ( ! $extension['compatible'] && 'Incompatible' !== $extension['state'] ) : ?>
							<?php echo \RAN\Admin\Component\StatusBadge::for_intent( $extension_state_labels['Incompatible'], 'high' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
						<?php endif; ?>
					</div>
					<?php if ( $extension['compatible'] ) : ?>
					<div class="column-compatibility">
						<span class="ran-booster-extension-card__compatibility ran-booster-extension-card__compatibility--compatible">
							<?php echo \RAN\Admin\Component\NoticeIcon::status_markup( 'success', '', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- status_markup() escapes the class and path data; the remaining SVG structure is constant. ?>
							<span>
							<?php if ( $release_is_installed ) : ?>
								<strong><?php esc_html_e( 'Compatible', 'ran-booster' ); ?></strong> <?php esc_html_e( 'with your version of Booster', 'ran-booster' ); ?>
							<?php else : ?>
								<?php echo wp_kses( $compatibility_label_html, $allowed_link_tags ); ?>
							<?php endif; ?>
							</span>
						</span>
					</div>
					<?php endif; ?>
				</div>
			</div></div></div>
		<?php endforeach; ?>
		</div>
		<?php
		// Dialog tabs, in order. Each section renders its panel below; Changelog
		// is appended per extension only when changelog entries are present.
		$details_sections            = array(
			array(
				'id'    => 'details',
				'label' => __( 'Details', 'ran-booster' ),
			),
		);
		$extension_http_url          = static fn ( mixed $value ): string => is_string( $value ) && 1 === preg_match( '#^https?://#i', trim( $value ) ) ? trim( $value ) : '';
		$extension_changelog_entries = static function ( array $extension ): array {
			$entries = array();
			foreach ( is_array( $extension['changelog'] ?? null ) ? $extension['changelog'] : array() as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$version = is_string( $entry['version'] ?? null ) ? trim( $entry['version'] ) : '';
				$changes = array_values( array_filter( array_map( static fn ( mixed $item ): string => is_string( $item ) ? trim( $item ) : '', is_array( $entry['changes'] ?? null ) ? $entry['changes'] : array() ), static fn ( string $item ): bool => '' !== $item ) );
				if ( '' !== $version && array() !== $changes ) {
					$entries[] = array(
						'version' => $version,
						'date'    => is_string( $entry['date'] ?? null ) ? trim( $entry['date'] ) : '',
						'changes' => $changes,
					);
				}
			}
			return $entries;
		};
		?>
		<?php foreach ( $extensions as $extension ) : ?>
			<?php
			$details_id               = 'ran-booster-extension-details-' . $extension['id'];
			$details_title_id         = $details_id . '-title';
			$extension_title          = $extension_display_title( $extension );
			$image_url                = is_string( $extension['image_url'] ?? null ) ? trim( $extension['image_url'] ) : '';
			$state_label              = $extension_state_labels[ $extension['state'] ] ?? $extension['state'];
			$compatibility_label      = $extension['compatibility_label'];
			$compatibility_label_html = is_string( $extension['compatibility_label_html'] ?? null ) && '' !== $extension['compatibility_label_html']
				? $extension['compatibility_label_html']
				: esc_html( $compatibility_label );
			$banner_url               = is_string( $extension['banner_url'] ?? null ) ? $extension['banner_url'] : '';
			$banner_2x_url            = is_string( $extension['banner_2x_url'] ?? null ) ? $extension['banner_2x_url'] : '';
			$release_version          = is_string( $extension['release_version'] ?? null ) ? $extension['release_version'] : '';
			$installed_version        = $extension['installed'] && is_string( $extension['installed_version'] ?? null ) ? $extension['installed_version'] : '';
			$repository               = is_string( $extension['repository'] ?? null ) ? $extension['repository'] : '';
			$repository_url           = $extension_http_url( $extension['canonical_update_uri'] ?? null );
			$docs_url                 = $extension_http_url( $extension['docs_url'] ?? null );
			$support_url              = $extension_http_url( $extension['support_url'] ?? null );
			$changelog_entries        = $extension_changelog_entries( $extension );
			$release_page_url         = $extension_http_url( $extension['manual_install_url'] ?? null );
			$changelog_file_url       = $extension_http_url( $extension['changelog_url'] ?? null );
			$sr_close                 = '<span class="screen-reader-text">: ' . esc_html( $extension_title ) . '</span></a>';
			$changelog_links          = match ( true ) {
				'' !== $release_page_url && '' !== $changelog_file_url => sprintf(
					/* translators: 1: opening link tag to GitHub release notes; 2: closing link tag; 3: opening link tag to CHANGELOG.md; 4: closing link tag. */
					esc_html__( 'Read the %1$sfull release notes%2$s or %3$sCHANGELOG.md%4$s on GitHub.', 'ran-booster' ),
					'<a href="' . esc_url( $release_page_url ) . '">',
					$sr_close,
					'<a href="' . esc_url( $changelog_file_url ) . '">',
					$sr_close
				),
				'' !== $release_page_url => sprintf(
					/* translators: 1: opening link tag to GitHub release notes; 2: closing link tag. */
					esc_html__( 'Read the %1$sfull release notes%2$s on GitHub.', 'ran-booster' ),
					'<a href="' . esc_url( $release_page_url ) . '">',
					$sr_close
				),
				'' !== $changelog_file_url => sprintf(
					/* translators: 1: opening link tag to CHANGELOG.md; 2: closing link tag. */
					esc_html__( 'Read %1$sCHANGELOG.md%2$s on GitHub.', 'ran-booster' ),
					'<a href="' . esc_url( $changelog_file_url ) . '">',
					$sr_close
				),
				default => '',
			};
			$extension_sections = array() === $changelog_entries ? $details_sections : array_merge(
				$details_sections,
				array(
					array(
						'id'    => 'changelog',
						'label' => __( 'Changelog', 'ran-booster' ),
					),
				)
			);
			?>
			<section id="<?php echo esc_attr( $details_id ); ?>" class="ran-booster-extension-details-host" aria-labelledby="<?php echo esc_attr( $details_title_id ); ?>" data-ran-booster-dialog-sections="<?php echo esc_attr( implode( ' ', array_column( $extension_sections, 'id' ) ) ); ?>" hidden>
				<div id="<?php echo esc_attr( $details_id . '-banner' ); ?>" class="ran-booster-extension-banner<?php echo '' === $banner_url ? ' ran-booster-extension-banner--fallback' : ''; ?>">
				<?php if ( '' !== $banner_url ) : ?>
					<img class="ran-booster-extension-banner__image" src="<?php echo esc_url( $banner_url ); ?>"<?php echo '' !== $banner_2x_url ? ' srcset="' . esc_attr( esc_url( $banner_url ) . ' 1x, ' . esc_url( $banner_2x_url ) . ' 2x' ) . '"' : ''; ?> width="772" height="250" alt="" decoding="async">
				<?php elseif ( '' !== $image_url ) : ?>
					<img class="ran-booster-extension-banner__icon" src="<?php echo esc_url( $image_url ); ?>" width="128" height="128" alt="">
				<?php else : ?>
					<?php \RAN\Admin\Component\AdminIcon::print_extension_tile( $extension_metadata_for( $extension ), 'ran-booster-extension-banner__icon ran-booster-extension-tile', $extension_tile_fallback_for( $extension ) ); ?>
				<?php endif; ?>
				</div>
				<h2 id="<?php echo esc_attr( $details_title_id ); ?>" class="ran-booster-extension-details-host__title<?php echo '' !== $banner_url ? ' screen-reader-text' : ''; ?>"><?php echo esc_html( $extension_title ); ?></h2>
				<p class="ran-booster-extension-details-host__description"><?php echo esc_html( $extension['description'] ); ?></p>
				<div id="<?php echo esc_attr( $details_id . '-content' ); ?>" class="ran-booster-extension-details">
					<div class="ran-booster-extension-details__main">
					<?php foreach ( $extension_sections as $details_section ) : ?>
						<div id="<?php echo esc_attr( $details_id . '-section-' . $details_section['id'] ); ?>" class="ran-booster-extension-details__section" data-ran-booster-dialog-section-label="<?php echo esc_attr( $details_section['label'] ); ?>">
						<?php if ( 'details' === $details_section['id'] ) : ?>
							<?php if ( '' !== $extension['details'] ) : ?>
							<h3><?php esc_html_e( 'About this extension', 'ran-booster' ); ?></h3>
							<p><?php echo esc_html( $extension['details'] ); ?></p>
							<?php endif; ?>
							<?php if ( array() !== $extension['features'] ) : ?>
							<h3><?php esc_html_e( 'What it adds', 'ran-booster' ); ?></h3>
							<ul>
								<?php foreach ( $extension['features'] as $feature ) : ?>
								<li><?php echo esc_html( $feature ); ?></li>
							<?php endforeach; ?>
							</ul>
							<?php endif; ?>
							<h3><?php esc_html_e( 'Requirements', 'ran-booster' ); ?></h3>
							<ul>
							<?php foreach ( $extension['requirements'] as $requirement ) : ?>
								<li><?php echo esc_html( $requirement ); ?></li>
							<?php endforeach; ?>
							</ul>
						<?php elseif ( 'changelog' === $details_section['id'] ) : ?>
							<?php foreach ( $changelog_entries as $entry_index => $changelog_entry ) : ?>
								<?php
								$version_label = '' !== $changelog_entry['date'] ? $changelog_entry['version'] . ' (' . $changelog_entry['date'] . ')' : $changelog_entry['version'];
								/* translators: %s: Extension release version and optional release date. */
								$entry_heading = 0 === $entry_index ? sprintf( __( 'Changelog — %s', 'ran-booster' ), $version_label ) : $version_label;
								?>
							<h3><?php echo esc_html( $entry_heading ); ?></h3>
							<ul>
								<?php foreach ( $changelog_entry['changes'] as $change ) : ?>
								<li><?php echo esc_html( $change ); ?></li>
								<?php endforeach; ?>
							</ul>
							<?php endforeach; ?>
							<?php if ( '' !== $changelog_links ) : ?>
							<p><?php echo wp_kses( $changelog_links, $allowed_link_tags ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
						</div>
					<?php endforeach; ?>
					</div>
					<div id="<?php echo esc_attr( $details_id . '-aside' ); ?>" class="ran-booster-extension-details__sidebar">
						<h3><?php esc_html_e( 'Extension details', 'ran-booster' ); ?></h3>
						<dl>
						<?php if ( '' !== $release_version ) : ?>
							<dt><?php esc_html_e( 'Version', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( $release_version ); ?></dd>
						<?php endif; ?>
						<?php if ( '' !== $installed_version ) : ?>
							<dt><?php esc_html_e( 'Installed version', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( $installed_version ); ?></dd>
						<?php endif; ?>
							<dt><?php esc_html_e( 'Status', 'ran-booster' ); ?></dt>
							<dd><?php echo esc_html( $state_label ); ?></dd>
							<dt><?php esc_html_e( 'Compatibility', 'ran-booster' ); ?></dt>
							<dd class="ran-booster-extension-details__compatibility<?php echo $extension['compatible'] ? '' : ' ran-booster-extension-details__compatibility--incompatible'; ?>">
								<?php \RAN\Admin\Component\NoticeIcon::print_status( $extension['compatible'] ? 'success' : 'error' ); ?>
								<span><?php echo wp_kses( $compatibility_label_html, $allowed_link_tags ); ?></span>
							</dd>
						<?php if ( '' !== $repository && '' !== $repository_url ) : ?>
							<dt><?php esc_html_e( 'Source', 'ran-booster' ); ?></dt>
							<dd><a class="ran-booster-extension-details__link" href="<?php echo esc_url( $repository_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'repo', 'ran-booster-extension-details__link-icon', 14 ); ?><span><?php echo esc_html( $repository ); ?></span></a></dd>
						<?php endif; ?>
						</dl>
						<?php if ( '' !== $docs_url ) : ?>
							<p><a class="ran-booster-extension-details__link" href="<?php echo esc_url( $docs_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'book', 'ran-booster-extension-details__link-icon', 14 ); ?><span><?php esc_html_e( 'Documentation', 'ran-booster' ); ?></span></a></p>
						<?php endif; ?>
						<?php if ( '' !== $release_page_url ) : ?>
							<p><a class="ran-booster-extension-details__link" href="<?php echo esc_url( $release_page_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'tag', 'ran-booster-extension-details__link-icon', 14 ); ?><span><?php esc_html_e( 'Release page', 'ran-booster' ); ?></span></a></p>
						<?php endif; ?>
						<?php if ( '' !== $support_url ) : ?>
							<p><a class="ran-booster-extension-details__link" href="<?php echo esc_url( $support_url ); ?>"><?php \RAN\Admin\Component\AdminIcon::print( 'issue-opened', 'ran-booster-extension-details__link-icon', 14 ); ?><span><?php esc_html_e( 'Issues', 'ran-booster' ); ?></span></a></p>
						<?php endif; ?>
					</div>
				</div>
			</section>
		<?php endforeach; ?>
	</div>
</section>
