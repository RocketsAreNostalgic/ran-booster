<?php
/**
 * Core-owned selected-repository relationship and active webhook secret view renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

use RAN\Admin\AdminRoutes;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Extension\ExtensionMetadata;
use RAN\Logging\BoosterLogger;

/** Renders the Core-owned selected-repository relationship view. */
final class RepositoryDetailRenderer {

	/**
	 * Build `PageHeader` HTML for a selected managed repository.
	 *
	 * Includes provider identity, connected package count, and the shared Push-to-Deploy status badge.
	 *
	 * @param array<string, mixed>            $row
	 * @param array<string, string|bool|null> $heading_attributes
	 * @param array<string, mixed>            $summary_context
	 */
	public static function header_markup(
		array $row,
		string $provider_label,
		?ExtensionMetadata $provider_extension = null,
		array $heading_attributes = array(),
		bool $receiver_ready = true,
		array $summary_context = array()
	): string {
		$repository    = is_string( $row['repository'] ?? null ) ? $row['repository'] : '';
		$packages      = self::extract_packages( $row );
		$package_total = count( $packages ) + max( 0, (int) ( $row['package_summaries_omitted'] ?? 0 ) );
		$push_state    = self::resolve_push_state( $row, $packages, $receiver_ready, $summary_context );
		$meta_items    = array();
		if ( '' !== $provider_label ) {
			$meta_items[] = '<span class="ran-booster-inline-label ran-booster-inline-label--tight">'
				. AdminIcon::provider_markup( $provider_extension, '', 14, true )
				. '<span>' . esc_html( $provider_label ) . '</span></span>';
		}
		/* translators: %d: number of packages connected to this repository. */
		$meta_items[] = '<span>' . esc_html( sprintf( _n( '%d connected package', '%d connected packages', $package_total, 'ran-booster' ), $package_total ) ) . '</span>';
		$meta_items[] = '<span class="ran-booster-inline-label ran-booster-inline-label--tight">'
			. AdminIcon::markup( 'broadcast', 'ran-booster-icon--muted', 14 )
			. StatusBadge::for_intent( $push_state['label'], $push_state['intent'] )
			. '</span>';

		return PageHeader::markup( 'repo', $repository, 'ran-booster-provider-heading', meta_items: $meta_items, heading_attributes: $heading_attributes );
	}

	/**
	 * @param array<string, mixed>           $row
	 * @param callable():(bool|string)|null  $render_webhook_panel
	 * @param string                         $receiver_message Escaped HTML naming why the site cannot receive deliveries, each reason with its one link; shown when no webhook panel renders.
	 * @param array<string, mixed>           $summary_context Optional context: webhook_secret_label, active_webhook_secret, manual_setup_html, webhooks_url, push_state, provider_extension.
	 */
	public function render(
		array $row,
		string $provider_label,
		string $activity_url,
		bool $receiver_ready,
		string $receiver_message,
		?callable $render_webhook_panel = null,
		array $summary_context = array()
	): void {
		$source_key            = is_string( $row['source_key'] ?? null ) ? $row['source_key'] : '';
		$has_branch_consumer   = in_array( $source_key, array( 'branch', 'mixed' ), true ) || true === ( $row['has_branch_consumer'] ?? false );
		$packages              = self::extract_packages( $row );
		$omitted               = max( 0, (int) ( $row['package_summaries_omitted'] ?? 0 ) );
		$verified_at           = self::verified_at( $row );
		$coverage              = is_string( $row['local_secret_coverage'] ?? null ) ? $row['local_secret_coverage'] : 'unknown';
		$push_state            = self::resolve_push_state( $row, $packages, $receiver_ready, $summary_context );
		$provider_extension    = ( $summary_context['provider_extension'] ?? null ) instanceof ExtensionMetadata
			? $summary_context['provider_extension']
			: null;
		$rendered_webhooks_url = null;
		$webhook_panel         = 0 === $omitted ? $this->capture_webhook_panel( $render_webhook_panel, $rendered_webhooks_url ) : '';
		$manual_setup_html     = is_string( $summary_context['manual_setup_html'] ?? null ) ? $summary_context['manual_setup_html'] : '';
		$active_webhook_secret = is_array( $summary_context['active_webhook_secret'] ?? null ) ? $summary_context['active_webhook_secret'] : null;
		$manual_webhooks_url   = is_string( $summary_context['webhooks_url'] ?? null ) && '' !== $summary_context['webhooks_url']
			? $summary_context['webhooks_url']
			: null;
		$dedupe_webhooks_url   = $rendered_webhooks_url ?? ( '' !== trim( $manual_setup_html ) && $receiver_ready && $has_branch_consumer ? $manual_webhooks_url : null );
		?>
		<div class="ran-booster-repository-detail">
			<div class="ran-booster-package-settings ran-booster-repository-detail__layout">
				<div class="ran-booster-package-settings__main ran-booster-repository-detail__main">
					<?php if ( 'mixed' === $source_key ) { ?>
						<?php AdminNotice::print_text( 'warning', __( 'Review the package settings before using release workflow.', 'ran-booster' ), array( 'title' => __( 'Conflicting sources.', 'ran-booster' ) ) ); ?>
					<?php } ?>

					<?php $this->render_packages_card( $row, $packages, $omitted, $receiver_ready ); ?>

					<?php if ( 0 < $omitted ) { ?>
						<?php $this->render_incomplete_workflow_controls( $omitted ); ?>
					<?php } elseif ( '' !== $webhook_panel ) { ?>
						<?php echo $webhook_panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The provider view supplies Core RepositoryWebhookManagementControls; its fixed panel template escapes model values. ?>
					<?php } else { ?>
						<?php
						$this->render_unavailable_webhook_guidance(
							$has_branch_consumer,
							$receiver_ready,
							null !== $render_webhook_panel,
							$receiver_message,
							$verified_at,
							$push_state,
							$manual_setup_html,
							$coverage,
							$provider_label,
							$manual_webhooks_url,
							$active_webhook_secret
						);
						?>
					<?php } ?>

					<?php $this->render_provider_actions( $row, $provider_label, $dedupe_webhooks_url, $has_branch_consumer ); ?>
					<?php $this->render_provider_details( $row ); ?>
				</div>

				<?php $this->render_summary_sidebar( $row, $packages, $omitted, $has_branch_consumer, $activity_url, $push_state, $verified_at, $summary_context, $provider_extension ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed>      $row
	 * @param list<array<string,mixed>> $packages
	 */
	private function render_packages_card( array $row, array $packages, int $omitted, bool $receiver_ready ): void {
		$package_total           = count( $packages ) + $omitted;
		$verified_push_available = true === ( $row['verified_push_available'] ?? false );
		$verified_push_at        = $verified_push_available && is_string( $row['verified_push_at'] ?? null ) ? $row['verified_push_at'] : null;
		$active_theme            = PackagePagePresenter::active_theme_state();
		/* translators: %d: number of packages connected to this repository. */
		$packages_heading = sprintf( __( 'Packages (%d)', 'ran-booster' ), $package_total );
		?>
		<section class="ran-booster-settings-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-packages-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<header class="ran-booster-settings-section__header">
				<h3 id="ran-booster-repository-packages-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'layers', 'ran-booster-icon--muted', 16 ); ?><span><?php echo esc_html( $packages_heading ); ?></span></span></h3>
				<p class="ran-booster-section__description"><?php esc_html_e( 'Repository relationships are read-only here. Change package-owned settings from the linked plugin or theme.', 'ran-booster' ); ?></p>
			</header>
			<div class="ran-booster-settings-section__body">
				<div class="ran-booster-data-table-wrap" role="region" tabindex="0" aria-label="<?php echo esc_attr( $packages_heading ); ?>">
				<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-repository-detail__packages">
					<caption class="screen-reader-text"><?php echo esc_html( $packages_heading ); ?></caption>
					<thead><tr><th scope="col"><?php esc_html_e( 'Package', 'ran-booster' ); ?></th><th scope="col"><?php esc_html_e( 'Update source', 'ran-booster' ); ?></th><th scope="col"><?php esc_html_e( 'Updates', 'ran-booster' ); ?></th><th scope="col"><?php esc_html_e( 'WordPress state', 'ran-booster' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $packages as $package ) { ?>
						<?php $this->render_package( $package, $receiver_ready, $verified_push_available, $verified_push_at, $active_theme ); ?>
					<?php } ?>
					</tbody>
				</table>
				</div>
			</div>
		</div></div></section>
		<?php
	}

	private function render_incomplete_workflow_controls( int $omitted ): void {
		?>
		<section class="ran-booster-settings-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-incomplete-inventory-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<header class="ran-booster-settings-section__header"><h3 id="ran-booster-repository-incomplete-inventory-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'alert', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Package inventory incomplete', 'ran-booster' ); ?></span></span></h3></header>
			<div class="ran-booster-settings-section__body">
				<?php /* translators: %d is the number of package summaries omitted from repository inventory. */ ?>
				<p><?php echo esc_html( sprintf( __( '%d connected package is not shown. Refresh repository inventory before using repository-wide workflow controls.', 'ran-booster' ), $omitted ) ); ?></p>
				<p><button type="button" class="<?php echo esc_attr( ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Manage webhook', 'ran-booster' ); ?></button></p>
			</div>
		</div></div></section>
		<?php
	}

	/**
	 * @param array{label:string,intent:string} $push_state
	 * @param array<string, mixed>|null         $active_webhook_secret
	 */
	private function render_unavailable_webhook_guidance(
		bool $has_branch_consumer,
		bool $receiver_ready,
		bool $management_supported,
		string $receiver_message,
		?string $verified_at,
		array $push_state,
		string $manual_setup_html,
		string $coverage,
		string $provider_label,
		?string $webhooks_url,
		?array $active_webhook_secret = null
	): void {
		$hard_reason = ! $receiver_ready && '' !== trim( $receiver_message ) && WebhookDisplayModel::receiver_unavailable_message( true ) !== $receiver_message;
		if ( $management_supported ) {
			if ( $hard_reason ) {
				$message = $receiver_message;
			} else {
				$logging_url = current_user_can( 'manage_options' )
					? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=logging' )
					: null;
				$message     = WebhookDisplayModel::link_sentence(
					/* translators: 1: opening link tag to Troubleshooting -> Logging, or nothing; 2: closing link tag, or nothing. */
					__( 'Repository webhook management is temporarily unavailable for this repository; manual updates still work. Turn on %1$slogging in Troubleshooting%2$s to record why.', 'ran-booster' ),
					$logging_url,
					true,
					false
				);
			}
			?>
			<section class="ran-booster-settings-section ran-booster-repository-webhook-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-webhook-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
				<header class="ran-booster-settings-section__header">
					<div id="ran-booster-repository-webhook-automation-heading" class="ran-booster-repository-publishing__heading">
						<h3 id="ran-booster-repository-webhook-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Push-to-Deploy', 'ran-booster' ); ?></span></span></h3>
						<?php StatusBadge::print_intent( __( 'Not ready', 'ran-booster' ), 'medium' ); ?>
					</div>
				</header>
				<div class="ran-booster-settings-section__body">
					<p><?php echo wp_kses_post( $message ); ?></p>
				</div>
			</div></div></section>
			<?php
			return;
		}
		$site_notice = '' !== trim( $receiver_message )
			? $receiver_message
			: esc_html__( 'Booster can\'t manage this webhook here.', 'ran-booster' );
		?>
		<section class="ran-booster-settings-section ran-booster-repository-webhook-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-webhook-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<header class="ran-booster-settings-section__header">
				<div id="ran-booster-repository-webhook-automation-heading" class="ran-booster-repository-publishing__heading">
					<h3 id="ran-booster-repository-webhook-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Push-to-Deploy', 'ran-booster' ); ?></span></span></h3>
					<?php StatusBadge::print_intent( $push_state['label'], $push_state['intent'] ); ?>
				</div>
			</header>
			<div class="ran-booster-settings-section__body">
				<?php if ( ! $has_branch_consumer ) { ?>
					<?php
					$has_verified   = null !== $verified_at && '' !== trim( $verified_at );
					$cleanup_needed = $has_verified || in_array( $coverage, array( 'repository', 'shared' ), true );
					?>
					<?php if ( ! $cleanup_needed ) { ?>
						<p class="ran-booster-repository-webhook-state" data-ran-booster-repository-webhook-state><?php echo esc_html( WebhookDisplayModel::release_only_unused_line() ); ?></p>
					<?php } else { ?>
						<?php
						AdminNotice::print_text(
							'info',
							WebhookDisplayModel::release_only_cleanup_notice(),
							array(
								'classes'    => array( 'ran-booster-repository-webhook-management__notice' ),
								'attributes' => array( 'data-ran-booster-repository-webhook-cleanup-notice' => true ),
							)
						);
						if ( ! $receiver_ready ) {
							self::print_site_notice( $site_notice );
						}
						/* translators: %s: repository provider name. */
						$remove_description = sprintf( __( 'Delete the webhook from %s and clear its local verification state.', 'ran-booster' ), $provider_label );
						/* translators: %s: repository provider name. */
						$remove_reason      = $receiver_ready ? sprintf( __( '%s doesn\'t support managed webhook removal.', 'ran-booster' ), $provider_label ) : '';
						$remove_describedby = $receiver_ready
							? 'repository-webhook-management-description-remove repository-webhook-management-disabled-reason-remove'
							: 'repository-webhook-management-description-remove ran-booster-repository-webhook-site-notice';
						$remove_title       = '' !== $remove_reason ? $remove_description . ' ' . $remove_reason : $remove_description;
						?>
						<div class="ran-booster-repository-webhook-management__cleanup-actions" role="group" aria-label="<?php esc_attr_e( 'Webhook cleanup', 'ran-booster' ); ?>">
							<button type="button" class="<?php echo esc_attr( ButtonClasses::for( 'danger', 'outline' ) ); ?>" title="<?php echo esc_attr( $remove_title ); ?>" aria-describedby="<?php echo esc_attr( $remove_describedby ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Remove', 'ran-booster' ); ?></button>
							<span class="screen-reader-text" id="repository-webhook-management-description-remove"><?php echo esc_html( $remove_description ); ?></span>
							<?php if ( '' !== $remove_reason ) { ?>
								<span class="screen-reader-text" id="repository-webhook-management-disabled-reason-remove"><?php echo esc_html( $remove_reason ); ?></span>
							<?php } ?>
							<?php if ( null !== $webhooks_url ) { ?>
								<?php /* translators: %s: repository provider name. */ ?>
								<a href="<?php echo esc_url( $webhooks_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Manage repo webhooks on %s', 'ran-booster' ), $provider_label ) ); ?> <?php ExternalLinkMarker::print(); ?></a>
							<?php } ?>
						</div>
					<?php } ?>
				<?php } elseif ( ! $receiver_ready ) { ?>
					<?php
					self::print_site_notice( $site_notice );
					self::render_active_webhook_secret( $active_webhook_secret );
					?>
				<?php } else { ?>
					<p class="ran-booster-repository-webhook-state" data-ran-booster-repository-webhook-state><?php echo wp_kses( WebhookDisplayModel::state_line_html( $has_branch_consumer, $verified_at ), array( 'time' => array( 'datetime' => true ) ) ); ?></p>
					<?php self::render_active_webhook_secret( $active_webhook_secret ); ?>
					<?php if ( '' !== trim( $manual_setup_html ) ) { ?>
						<div class="ran-booster-manual-setup ran-booster-manual-setup--inline" data-ran-booster-manual-setup-inline>
							<?php echo $manual_setup_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured output is rendered and escaped by views/provider/manual-setup.php. ?>
						</div>
					<?php } else { ?>
						<p><?php esc_html_e( 'Booster can\'t manage this webhook here; manual updates still work.', 'ran-booster' ); ?></p>
					<?php } ?>
				<?php } ?>
			</div>
		</div></div></section>
		<?php
	}

	/**
	 * Render the repository's framed active webhook secret summary inset and compact
	 * inline Edit secret action shared by the manual-only repository view and managed
	 * webhook panel.
	 *
	 * @param array<string, mixed>|null $active_secret Display-safe webhook secret metadata.
	 */
	public static function render_active_webhook_secret( ?array $active_secret, ?bool $file_mods_disabled = null ): void {
		if ( null === $active_secret ) {
			return;
		}
		$label = is_string( $active_secret['label'] ?? null ) ? $active_secret['label'] : '';
		if ( '' === $label ) {
			return;
		}
		$scope_label    = is_string( $active_secret['scope_label'] ?? null ) ? $active_secret['scope_label'] : '';
		$target         = is_string( $active_secret['target'] ?? null ) ? $active_secret['target'] : '';
		$detail         = implode( ' · ', array_filter( array( $scope_label, $target ), static fn ( string $part ): bool => '' !== $part ) );
		$can_edit       = ! empty( $active_secret['can_edit'] );
		$read_only      = $file_mods_disabled ?? ! empty( $active_secret['file_mods_disabled'] );
		$config_managed = ! empty( $active_secret['config_managed'] );
		$secret_id      = is_string( $active_secret['id'] ?? null ) ? $active_secret['id'] : '';
		$edit_url       = is_string( $active_secret['edit_url'] ?? null ) ? $active_secret['edit_url'] : '';
		$edit_nonce     = is_string( $active_secret['nonce'] ?? null ) ? $active_secret['nonce'] : '';
		if ( '' === $edit_nonce && '' !== $secret_id ) {
			$provider_code = is_string( $active_secret['provider_code'] ?? null ) ? $active_secret['provider_code'] : '';
			if ( '' === $provider_code && '' !== $edit_url ) {
				$edit_parts = wp_parse_url( $edit_url );
				$edit_query = is_array( $edit_parts ) && is_string( $edit_parts['query'] ?? null ) ? $edit_parts['query'] : '';
				if ( '' !== $edit_query ) {
					parse_str( $edit_query, $query_args );
					$provider_code = is_string( $query_args['tab'] ?? null ) ? $query_args['tab'] : '';
				}
			}
			if ( '' !== $provider_code ) {
				$edit_nonce = wp_create_nonce(
					ProviderProfileAdminController::nonce_action( 'save-webhook-profile', $provider_code, $secret_id )
				);
			}
		}
		?>
		<div class="ran-booster-repository-webhook-management__secret-identity" data-ran-booster-repository-webhook-secret>
			<span class="ran-booster-repository-webhook-management__secret-meta">
				<span class="ran-booster-repository-webhook-management__secret-cue"><?php esc_html_e( 'Active secret', 'ran-booster' ); ?></span>
				<span class="ran-booster-repository-webhook-management__secret-summary">
					<span class="ran-booster-repository-webhook-management__secret-name"><?php echo esc_html( $label ); ?></span>
					<?php if ( '' !== $detail ) { ?>
						<span class="description"><?php echo esc_html( $detail ); ?></span>
					<?php } ?>
				</span>
			</span>
			<?php if ( $can_edit ) { ?>
				<?php if ( $read_only ) { ?>
					<button type="button" class="<?php echo esc_attr( ButtonClasses::for( 'brand', 'minimal', true ) . ' ran-booster-repository-webhook-management__secret-action' ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Edit secret', 'ran-booster' ); ?></button>
				<?php } else { ?>
					<a href="<?php echo esc_url( $edit_url ); ?>" class="<?php echo esc_attr( ButtonClasses::for( 'brand', 'minimal', true, true ) . ' ran-booster-open-credential-modal ran-booster-repository-webhook-management__secret-action' ); ?>" data-modal="webhook" data-id="<?php echo esc_attr( $secret_id ); ?>" data-label="<?php echo esc_attr( $label ); ?>" data-scope="<?php echo esc_attr( (string) ( $active_secret['scope'] ?? '' ) ); ?>" data-target="<?php echo esc_attr( $target ); ?>" data-webhook-in-use="1"<?php echo '' !== $edit_nonce ? ' data-nonce="' . esc_attr( $edit_nonce ) . '"' : ''; ?>><?php esc_html_e( 'Edit secret', 'ran-booster' ); ?></a>
				<?php } ?>
			<?php } elseif ( $config_managed ) { ?>
				<span class="description"><?php esc_html_e( 'Managed by deployment configuration', 'ran-booster' ); ?></span>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed>                     $package
	 * @param array{stylesheet:string,template:string} $active_theme
	 */
	private function render_package(
		array $package,
		bool $receiver_ready,
		bool $verified_push_available,
		?string $verified_push_at,
		array $active_theme
	): void {
		$type                = is_string( $package['type'] ?? null ) ? $package['type'] : 'plugin';
		$identifier          = is_string( $package['identifier'] ?? null ) ? $package['identifier'] : '';
		$display_name        = is_string( $package['display_name'] ?? null ) ? $package['display_name'] : $identifier;
		$settings_url        = is_string( $package['settings_url'] ?? null ) ? $package['settings_url'] : '';
		$updates_url         = '' !== $settings_url ? $settings_url . '#ran-booster-deployment-policy' : '';
		$type_label          = 'theme' === $type ? __( 'Theme', 'ran-booster' ) : __( 'Plugin', 'ran-booster' );
		$release             = 'release_asset' === ( $package['source'] ?? null );
		$source              = $release ? __( 'Releases', 'ran-booster' ) : __( 'Branch', 'ran-booster' );
		$policy              = is_string( $package['deployment_policy'] ?? null ) ? $package['deployment_policy'] : 'disabled';
		$policy_label        = PackageStatusProjection::policy_label( $policy );
		$policy_intent       = PackageStatusProjection::policy_intent( $policy );
		$wp_state            = $this->wordpress_state( $package, $type, $identifier, $active_theme );
		$awaiting_first_push = PackagePagePresenter::awaiting_first_push(
			(string) ( $package['source'] ?? '' ),
			$policy,
			$receiver_ready,
			$verified_push_available,
			$verified_push_at
		);
		$push_anchor         = current_user_can( 'manage_options' ) ? '#ran-booster-repository-webhook-heading' : null;
		if ( ! $release && is_string( $package['branch'] ?? null ) && '' !== $package['branch'] ) {
			$source .= ' · ' . $package['branch'];
		}
		if ( ! $release && is_string( $package['subdirectory'] ?? null ) && '' !== $package['subdirectory'] ) {
			$source .= ' · ' . $package['subdirectory'];
		}
		?>
		<tr>
			<td data-label="<?php esc_attr_e( 'Package', 'ran-booster' ); ?>">
				<div class="ran-booster-repository-detail__package">
					<?php if ( '' !== $settings_url ) { ?>
						<a href="<?php echo esc_url( $settings_url ); ?>" class="ran-booster-repository-detail__package-name"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'theme' === $type ? 'site-frame' : 'blocks', 'ran-booster-icon--muted', 15 ); ?><strong><?php echo esc_html( $display_name ); ?></strong></span></a>
					<?php } else { ?>
						<strong class="ran-booster-repository-detail__package-name"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'theme' === $type ? 'site-frame' : 'blocks', 'ran-booster-icon--muted', 15 ); ?><span><?php echo esc_html( $display_name ); ?></span></span></strong>
					<?php } ?>
					<span class="description"><?php echo esc_html( $type_label ); ?></span>
				</div>
			</td>
			<td data-label="<?php esc_attr_e( 'Update source', 'ran-booster' ); ?>"><div><span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php AdminIcon::print( $release ? 'tag' : 'git-branch', 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( $source ); ?></span></span>
			<?php if ( $release ) { ?>
				<br><span class="description"><?php esc_html_e( 'Ignores pushes', 'ran-booster' ); ?></span>
			<?php } ?></div></td>
			<td data-label="<?php esc_attr_e( 'Updates', 'ran-booster' ); ?>">
				<div class="ran-booster-repository-detail__updates">
					<?php if ( '' !== $updates_url ) { ?>
						<a class="ran-booster-repository-detail__updates-link" href="<?php echo esc_url( $updates_url ); ?>">
							<?php StatusBadge::print_intent( $policy_label, $policy_intent ); ?>
							<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: package name. */ __( 'Change updates for %s', 'ran-booster' ), $display_name ) ); ?></span>
						</a>
					<?php } else { ?>
						<?php StatusBadge::print_intent( $policy_label, $policy_intent ); ?>
					<?php } ?>
					<?php if ( $awaiting_first_push ) { ?>
						<span class="description">
							<span class="ran-booster-inline-label ran-booster-inline-label--tight">
								<?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 14 ); ?>
								<?php if ( null !== $push_anchor ) { ?>
									<a href="<?php echo esc_url( $push_anchor ); ?>"><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></a>
								<?php } else { ?>
									<span><?php esc_html_e( 'No push received yet', 'ran-booster' ); ?></span>
								<?php } ?>
							</span>
						</span>
					<?php } ?>
				</div>
			</td>
			<td data-label="<?php esc_attr_e( 'WordPress state', 'ran-booster' ); ?>">
				<?php StatusBadge::print_intent( $wp_state['label'], $wp_state['intent'] ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * @param array<string, mixed>               $row
	 * @param list<array<string, mixed>>         $packages
	 * @param array{label:string,intent:string}  $push_state
	 * @param array<string, mixed>               $summary_context
	 */
	private function render_summary_sidebar(
		array $row,
		array $packages,
		int $omitted,
		bool $has_branch_consumer,
		string $activity_url,
		array $push_state,
		?string $verified_at,
		array $summary_context,
		?ExtensionMetadata $provider_extension = null
	): void {
		$repository          = is_string( $row['repository'] ?? null ) ? $row['repository'] : '';
		$repository_url      = is_string( $row['repository_url'] ?? null ) ? $row['repository_url'] : '';
		$package_total       = count( $packages ) + $omitted;
		$branch_packages     = array_values(
			array_filter(
				$packages,
				static fn ( array $package ): bool => 'branch' === ( $package['source'] ?? null )
			)
		);
		$branch_count        = count( $branch_packages );
		$automatic_count     = count(
			array_filter(
				$branch_packages,
				static fn ( array $package ): bool => 'automatic' === ( $package['deployment_policy'] ?? null )
			)
		);
		$show_branch_state   = 0 < $branch_count || ( array() === $packages && $has_branch_consumer );
		$package_count_label = sprintf(
			/* translators: %d: number of packages connected to this repository. */
			_nx( '%d package', '%d packages', $package_total, 'Repository summary package count', 'ran-booster' ),
			$package_total
		);
		$package_value_label = ( 0 === $omitted && 0 < $branch_count )
			? sprintf(
				/* translators: 1: package count label (e.g. "1 package"), 2: Branch packages set to Automatic, 3: total Branch packages. */
				__( '%1$s · %2$d of %3$d set to Automatic', 'ran-booster' ),
				$package_count_label,
				$automatic_count,
				$branch_count
			)
			: $package_count_label;
		$secret_label = $this->webhook_secret_label( $row, $summary_context );
		?>
		<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone ran-booster-repository-detail__sidebar" aria-label="<?php esc_attr_e( 'Repository summary', 'ran-booster' ); ?>" data-ran-booster-repository-summary>
			<div>
				<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Push-to-Deploy', 'ran-booster' ); ?></p>
				<p class="ran-booster-package-summary__value"><span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 14 ); ?><?php StatusBadge::print_intent( $push_state['label'], $push_state['intent'] ); ?></span></p>
			</div>
			<?php if ( $show_branch_state ) { ?>
			<div>
				<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Last verified', 'ran-booster' ); ?></p>
				<p class="ran-booster-package-summary__value">
					<?php if ( null !== $verified_at ) { ?>
						<time datetime="<?php echo esc_attr( $verified_at ); ?>"><?php echo esc_html( WebhookDisplayModel::format_verified_at( $verified_at ) ); ?></time>
					<?php } else { ?>
						<?php esc_html_e( 'Never', 'ran-booster' ); ?>
					<?php } ?>
				</p>
				<?php if ( '' !== $activity_url ) { ?>
					<p class="ran-booster-package-summary__meta"><a class="ran-booster-inline-label ran-booster-inline-label--tight" href="<?php echo esc_url( $activity_url ); ?>"><?php AdminIcon::print( 'history', 'ran-booster-icon--muted', 13 ); ?><span><?php esc_html_e( 'View activity', 'ran-booster' ); ?></span></a></p>
				<?php } ?>
			</div>
			<?php } ?>
			<div>
				<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Packages', 'ran-booster' ); ?></p>
				<p class="ran-booster-package-summary__value"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'layers', 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( $package_value_label ); ?></span></span></p>
				<?php if ( 0 < $omitted ) { ?>
					<p class="ran-booster-package-summary__meta">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: shown package count, 2: omitted package count. */
								__( '%1$d shown; %2$d more connected', 'ran-booster' ),
								count( $packages ),
								$omitted
							)
						);
						?>
					</p>
				<?php } ?>
				<?php if ( '' !== $repository_url ) { ?>
					<p class="ran-booster-package-summary__meta"><a href="<?php echo esc_url( $repository_url ); ?>" class="ran-booster-repository-link" target="_blank" rel="noopener noreferrer"><?php AdminIcon::print_provider( $provider_extension, 'ran-booster-icon--muted', 14, true ); ?><span><?php esc_html_e( 'Open repository', 'ran-booster' ); ?><span class="screen-reader-text"> <?php echo esc_html( $repository ); ?></span> <?php ExternalLinkMarker::print(); ?></span></a></p>
				<?php } ?>
			</div>
			<div>
				<p class="ran-booster-summary-grid__label"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></p>
				<p class="ran-booster-package-summary__value"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'key', 'ran-booster-icon--muted', 14 ); ?><span><?php echo esc_html( $secret_label ); ?></span></span></p>
			</div>
		</aside>
		<?php
	}

	/** @param list<array<string, mixed>> $details */
	private function render_facts( array $details ): void {
		?>
		<dl class="ran-booster-repository-detail__facts">
		<?php foreach ( $details as $detail ) { ?>
			<div><dt class="ran-booster-repository-detail__fact-label"><?php echo esc_html( (string) ( $detail['label'] ?? '' ) ); ?></dt><dd><?php $this->render_detail_value( $detail ); ?></dd></div>
		<?php } ?>
		</dl>
		<?php
	}

	/** @param array<string, mixed> $row */
	private function render_provider_details( array $row ): void {
		$details = array_values(
			array_filter(
				is_array( $row['details'] ?? null ) ? $row['details'] : array(),
				fn ( mixed $detail ): bool => is_array( $detail )
					&& ! $this->is_webhook_activity_entry( $detail )
			)
		);
		if ( array() === $details ) {
			return;
		}
		?>
		<section class="ran-booster-settings-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-details-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<header class="ran-booster-settings-section__header"><h3 id="ran-booster-repository-details-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'repo', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Repository details', 'ran-booster' ); ?></span></span></h3></header>
			<div class="ran-booster-settings-section__body"><?php $this->render_facts( $details ); ?></div>
		</div></div></section>
		<?php
	}

	/** @param array<string, mixed> $entry */
	private function is_webhook_activity_entry( array $entry ): bool {
		$key = $entry['key'] ?? null;

		return is_string( $key ) && str_starts_with( $key, 'core:webhook-' );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<array<string, mixed>>
	 */
	private static function extract_packages( array $row ): array {
		return array_values( array_filter( is_array( $row['package_summaries'] ?? null ) ? $row['package_summaries'] : array(), static fn ( mixed $package ): bool => is_array( $package ) ) );
	}

	/** @param array<string, mixed> $row */
	private static function verified_at( array $row ): ?string {
		foreach ( is_array( $row['details'] ?? null ) ? $row['details'] : array() as $detail ) {
			if ( is_array( $detail ) && 'core:webhook-last-verified' === ( $detail['key'] ?? null ) && is_string( $detail['datetime'] ?? null ) && '' !== trim( $detail['datetime'] ) ) {
				return $detail['datetime'];
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed>      $row
	 * @param list<array<string,mixed>> $packages
	 */
	private static function has_automatic_branch( array $row, array $packages ): bool {
		if ( true === ( $row['has_automatic_branch_consumer'] ?? false ) ) {
			return true;
		}
		foreach ( $packages as $package ) {
			if ( 'branch' === ( $package['source'] ?? null ) && 'automatic' === ( $package['deployment_policy'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve the repository's Push-to-Deploy status label and intent once for header and sidebar.
	 *
	 * @param array<string, mixed>      $row
	 * @param list<array<string,mixed>> $packages
	 * @param array<string, mixed>      $summary_context
	 * @return array{label:string,intent:string}
	 */
	private static function resolve_push_state(
		array $row,
		array $packages,
		bool $receiver_ready,
		array $summary_context = array()
	): array {
		$override = $summary_context['push_state'] ?? null;
		if ( is_array( $override ) && is_string( $override['label'] ?? null ) && is_string( $override['intent'] ?? null ) ) {
			return array(
				'label'  => $override['label'],
				'intent' => $override['intent'],
			);
		}

		$source_key          = is_string( $row['source_key'] ?? null ) ? $row['source_key'] : '';
		$has_branch_consumer = in_array( $source_key, array( 'branch', 'mixed' ), true ) || true === ( $row['has_branch_consumer'] ?? false );
		$coverage            = is_string( $row['local_secret_coverage'] ?? null ) ? $row['local_secret_coverage'] : 'unknown';

		return WebhookDisplayModel::push_to_deploy_state(
			$has_branch_consumer,
			$receiver_ready,
			$coverage,
			self::verified_at( $row ),
			self::has_automatic_branch( $row, $packages )
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $summary_context
	 */
	private function webhook_secret_label( array $row, array $summary_context ): string {
		if ( is_string( $summary_context['webhook_secret_label'] ?? null ) && '' !== trim( $summary_context['webhook_secret_label'] ) ) {
			return $summary_context['webhook_secret_label'];
		}

		$coverage = is_string( $row['local_secret_coverage'] ?? null ) ? $row['local_secret_coverage'] : 'unknown';

		return match ( $coverage ) {
			'repository' => __( 'Repository secret', 'ran-booster' ),
			'shared'     => __( 'Shared secret', 'ran-booster' ),
			'none'       => __( 'None', 'ran-booster' ),
			default      => __( 'Unavailable', 'ran-booster' ),
		};
	}

	/**
	 * @param array<string, mixed>                     $package
	 * @param array{stylesheet:string,template:string} $active_theme
	 * @return array{active:bool,label:string,intent:string}
	 */
	private function wordpress_state( array $package, string $type, string $identifier, array $active_theme ): array {
		$provided = $package['wordpress_state'] ?? null;
		if ( is_array( $provided ) && is_string( $provided['label'] ?? null ) && is_string( $provided['intent'] ?? null ) ) {
			return array(
				'active' => true === ( $provided['active'] ?? false ),
				'label'  => $provided['label'],
				'intent' => $provided['intent'],
			);
		}

		return PackagePagePresenter::wordpress_state( $type, $identifier, $active_theme );
	}

	/** @param callable():(bool|string)|null $render_webhook_panel */
	private function capture_webhook_panel( ?callable $render_webhook_panel, ?string &$rendered_webhooks_url ): string {
		if ( null === $render_webhook_panel ) {
			return '';
		}

		$buffer_level = ob_get_level();
		ob_start();
		try {
			$rendered = $render_webhook_panel();
			$panel    = (string) ob_get_clean();
		} catch ( \Throwable $exception ) {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			BoosterLogger::log_exception(
				'repository webhook panel unavailable',
				$exception,
				array(
					'source'       => 'admin',
					'step'         => 'webhook_panel_render',
					'outcome_code' => 'webhook_panel_render_failed',
				)
			);
			return '';
		}

		if ( ! $rendered || '' === trim( $panel ) ) {
			return '';
		}
		$rendered_webhooks_url = is_string( $rendered ) ? $rendered : null;
		return $panel;
	}

	/** @param array<string, mixed> $detail */
	private function render_detail_value( array $detail ): void {
		$value    = is_string( $detail['value'] ?? null ) ? $detail['value'] : '';
		$tone     = is_string( $detail['tone'] ?? null ) ? $detail['tone'] : '';
		$datetime = is_string( $detail['datetime'] ?? null ) ? $detail['datetime'] : '';
		if ( '' !== $tone ) {
			?>
			<?php echo StatusBadge::for_intent( $value, StatusBadge::detail_intent( $tone ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
			<?php
			return;
		}
		if ( '' !== $datetime ) {
			?>
			<time datetime="<?php echo esc_attr( $datetime ); ?>"><?php echo esc_html( $value ); ?></time>
			<?php
			return;
		}
		echo esc_html( $value );
	}

	private function is_release_automation_key( mixed $key ): bool {
		return is_string( $key ) && (
			str_starts_with( $key, 'core:release-workflow-' )
			|| 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,63}:release-automation-/', $key )
		);
	}

	/** @param array<string, mixed> $row */
	private function render_provider_actions( array $row, string $provider_label, ?string $rendered_webhooks_url, bool $has_branch_consumer ): void {
		$actions = array_values(
			array_filter(
				is_array( $row['actions'] ?? null ) ? $row['actions'] : array(),
				fn ( mixed $action ): bool => is_array( $action )
					&& ! $this->is_release_automation_key( $action['key'] ?? null )
					&& ! $this->is_package_or_management_action( $action['key'] ?? null )
					&& ! ( ! $has_branch_consumer && 'core:provider-webhooks' === ( $action['key'] ?? null ) )
					&& ! ( null !== $rendered_webhooks_url && '' !== $rendered_webhooks_url && 'core:provider-webhooks' === ( $action['key'] ?? null )
						&& 'link' === ( $action['type'] ?? null ) && true === ( $action['external'] ?? false ) && true !== ( $action['disabled'] ?? false )
						&& ( $action['url'] ?? null ) === $rendered_webhooks_url )
			)
		);
		if ( array() === $actions ) {
			return;
		}
		?>
		<div class="ran-booster-repository-detail__actions">
		<?php foreach ( $actions as $action ) { ?>
			<?php $described_by = is_string( $action['described_by'] ?? null ) ? $action['described_by'] : ''; ?>
			<?php if ( 'post' === ( $action['type'] ?? null ) ) { ?>
				<?php $confirm = is_string( $action['confirm'] ?? null ) ? $action['confirm'] : ''; ?>
				<form method="post" action="<?php echo esc_url( (string) ( $action['url'] ?? '' ) ); ?>">
				<?php foreach ( is_array( $action['hidden'] ?? null ) ? $action['hidden'] : array() as $name => $value ) { ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $name ); ?>" value="<?php echo htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like hidden action values such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
				<?php } ?>
					<button type="submit" class="<?php echo esc_attr( ButtonClasses::secondary() ); ?>"<?php disabled( true === ( $action['disabled'] ?? false ) ); ?><?php echo '' !== $described_by ? ' aria-describedby="' . esc_attr( $described_by ) . '"' : ''; ?><?php echo '' !== $confirm ? ' data-reinstall-confirm-message="' . esc_attr( $confirm ) . '"' : ''; ?>><?php echo esc_html( (string) ( $action['label'] ?? '' ) ); ?></button>
				</form>
			<?php } elseif ( true === ( $action['disabled'] ?? false ) ) { ?>
				<button type="button" class="<?php echo esc_attr( ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"<?php echo '' !== $described_by ? ' aria-describedby="' . esc_attr( $described_by ) . '"' : ''; ?>><?php echo esc_html( (string) ( $action['label'] ?? '' ) ); ?></button>
			<?php } elseif ( 'link' === ( $action['type'] ?? null ) ) { ?>
				<?php $webhooks_link = 'core:provider-webhooks' === ( $action['key'] ?? null ) && true === ( $action['external'] ?? false ); ?>
				<?php /* translators: %s: repository provider name. */ ?>
				<a<?php echo $webhooks_link ? '' : ' class="' . esc_attr( ButtonClasses::secondary( false, true ) ) . '"'; ?> href="<?php echo esc_url( (string) ( $action['url'] ?? '' ) ); ?>"<?php echo true === ( $action['external'] ?? false ) ? ' target="_blank" rel="noopener noreferrer"' : ''; ?><?php echo '' !== $described_by ? ' aria-describedby="' . esc_attr( $described_by ) . '"' : ''; ?>><?php echo esc_html( $webhooks_link ? sprintf( __( 'Manage repo webhooks on %s', 'ran-booster' ), $provider_label ) : (string) ( $action['label'] ?? '' ) ); ?>
				<?php if ( $webhooks_link ) { ?>
					<?php ExternalLinkMarker::print(); ?>
				<?php } ?></a>
			<?php } ?>
		<?php } ?>
		</div>
		<?php
	}

	private static function print_site_notice( string $site_notice ): void {
		AdminNotice::print(
			'info',
			'<p>' . wp_kses_post( $site_notice ) . '</p>',
			array(
				'id'         => 'ran-booster-repository-webhook-site-notice',
				'classes'    => array( 'ran-booster-repository-webhook-management__notice' ),
				'attributes' => array( 'data-ran-booster-repository-webhook-site-notice' => true ),
			)
		);
	}

	private function is_package_or_management_action( mixed $key ): bool {
		return is_string( $key ) && ( 'core:webhook-management' === $key || 'core:webhook-cleanup-review' === $key || str_starts_with( $key, 'core:package-' ) );
	}
}
