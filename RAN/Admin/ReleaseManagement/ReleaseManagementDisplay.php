<?php
/**
 * Admin presentation and notice rendering for published release management surfaces.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderTabLinks;
use RAN\Deployment\PackageSourceGate;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * @internal Contributes release-specific state and actions to Core-owned package pages.
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 * @phpstan-type ReturnConfirmation array{branch:string,commit:string,short_commit:string,branch_version:string,installed_version:string,relationship:'newer'|'same'|'older',version_relationship:'newer'|'same'|'older',is_older:bool,return_nonce:string,confirmed_return_nonce:string}
 * @phpstan-type ReturnLookup array{branch:string,short_commit:string,is_default:bool,message:string}
 * @phpstan-type RepositoryState array{confirm_result?:array{outcome:'current'|'renamed'|'different'|'unavailable',repository?:string,repository_id?:string}|null,persisted_repository_id?:string,stored_deployment_policy?:?string,blocked?:bool,notice_id?:string}
 */
final class ReleaseManagementDisplay {
	public const ADMIN_POST_ACTIONS = array(
		'enable'           => 'ran_booster_release_enable',
		'refresh'          => 'ran_booster_release_refresh',
		'change_channel'   => 'ran_booster_release_change_channel',
		'return_to_branch' => 'ran_booster_release_return_to_branch',
		'switch_check'     => 'ran_booster_release_switch_check',
	);


	/**
	 * Single source of truth for whether the managed release browser and footer Review action can run.
	 *
	 * @param array<string, string> $nonce_actions
	 */
	public static function managed_browser_enabled(
		?ReleaseTrackingStatus $status,
		array $nonce_actions,
		?string $repository_blocker = null
	): bool {
		if ( null === $status || 'release_asset' !== $status->source() || ! $status->eligibility()->eligible() ) {
			return false;
		}
		$blocker = $repository_blocker ?? ReleaseTrackingOperations::repository_blocker( $status );

		return '' === $blocker
			&& '' !== ( $nonce_actions['list_candidates'] ?? '' )
			&& '' !== ( $nonce_actions['inspect_candidate'] ?? '' );
	}

	/**
	 * @param array<string,string> $nonce_actions
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}}|null $switch_confirmation
	 * @param list<array{version:string,tag:string,prerelease:bool,version_relationship?:string}> $browse_candidates
	 * @param array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null $last_check The stored release check; false when it cannot be read.
	 * @param ReturnConfirmation|null $return_confirmation
	 * @param array{has_releases?:bool,rate_limited?:bool,failed?:bool,access_reason?:?string,checked_at?:int}|null $recheck_outcome
	 * @param ReturnLookup|null $return_lookup
	 * @param RepositoryState|null $repository_state
	 * @param StoredSwitchCheckRecord|null $kept_switch_check
	 * @param array<string, mixed>|null $return_branch_list
	 */
	public function render_settings(
		object $package,
		?ReleaseTrackingStatus $status,
		string $settings_url,
		string $selected_channel = '',
		array $nonce_actions = array(),
		bool $eligibility_recheck = false,
		string $operation_notice_html = '',
		array $repository_conflict = array(),
		bool $updates_forced_off = false,
		?array $switch_confirmation = null,
		string $browse_message = '',
		string $readiness_message = '',
		string $browse_channel = 'stable',
		array $browse_candidates = array(),
		array|false|null $last_check = null,
		bool $return_provider_available = true,
		?array $return_confirmation = null,
		?string $manage_credentials_url = null,
		?array $recheck_outcome = null,
		?bool $release_immutable = null,
		string $return_notice_html = '',
		?array $return_lookup = null,
		string $return_branch_input = '',
		?array $repository_state = null,
		?array $kept_switch_check = null,
		bool $switch_releases_open = false,
		bool $return_branch_list_available = false,
		?array $return_branch_list = null,
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): void {
		unset( $eligibility_recheck, $readiness_message, $browse_channel, $recheck_outcome ); // Retain the public named-parameter contract.
		if ( ! $this->is_projection( $package ) ) {
			return;
		}

		$eligibility      = $status?->eligibility();
		$status_available = null !== $status && null !== $eligibility;
		$source           = $status_available ? $status->source() : $package->source();

		if ( 'branch' === $source ) {
			$this->render_switch_to_releases_panel(
				$package,
				$status,
				$settings_url,
				$selected_channel,
				$nonce_actions,
				$operation_notice_html,
				$repository_conflict,
				$updates_forced_off,
				$switch_confirmation,
				$manage_credentials_url,
				$repository_state,
				$kept_switch_check,
				$switch_releases_open,
				$working_copy_blocked,
				$working_copy_notice_id
			);
			return;
		}

		$selected_channel          = $status_available ? $status->channel() : null;
		$eligibility_code          = $status_available ? $eligibility->code() : '';
		$subdirectory_incompatible = 'subdirectory_not_supported' === $eligibility_code;
		$release_view_url          = add_query_arg( array( 'source_view' => 'release_asset' ), $settings_url );
		$track_form_id             = 'ran-booster-release-track-form';
		$track_nonce_action        = null;
		$refresh_nonce_action      = null;
		if ( $status_available && ! $subdirectory_incompatible ) {
			$track_nonce_action   = $nonce_actions['change_channel'] ?? null;
			$refresh_nonce_action = $nonce_actions['refresh'] ?? null;
		}
		$repository_confirm_notice  = PackageStatusProjection::repository_confirm_notice(
			$repository_state['confirm_result'] ?? null,
			(string) ( $repository_state['persisted_repository_id'] ?? '' ),
			$repository_state['stored_deployment_policy'] ?? null
		);
		$readopt_base_url           = strtok( $settings_url, '#' );
		$readopt_url                = null !== $repository_confirm_notice
			&& 'different' === $repository_confirm_notice['outcome']
			&& '' !== $package->identifier()
			&& PackageStatusProjection::can_readopt( $package->type() )
			? add_query_arg( 'readopt', '1', is_string( $readopt_base_url ) ? $readopt_base_url : $settings_url ) . '#ran-booster-danger-zone'
			: null;
		$repository_changed_blocked = (bool) ( $repository_state['blocked'] ?? ( 'different' === ( $repository_confirm_notice['outcome'] ?? null ) ) );
		$repository_notice_id       = (string) ( $repository_state['notice_id'] ?? '' );
		$resolved_changed_notice_id = $repository_changed_blocked
			? ( '' !== $repository_notice_id ? $repository_notice_id : 'ran-booster-repository-confirm-result' )
			: '';
		$track_mode                 = 'managed';
		$failure_code               = $status_available ? $status->failure_code() : '';
		$repository_blocker         = ReleaseTrackingOperations::repository_blocker( $status );
		$repository_conflict_code   = 'release_repository_conflict' === $repository_blocker;
		$repository_source_blocked  = 'repository_source_unavailable' === $repository_blocker;
		$repository_blocked         = '' !== $repository_blocker;
		$track_disabled             = null === $track_nonce_action || $repository_blocked;
		$automatic_policy           = $status_available && 'automatic' === $status->deployment_policy();
		$refresh_enabled            = null !== $refresh_nonce_action && ! $repository_blocked;
		$browser_enabled            = ! $repository_changed_blocked && ! $working_copy_blocked && self::managed_browser_enabled( $status, $nonce_actions, $repository_blocker );
		$status_notice_visible      = $status_available && '' !== $failure_code && ! $repository_blocked && ! $this->eligibility_explains_failure( $status );
		$readiness_context          = array(
			'repository_blocker'     => $repository_blocker,
			'updates_forced_off'     => $updates_forced_off,
			'manage_credentials_url' => $manage_credentials_url,
		);
		$package_policy             = $status_available
			? $status->deployment_policy()
			: ( is_callable( array( $package, 'deployment_policy' ) ) && is_string( $package->deployment_policy() )
				? $package->deployment_policy()
				: null );
		$readiness                  = PackageStatusProjection::release_readiness(
			'package_page',
			'theme' === $package->type() ? 'theme' : 'plugin',
			$eligibility,
			$status,
			$last_check,
			$package_policy,
			$release_immutable,
			$readiness_context
		);
		$readiness_open             = ! $readiness['is_ready'] || null !== $repository_confirm_notice || $repository_changed_blocked;
		$readiness_session_key      = 'release:' . $package->type() . ':' . $package->identifier();
		$checked_html               = $this->checked_time_html( $readiness['checked_at'] );
		$subdirectory_status_notice = $status_notice_visible && $subdirectory_incompatible && 'subdirectory_not_supported' === $failure_code;
		$gate_notice                = $repository_conflict_code
			? __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' )
			: ( $repository_source_blocked
				? __( 'Booster could not safely read this package\'s repository storage. Check package storage and retry.', 'ran-booster' )
				: ( ! $status_available
					? __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' )
					: ( ! $eligibility->eligible() && ! $subdirectory_status_notice
						? $this->eligibility_message( $eligibility, $source )
						: '' ) ) );
		$release_track_short        = null === $selected_channel ? __( 'Unknown', 'ran-booster' ) : $this->release_track_label( $selected_channel );
		$release_track_summary      = null === $selected_channel ? __( 'Unknown', 'ran-booster' ) : PackageStatusProjection::release_track_label( $selected_channel, true );
		?>
		<section class="ran-booster-release-management" aria-labelledby="ran-booster-release-management-heading">
			<?php ob_start(); ?>
				<?php $this->render_gate_notice( $gate_notice, $repository_conflict_code, $repository_conflict ); ?>
				<?php if ( $status_available && ! $eligibility->eligible() && $this->requires_update_uri_remediation( $eligibility ) ) { ?>
					<?php $this->render_update_uri_remediation( $package->type(), $eligibility->expected_update_uri() ); ?>
				<?php } ?>
				<?php if ( '' !== $operation_notice_html || $status_notice_visible ) { ?>
					<div class="ran-booster-release-notices" data-ran-booster-release-notices>
						<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Retain the public named-parameter contract. Captured trusted admin operation notice. ?>
						<?php echo $operation_notice_html; ?>
						<?php if ( $status_notice_visible ) { ?>
							<?php $status_reason = null === $status->preflight() ? '' : $status->preflight()->reason_code(); ?>
							<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-release-status-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
								<p><?php echo esc_html( $this->diagnostic_message( $failure_code, $status_reason ) ); ?></p>
							</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
							<?php $this->render_failure_help( $failure_code, '', $status_reason ); ?></div>
						<?php } ?>
					</div>
				<?php } ?>
			<?php $pane_header = trim( (string) ob_get_clean() ); ?>
			<?php if ( '' !== $pane_header ) { ?>
				<header class="ran-booster-package-source-pane__header">
					<?php echo $pane_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured markup rendered by this class. ?>
				</header>
			<?php } ?>
			<div class="ran-booster-release-stack">
				<?php if ( $working_copy_blocked ) { ?>
					<?php
					$this->render_disabled_working_copy_switch(
						'branch',
						'ran-booster-switch-to-branch',
						'ran-booster-switch-to-branch-heading',
						__( 'Switch to branch', 'ran-booster' ),
						$working_copy_notice_id
					);
					?>
				<?php } else { ?>
					<?php
					$switch_to_branch_open = ! $repository_changed_blocked
						&& ( null !== $return_confirmation
							|| null !== $return_lookup
							|| null !== $return_branch_list
							|| '' !== trim( $return_branch_input )
							|| '' !== $return_notice_html );
					?>
					<div data-ran-booster-ui-disclosure="package-switch-to-branch" data-ran-booster-ui-disclosure-density="compact"<?php echo $repository_changed_blocked ? ' data-ran-booster-disclosure-disabled="true" data-ran-booster-disclosure-describedby="' . esc_attr( $resolved_changed_notice_id ) . '"' : ''; ?>>
						<details id="ran-booster-switch-to-branch" class="ran-booster-settings-disclosure ran-booster-switch-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure<?php echo $switch_to_branch_open ? ' open' : ''; ?>>
							<summary<?php echo $repository_changed_blocked ? ' aria-disabled="true" aria-describedby="' . esc_attr( $resolved_changed_notice_id ) . '"' : ''; ?>>
								<h3 id="ran-booster-switch-to-branch-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php esc_html_e( 'Switch to branch', 'ran-booster' ); ?></h3>
							</summary>
							<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body ran-booster-switch-disclosure__body">
								<?php
								$this->render_return_to_branch(
									$package,
									$nonce_actions['return_to_branch'] ?? null,
									$return_notice_html,
									$automatic_policy,
									$updates_forced_off,
									$status_available && 'disabled' === $status->deployment_policy(),
									! $return_provider_available,
									\RAN\Deployment\PackageSourceGate::pauses( \RAN\PackageSource::BRANCH ),
									$nonce_actions['return_preflight'] ?? '',
									$return_confirmation,
									$release_view_url,
									$return_lookup,
									$return_branch_input,
									$repository_changed_blocked,
									$resolved_changed_notice_id,
									$return_branch_list_available,
									$return_branch_list
								);
								?>
							</div>
						</details>
					</div>
				<?php } ?>
			<div data-ran-booster-ui-disclosure="package-release-readiness" data-ran-booster-ui-disclosure-density="compact" data-ran-booster-readiness-session-key="<?php echo esc_attr( $readiness_session_key ); ?>">
			<details id="ran-booster-release-readiness" class="ran-booster-settings-disclosure ran-booster-readiness-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure<?php echo $readiness_open ? ' open' : ''; ?>>
				<summary>
					<h3 id="ran-booster-release-management-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php esc_html_e( 'Release readiness', 'ran-booster' ); ?></h3>
					<small id="ran-booster-release-readiness-status" class="ran-booster-advanced-source-summary" data-ran-booster-ui-disclosure-meta>
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( $readiness['badge_label'], $readiness['badge_intent'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
					</small>
				</summary>
				<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body ran-booster-readiness-disclosure__body">
				<ul class="ran-booster-readiness-list">
					<?php foreach ( $readiness['gates'] as $gate ) { ?>
						<li class="ran-booster-readiness-item <?php echo esc_attr( $gate['state'] ); ?>" data-ran-booster-readiness-gate="<?php echo esc_attr( $gate['key'] ); ?>">
							<?php \RAN\Admin\Component\NoticeIcon::print_state( $gate['state'] ); ?>
							<strong><?php echo esc_html( $gate['label'] ); ?></strong>
							<?php
							echo '<span>' . esc_html( $gate['message'] );
							if ( null !== $gate['fix_url'] && null !== $gate['fix_label'] && '' !== $gate['fix_url'] && '' !== $gate['fix_label'] ) {
								echo ' <a href="' . esc_url( $gate['fix_url'] ) . '">' . esc_html( $gate['fix_label'] ) . '</a>';
							}
							echo '</span>';
							?>
						</li>
					<?php } ?>
				</ul>
				<?php if ( array() !== $readiness['warnings'] ) { ?>
					<ul class="ran-booster-readiness-list ran-booster-readiness-warnings" aria-label="<?php esc_attr_e( 'Release readiness warnings', 'ran-booster' ); ?>">
						<?php foreach ( $readiness['warnings'] as $warning ) { ?>
							<li class="ran-booster-readiness-item <?php echo esc_attr( $warning['state'] ); ?>" data-ran-booster-readiness-warning="<?php echo esc_attr( $warning['key'] ); ?>">
								<?php \RAN\Admin\Component\NoticeIcon::print_state( $warning['state'] ); ?>
								<strong><?php echo esc_html( $warning['label'] ); ?></strong>
								<?php
								echo '<span>' . esc_html( $warning['message'] );
								if ( null !== $warning['fix_url'] && null !== $warning['fix_label'] && '' !== $warning['fix_url'] && '' !== $warning['fix_label'] ) {
									echo ' <a href="' . esc_url( $warning['fix_url'] ) . '">' . esc_html( $warning['fix_label'] ) . '</a>';
								}
								echo '</span>';
								?>
							</li>
						<?php } ?>
					</ul>
				<?php } ?>
				<?php ob_start(); ?>
					<?php if ( $status_available && '' === $failure_code && ! $browser_enabled && ! $repository_blocked && ! $repository_changed_blocked && ! $working_copy_blocked ) { ?>
						<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'Published release browsing is unavailable until the current package status and controls are available.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
					<?php } elseif ( $status_available && $track_disabled && '' === $failure_code && ! $repository_blocked ) { ?>
						<?php $this->render_controls_unavailable(); ?>
					<?php } ?>
				<?php $panel_notices = trim( (string) ob_get_clean() ); ?>
				<?php if ( '' !== $panel_notices ) { ?>
					<div class="ran-booster-release-notices" data-ran-booster-release-notices>
						<?php echo $panel_notices; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured markup rendered by this class. ?>
					</div>
				<?php } ?>
				<div class="ran-booster-readiness-actions">
					<?php if ( null !== $repository_confirm_notice ) { ?>
						<div
							id="ran-booster-repository-confirm-result"
							class="notice notice-<?php echo esc_attr( $repository_confirm_notice['intent'] ); ?> inline ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $repository_confirm_notice['intent'] ); ?>"
							role="status"
							aria-live="polite"
							tabindex="-1"
							data-ran-booster-ui-notice
							data-ran-booster-ui-notice-intent="<?php echo esc_attr( $repository_confirm_notice['intent'] ); ?>"
						>
							<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo wp_kses_post( $repository_confirm_notice['html'] ); ?></p></div>
							<?php if ( null !== $readopt_url ) { ?>
								<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>
									<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', true, true ) . ' ran-wp-ui-notice__action-button' ); ?>" href="<?php echo esc_url( $readopt_url ); ?>" data-ran-booster-readopt-shortcut><?php esc_html_e( 'Stop managing and adopt again', 'ran-booster' ); ?></a>
								</div>
							<?php } ?>
							<?php \RAN\Admin\Component\NoticeIcon::print_intent( $repository_confirm_notice['intent'] ); ?>
						</div>
					<?php } ?>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-release-check-form"<?php echo $refresh_enabled ? ' data-ran-booster-package-mutation' : ''; ?>>
						<?php if ( $refresh_enabled ) { ?>
							<?php $this->admin_post_fields( 'refresh', $package, $refresh_nonce_action ); ?>
							<input type="hidden" name="return_to_settings" value="1">
						<?php } ?>
						<span class="ran-booster-reason-tooltip">
							<button type="submit" id="ran-booster-release-readiness-check" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"<?php disabled( ! $refresh_enabled ); ?> aria-disabled="<?php echo $refresh_enabled ? 'false' : 'true'; ?>"<?php echo $refresh_enabled ? ' data-ran-booster-save-and-check data-ran-booster-release-check-now' : ''; ?> data-ran-booster-busy-label="<?php echo esc_attr( __( 'Checking…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Checking published releases and readiness. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php esc_html_e( 'Check now', 'ran-booster' ); ?></button>
							<span id="ran-booster-release-readiness-check-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-release-check-reason hidden></span>
						</span>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
					</form>
					<?php if ( '' !== $checked_html ) { ?>
						<span class="ran-booster-readiness-actions__meta"><?php echo $checked_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The check time is escaped where it is built. ?></span>
					<?php } ?>
					<span class="ran-booster-readiness-actions__end" data-ran-booster-readiness-actions-end>
						<?php TagReleaseWorkflowSnippet::render_trigger_button( $package, $status, 'readiness' ); ?>
					</span>
					<?php
					ob_start();
					if ( $status_available ) {
						do_action( 'ran_booster_admin_package_release_readiness_actions', $package, $status );
					}
					$add_on_actions = trim( (string) ob_get_clean() );
					?>
					<?php if ( '' !== $add_on_actions ) { ?>
						<span class="ran-booster-readiness-actions__links">
							<?php echo $add_on_actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Add-on hook output is rendered as-is, as before. ?>
						</span>
					<?php } ?>
				</div>
				<?php TagReleaseWorkflowSnippet::render_dialog_source( $package, $status ); ?>
				</div>
			</details></div>
			</div>
		</section>
		<?php $release_track_open = ! $readiness_open || '' !== $browse_message || array() !== $browse_candidates; ?>
		<div data-ran-booster-ui-disclosure="package-release-track" data-ran-booster-ui-disclosure-density="compact">
		<details id="ran-booster-release-track-settings" class="ran-booster-settings-disclosure ran-booster-release-track-section ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure<?php echo $release_track_open ? ' open' : ''; ?>>
			<summary>
				<h3 class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php esc_html_e( 'Release track', 'ran-booster' ); ?></h3>
				<small class="ran-booster-advanced-source-summary" data-ran-booster-ui-disclosure-meta>
					<?php
					$release_track_badge = \RAN\Admin\Component\StatusBadge::for_intent(
						(string) $release_track_summary,
						'none',
						array(
							'data-ran-booster-track-stable-label' => __( 'Stable track', 'ran-booster' ),
							'data-ran-booster-track-preview-label' => __( 'Preview track', 'ran-booster' ),
							'data-ran-booster-track-stable-short' => __( 'Stable', 'ran-booster' ),
							'data-ran-booster-track-preview-short' => __( 'Preview', 'ran-booster' ),
							'data-ran-booster-track-short' => (string) $release_track_short,
							'data-ran-booster-release-track-summary' => '',
						)
					);
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every attribute and label.
					echo $release_track_badge;
					?>
				</small>
			</summary>
			<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body">
				<?php
				$this->render_release_track_settings(
					$track_mode,
					$track_disabled,
					$selected_channel,
					$package,
					$track_nonce_action,
					$track_form_id,
					null,
					array(
						'stable'     => '',
						'prerelease' => '',
					),
					$status,
					$browse_candidates
				);
				?>
				<?php $this->render_managed_candidate_browser( $status, $nonce_actions, $browser_enabled, null, $package->display_name(), '' !== $browse_message || array() !== $browse_candidates, $release_view_url ); ?>
				<?php if ( '' !== $browse_message || array() !== $browse_candidates ) { ?>
				<noscript>
					<?php if ( array() !== $browse_candidates ) { ?>
						<?php $browse_choice_labels = $this->release_choice_labels( $browse_candidates, $status ); ?>
						<?php
						$has_blocked_older = 'manual' !== ( $status?->deployment_policy() ?? '' )
							&& array() !== array_filter(
								$browse_candidates,
								static fn ( array $candidate ): bool => 'older' === ( $candidate['version_relationship'] ?? '' )
							);
						?>
						<fieldset class="ran-booster-release-candidates" disabled>
							<?php foreach ( $browse_candidates as $candidate_index => $candidate ) { ?>
								<label class="ran-booster-release-candidate">
									<input type="radio" name="ran_booster_browse_candidate" disabled>
									<span><?php echo esc_html( $browse_choice_labels[ $candidate_index ] ?? $candidate['version'] ); ?></span>
								</label>
							<?php } ?>
						</fieldset>
						<?php if ( $has_blocked_older ) { ?>
							<p><?php esc_html_e( 'Older releases need Updates set to Manual.', 'ran-booster' ); ?></p>
						<?php } ?>
					<?php } ?>
					<?php if ( '' !== $browse_message ) { ?>
						<p role="status"><?php echo esc_html( $browse_message ); ?></p>
					<?php } ?>
				</noscript>
				<?php } ?>
			</div>
		</details></div>
		<?php
	}

	private function render_disabled_working_copy_switch(
		string $target,
		string $id,
		string $heading_id,
		string $label,
		string $notice_id,
		string $extra_container_class = ''
	): void {
		$describedby     = trim( $notice_id );
		$title           = PackagePagePresenter::working_copy_disabled_reason();
		$container_class = trim(
			'ran-booster-disclosure ran-booster-switch-disclosure '
			. ( '' !== $extra_container_class ? $extra_container_class . ' ' : '' )
			. 'ran-booster-switch-disclosure--disabled'
		);
		?>
		<div class="<?php echo esc_attr( $container_class ); ?>" data-ran-booster-working-copy-switch="<?php echo esc_attr( $target ); ?>">
			<button
				type="button"
				id="<?php echo esc_attr( $id ); ?>"
				class="ran-booster-switch-disclosure__disabled-trigger"
				disabled="disabled"
				aria-disabled="true"
				<?php if ( '' !== $describedby ) { ?>
					aria-describedby="<?php echo esc_attr( $describedby ); ?>"
				<?php } ?>
				title="<?php echo esc_attr( $title ); ?>"
				data-ran-booster-working-copy="1"
			>
				<span id="<?php echo esc_attr( $heading_id ); ?>" class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php echo esc_html( $label ); ?></span>
			</button>
		</div>
		<?php
	}

	/**
	 * Inline Switch to releases disclosure panel on Branch package edit screens (#894 slice 3, #1476).
	 * Sits first in the Branch Update source stack directly above Branch readiness.
	 *
	 * @param array<string,string> $nonce_actions
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}}|null $switch_confirmation
	 * @param RepositoryState|null $repository_state
	 * @param StoredSwitchCheckRecord|null $kept_switch_check
	 */
	private function render_switch_to_releases_panel(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status,
		string $settings_url,
		string $selected_channel,
		array $nonce_actions,
		string $operation_notice_html,
		array $repository_conflict,
		bool $updates_forced_off,
		?array $switch_confirmation,
		?string $manage_credentials_url,
		?array $repository_state,
		?array $kept_switch_check,
		bool $switch_releases_open,
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): void {
		$eligibility                = $status?->eligibility();
		$status_available           = null !== $status && null !== $eligibility;
		$expected_update_uri        = $status_available ? $eligibility->expected_update_uri() : '';
		$repository_changed_blocked = (bool) ( $repository_state['blocked'] ?? false );
		$repository_notice_id       = (string) ( $repository_state['notice_id'] ?? '' );
		$resolved_changed_notice_id = $repository_changed_blocked
			? ( '' !== $repository_notice_id ? $repository_notice_id : 'ran-booster-branch-saved-repository-status' )
			: '';
		if ( $working_copy_blocked ) {
			$this->render_disabled_working_copy_switch(
				'releases',
				'ran-booster-switch-to-releases',
				'ran-booster-switch-to-releases-heading',
				__( 'Switch to releases', 'ran-booster' ),
				$working_copy_notice_id,
				'ran-booster-switch-releases-disclosure'
			);
			return;
		}
		$repository_blocker        = ReleaseTrackingOperations::repository_blocker( $status );
		$repository_conflict_code  = 'release_repository_conflict' === $repository_blocker;
		$repository_source_blocked = 'repository_source_unavailable' === $repository_blocker;
		$repository_blocked        = '' !== $repository_blocker;
		$track_nonce_action        = $status_available && $eligibility->eligible() ? ( $nonce_actions['enable'] ?? null ) : null;
		$track_disabled            = null === $track_nonce_action || $repository_blocked;
		$policy_disabled           = $status_available && 'disabled' === $status->deployment_policy();
		$switch_blocked            = $track_disabled || $updates_forced_off || $policy_disabled || $repository_changed_blocked;
		$has_kept                  = null !== $kept_switch_check;
		$effective_channel         = $this->normalize_release_channel( $selected_channel )
			?? ( $has_kept ? $kept_switch_check['channel'] : 'stable' );
		$preflight_nonces          = array(
			'stable'     => (string) ( $nonce_actions['preflight_stable'] ?? '' ),
			'prerelease' => (string) ( $nonce_actions['preflight_prerelease'] ?? '' ),
		);
		$has_check_nonces          = '' !== $preflight_nonces['stable'] && '' !== $preflight_nonces['prerelease'];
		$preflight_action          = ! $switch_blocked && $has_check_nonces
			? 'ran_booster_release_switch_preflight'
			: null;
		$list_nonces               = array(
			'stable'     => (string) ( $nonce_actions['branch_list_stable'] ?? '' ),
			'prerelease' => (string) ( $nonce_actions['branch_list_prerelease'] ?? '' ),
		);
		$has_release_select        = null !== $preflight_action && '' !== $list_nonces['stable'] && '' !== $list_nonces['prerelease'];
		$track_form_id             = 'ran-booster-release-track-form';
		$branch_view_url           = add_query_arg( array( 'source_view' => 'branch' ), $settings_url );
		$cancel_href               = $branch_view_url . '#ran-booster-advanced-source-settings';
		$cancel_class              = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$tracked_branch            = is_callable( array( $package, 'branch' ) ) && is_string( $package->branch() )
			? trim( $package->branch() )
			: '';
		$deployed_commit           = is_callable( array( $package, 'deployed_commit' ) ) && is_string( $package->deployed_commit() )
			? trim( $package->deployed_commit() )
			: '';

		$package_policy = $status_available
			? $status->deployment_policy()
			: ( is_callable( array( $package, 'deployment_policy' ) ) && is_string( $package->deployment_policy() )
				? $package->deployment_policy()
				: null );
		if ( $has_kept ) {
			$gates        = $kept_switch_check['gates'];
			$is_ready     = $kept_switch_check['is_ready'];
			$summary_text = SwitchToReleasesCheckStore::format_closed_summary( $kept_switch_check );
			$checked_html = $this->checked_time_html( $kept_switch_check['checked_at'] );
			$release_line = SwitchToReleasesCheckStore::format_release_line( $kept_switch_check );
		} else {
			$initial      = PackageStatusProjection::release_readiness(
				'switch_panel',
				'theme' === $package->type() ? 'theme' : 'plugin',
				$eligibility,
				$status,
				null,
				$package_policy,
				null,
				array(
					'repository_blocker'     => $repository_blocker,
					'updates_forced_off'     => $updates_forced_off,
					'manage_credentials_url' => $manage_credentials_url,
					'checked'                => false,
				)
			);
			$gates        = $initial['gates'];
			$is_ready     = false;
			$summary_text = '';
			$checked_html = '';
			$release_line = '';
		}

		$fail_line = '';
		if ( $has_kept && ! $is_ready ) {
			$failed_count = 0;
			foreach ( $gates as $gate ) {
				if ( in_array( $gate['state'], array( 'is-error', 'is-warning' ), true ) ) {
					++$failed_count;
				}
			}
			$failed_count = max( 1, $failed_count );
			$fail_line    = 1 === $failed_count
				? __( 'Can\'t switch yet. Fix the failed item, then Recheck.', 'ran-booster' )
				: sprintf(
					/* translators: %d: number of failed release readiness items. */
					_n(
						'Can\'t switch yet. Fix the %d failed item, then Recheck.',
						'Can\'t switch yet. Fix the %d failed items, then Recheck.',
						$failed_count,
						'ran-booster'
					),
					$failed_count
				);
		}

		$showing_confirm     = null !== $switch_confirmation && null !== $track_nonce_action && ! $switch_blocked;
		$panel_open          = ! $repository_changed_blocked && ( $switch_releases_open || $showing_confirm || '' !== $operation_notice_html );
		$use_releases_locked = $switch_blocked || ( $has_kept && ! $is_ready );
		$use_releases_reason = match ( true ) {
			$repository_changed_blocked => __( 'The repository changed identity.', 'ran-booster' ),
			$updates_forced_off         => __( 'Updates are turned off by this site\'s configuration, so this package can\'t switch to releases.', 'ran-booster' ),
			$policy_disabled            => __( 'Updates are disabled for this package. Set Updates to Manual to switch.', 'ran-booster' ),
			default                     => __( 'Available once the readiness checks pass.', 'ran-booster' ),
		};
		$switch_blocked_notice_html = match ( true ) {
			$repository_changed_blocked => '',
			$updates_forced_off         => esc_html__( 'Updates are turned off by this site\'s configuration, so this package can\'t switch to releases.', 'ran-booster' ),
			$policy_disabled            => $this->policy_disabled_notice_html(),
			default                     => '',
		};
		$reason_id       = 'ran-booster-release-use-releases-reason';
		$describedby_id  = $repository_changed_blocked ? $resolved_changed_notice_id : $reason_id;
		$toggle_disabled = $track_disabled || $repository_changed_blocked;
		$recheck_enabled = $status_available && $has_check_nonces && ! $repository_changed_blocked;
		$recheck_nonce   = $preflight_nonces[ $effective_channel ] ?? '';
		$gate_notice     = $repository_conflict_code
			? __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' )
			: ( $repository_source_blocked
				? __( 'Booster could not safely read this package\'s repository storage. Check package storage and retry.', 'ran-booster' )
				: ( ! $status_available
					? __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' )
					: ( $eligibility->eligible() && null === $track_nonce_action
						? __( 'Published releases cannot be selected because source transition controls are temporarily unavailable.', 'ran-booster' )
						: '' ) ) );
		?>
		<div
			data-ran-booster-ui-disclosure="package-switch-to-releases"
			data-ran-booster-ui-disclosure-density="compact"
			<?php if ( $repository_changed_blocked ) { ?>
				data-ran-booster-disclosure-disabled="true"
				data-ran-booster-disclosure-describedby="<?php echo esc_attr( $resolved_changed_notice_id ); ?>"
			<?php } ?>
		>
			<details
				id="ran-booster-switch-to-releases"
				class="ran-booster-settings-disclosure ran-booster-switch-disclosure ran-booster-switch-releases-disclosure ran-booster-disclosure"
				data-ran-booster-ui-disclosure-fallback
				data-ran-booster-package-disclosure
				<?php echo $panel_open ? ' open' : ''; ?>
			>
				<summary<?php echo $repository_changed_blocked ? ' aria-disabled="true" aria-describedby="' . esc_attr( $resolved_changed_notice_id ) . '"' : ''; ?>>
					<h3 id="ran-booster-switch-to-releases-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php esc_html_e( 'Switch to releases', 'ran-booster' ); ?></h3>
					<small
						id="ran-booster-switch-to-releases-status"
						class="ran-booster-advanced-source-summary ran-booster-switch-releases-meta"
						data-ran-booster-ui-disclosure-meta
						data-ran-booster-switch-releases-meta
						<?php echo '' === $summary_text ? ' hidden' : ''; ?>
					><?php echo esc_html( $summary_text ); ?></small>
				</summary>
				<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body ran-booster-switch-disclosure__body">
					<div
						class="ran-booster-switch-to-releases"
						data-ran-booster-switch-to-releases-panel
						data-ran-booster-switch-releases-has-kept="<?php echo $has_kept ? '1' : '0'; ?>"
						data-ran-booster-switch-base-blocked="<?php echo $switch_blocked ? '1' : '0'; ?>"
						data-ran-booster-switch-type="<?php echo esc_attr( $package->type() ); ?>"
						data-ran-booster-switch-identifier="<?php echo esc_attr( $package->identifier() ); ?>"
						data-ran-booster-switch-revision="<?php echo esc_attr( (string) $package->source_revision() ); ?>"
						<?php if ( '' !== $tracked_branch ) { ?>
							data-ran-booster-switch-branch="<?php echo esc_attr( $tracked_branch ); ?>"
						<?php } ?>
						<?php if ( '' !== $deployed_commit ) { ?>
							data-ran-booster-switch-commit="<?php echo esc_attr( $deployed_commit ); ?>"
						<?php } ?>
						<?php if ( $recheck_enabled ) { ?>
							data-ran-booster-switch-check-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
							data-ran-booster-switch-check-action="ran_booster_release_switch_check"
							data-ran-booster-switch-check-nonces="<?php echo esc_attr( (string) wp_json_encode( $preflight_nonces ) ); ?>"
						<?php } ?>
					>
						<div class="ran-booster-switch-releases-step ran-booster-switch-releases-step--check" data-ran-booster-switch-releases-step="check"<?php echo $showing_confirm ? ' hidden' : ''; ?>>
							<?php if ( '' !== $operation_notice_html || '' !== $gate_notice ) { ?>
								<div class="ran-booster-release-notices" data-ran-booster-release-notices>
									<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured trusted admin operation notice. ?>
									<?php echo $operation_notice_html; ?>
									<?php $this->render_gate_notice( $gate_notice, $repository_conflict_code, $repository_conflict ); ?>
								</div>
							<?php } ?>
							<?php $this->render_warning_notice_html( $switch_blocked_notice_html ); ?>
							<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-switch-check-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" hidden><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-switch-check-notice-message></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
							<ul class="ran-booster-readiness-list" data-ran-booster-switch-readiness-list>
								<?php foreach ( $gates as $gate ) { ?>
									<li class="ran-booster-readiness-item <?php echo esc_attr( $gate['state'] ); ?>" data-ran-booster-readiness-gate="<?php echo esc_attr( $gate['key'] ); ?>">
										<?php \RAN\Admin\Component\NoticeIcon::print_state( $gate['state'] ); ?>
										<strong><?php echo esc_html( $gate['label'] ); ?></strong>
										<?php
										echo '<span>' . esc_html( $gate['message'] );
										if ( null !== $gate['fix_url'] && null !== $gate['fix_label'] && '' !== $gate['fix_url'] && '' !== $gate['fix_label'] ) {
											echo ' <a href="' . esc_url( $gate['fix_url'] ) . '">' . esc_html( $gate['fix_label'] ) . '</a>';
										}
										echo '</span>';
										?>
									</li>
								<?php } ?>
							</ul>
							<?php if ( $status_available && ! $eligibility->eligible() && $this->requires_update_uri_remediation( $eligibility ) ) { ?>
								<?php $this->render_update_uri_remediation( $package->type(), $expected_update_uri ); ?>
							<?php } ?>
							<?php $this->render_release_track_settings( 'branch', $toggle_disabled, $effective_channel, $package, $track_nonce_action, $track_form_id, $preflight_action, $preflight_nonces, $status, array() ); ?>
							<?php if ( $has_release_select ) { ?>
								<div class="ran-booster-release-picker-field ran-booster-switch-release-field hide-if-no-js" data-ran-booster-switch-release-field data-ran-booster-switch-list-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-ran-booster-switch-list-nonces="<?php echo esc_attr( (string) wp_json_encode( $list_nonces ) ); ?>" hidden>
									<label for="ran-booster-switch-release-select"><?php esc_html_e( 'Release', 'ran-booster' ); ?></label>
									<div class="ran-booster-release-picker-field__row">
										<select id="ran-booster-switch-release-select" aria-describedby="ran-booster-switch-release-message" data-ran-booster-switch-release-select disabled></select>
									</div>
									<p id="ran-booster-switch-release-message" class="description" aria-live="polite" data-ran-booster-switch-release-message hidden></p>
								</div>
							<?php } ?>
							<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" role="alert" data-ran-booster-switch-fail-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"<?php echo '' === $fail_line ? ' hidden' : ''; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-switch-fail-notice-message><?php echo esc_html( $fail_line ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
							<div class="ran-booster-readiness-actions ran-booster-switch-releases__check-row">
								<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-switch-check-form" data-ran-booster-switch-check-form>
									<?php if ( $recheck_enabled ) { ?>
										<?php $this->admin_post_fields( 'switch_check', $package, $recheck_nonce ); ?>
										<input type="hidden" name="release_channel" value="<?php echo esc_attr( $effective_channel ); ?>" data-ran-booster-switch-check-channel>
									<?php } ?>
									<button
										type="submit"
										class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"
										data-ran-booster-switch-recheck
										data-ran-booster-busy-label="<?php echo esc_attr( __( 'Checking…', 'ran-booster' ) ); ?>"
										data-ran-booster-busy-message="<?php echo esc_attr( __( 'Checking published releases and readiness. This can take a few seconds.', 'ran-booster' ) ); ?>"
										<?php disabled( ! $recheck_enabled ); ?>
										aria-disabled="<?php echo $recheck_enabled ? 'false' : 'true'; ?>"
									><?php echo $has_kept ? esc_html__( 'Recheck', 'ran-booster' ) : esc_html__( 'Check', 'ran-booster' ); ?></button>
									<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
								</form>
								<span class="ran-booster-readiness-actions__meta" data-ran-booster-switch-checked-release<?php echo '' === $release_line ? ' hidden' : ''; ?>><?php echo esc_html( $release_line ); ?></span>
								<span class="ran-booster-readiness-actions__meta" data-ran-booster-switch-checked-time<?php echo '' === $checked_html ? ' hidden' : ''; ?>><?php echo $checked_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Check timestamp is escaped above. ?></span>
								<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-switch-check-status></span>
							</div>
							<div class="ran-booster-switch-panel__footer">
								<span class="ran-booster-reason-tooltip"<?php echo $use_releases_locked ? ' data-ran-booster-reason-tooltip' : ''; ?>>
									<button
										type="submit"
										class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"
										data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>"
										data-ran-booster-busy-message="<?php echo esc_attr( __( 'Switching to published releases. This can take a few seconds.', 'ran-booster' ) ); ?>"
										form="<?php echo esc_attr( $track_form_id ); ?>" data-ran-booster-use-releases data-ran-booster-use-releases-ready="<?php echo $use_releases_locked ? 'false' : 'true'; ?>"<?php echo $repository_changed_blocked ? ' disabled="disabled" data-ran-booster-repository-changed="1"' : ''; ?> aria-disabled="<?php echo $use_releases_locked ? 'true' : 'false'; ?>"<?php echo $use_releases_locked ? ' aria-describedby="' . esc_attr( $describedby_id ) . '"' : ''; ?>><?php esc_html_e( 'Use releases', 'ran-booster' ); ?></button>
									<span id="<?php echo esc_attr( $reason_id ); ?>" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-use-releases-reason hidden><?php echo esc_html( $use_releases_reason ); ?></span>
								</span>
								<a href="<?php echo esc_url( $cancel_href ); ?>" class="<?php echo esc_attr( $cancel_class ); ?>" data-ran-booster-switch-releases-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
								<span class="ran-booster-switch-panel__footer-end">
									<?php TagReleaseWorkflowSnippet::render_trigger_button( $package, $status, 'switch_panel' ); ?>
								</span>
							</div>
							<?php TagReleaseWorkflowSnippet::render_dialog_source( $package, $status ); ?>
						</div>
						<div class="ran-booster-switch-releases-step ran-booster-switch-releases-step--confirm" data-ran-booster-switch-releases-step="confirm"<?php echo $showing_confirm ? '' : ' hidden'; ?>>
							<?php if ( $showing_confirm && null !== $switch_confirmation && null !== $track_nonce_action ) { ?>
								<?php $this->render_switch_confirmation( $package, $status, $switch_confirmation, $track_nonce_action, $branch_view_url ); ?>
							<?php } ?>
						</div>
					</div>
				</div>
			</details>
		</div>
		<?php
	}

	private function checked_time_html( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return '';
		}
		$time_html = \RAN\Admin\PackageStatusProjection::site_time_html(
			$timestamp,
			'',
			static fn ( string $format, int $time ): string|false => wp_date( $format, $time ),
			static fn ( string $option ): mixed => get_option( $option )
		);

		return '' !== $time_html
			/* translators: %s is the date and time of the last check. */
			? sprintf( esc_html__( 'Checked %s', 'ran-booster' ), $time_html )
			: '';
	}

	private function policy_disabled_notice_html(): string {
		return sprintf(
			/* translators: 1: opening link tag to the Updates setting, 2: closing link tag. */
			esc_html__( 'Updates are disabled for this package. Set %1$sUpdates%2$s to Manual to switch.', 'ran-booster' ),
			'<a href="#ran-booster-deployment-policy">',
			'</a>'
		);
	}

	private function render_warning_notice_html( string $message_html ): void {
		if ( '' === $message_html ) {
			return;
		}
		?>
		<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php echo wp_kses( $message_html, array( 'a' => array( 'href' => true ) ) ); ?></p>
			</div>
			<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
		</div>
		<?php
	}

	/**
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 */
	private function render_gate_notice( string $gate_notice, bool $repository_conflict_code, array $repository_conflict ): void {
		if ( '' === $gate_notice ) {
			return;
		}
		$has_conflicts = $repository_conflict_code && array() !== $repository_conflict;
		?>
		<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-release-gate-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
		<?php if ( $has_conflicts ) { ?>
			<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php esc_html_e( 'Conflicting packages', 'ran-booster' ); ?></div>
		<?php } ?>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $gate_notice ); ?></p>
		<?php if ( $has_conflicts ) { ?>
			<ul class="ul-disc">
			<?php foreach ( $repository_conflict as $other ) { ?>
				<li><a href="<?php echo esc_url( (string) ( $other['url'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $other['name'] ?? '' ) ); ?></a>
				<?php
				if ( empty( $other['view_all'] ) ) {
					?>
					(<?php echo esc_html( (string) ( $other['type'] ?? '' ) ); ?>)<?php } ?></li>
			<?php } ?></ul>
		<?php } ?></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
		<?php
	}

	/**
	 * Inline fallback confirmation step when the switch runs without JavaScript.
	 *
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}} $confirmation
	 */
	private function render_switch_confirmation(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status,
		array $confirmation,
		string $nonce_action,
		string $cancel_url
	): void {
		$installed       = $this->bounded_string( $confirmation['installed_version'], 64 );
		$release         = $this->bounded_string( $confirmation['release_version'], 64 );
		$bare_release    = ltrim( $release, 'vV' );
		$bare_second     = is_array( $confirmation['matching_release'] ?? null )
			? ltrim( $this->bounded_string( $confirmation['matching_release']['release_version'], 64 ), 'vV' )
			: '';
		$version_display = '' !== $bare_release && '' !== $bare_second
			? sprintf(
				/* translators: 1: latest release version without leading v, 2: alternative release version without leading v. */
				__( '%1$s or v%2$s', 'ran-booster' ),
				$bare_release,
				$bare_second
			)
			: $bare_release;
		$relationship = $confirmation['relationship'];
		$branch       = is_callable( array( $package, 'branch' ) ) && is_string( $package->branch() )
			? trim( $package->branch() )
			: '';
		$commit       = is_callable( array( $package, 'deployed_commit' ) ) && is_string( $package->deployed_commit() )
			? trim( $package->deployed_commit() )
			: '';
		$version_line = '' !== $installed && '' !== $release
			/* translators: 1: currently installed version, 2: published release version to install. */
			? sprintf( __( 'Installed: %1$s. Latest eligible release: %2$s.', 'ran-booster' ), $installed, $release )
			: ( '' !== $release
				/* translators: %s: published release version to install. */
				? sprintf( __( 'Latest eligible release: %s.', 'ran-booster' ), $release )
				: '' );
		$what_changes = array();
		if ( '' !== $version_display ) {
			if ( '' !== $branch ) {
				$what_changes[] = '' !== $commit
					? sprintf(
						/* translators: 1: tracked branch name, 2: short deployed commit hash, 3: release version without leading v. */
						__( '%1$s @ %2$s → v%3$s (built ZIP)', 'ran-booster' ),
						$branch,
						$commit,
						$version_display
					)
					: sprintf(
						/* translators: 1: tracked branch name, 2: release version without leading v. */
						__( '%1$s → v%2$s (built ZIP)', 'ran-booster' ),
						$branch,
						$version_display
					);
			} else {
				$what_changes[] = '' !== $commit
					? sprintf(
						/* translators: 1: short deployed commit hash, 2: release version without leading v. */
						__( 'Tracked branch @ %1$s → v%2$s (built ZIP)', 'ran-booster' ),
						$commit,
						$version_display
					)
					: sprintf(
						/* translators: %s: release version without leading v. */
						__( 'Tracked branch → v%s (built ZIP)', 'ran-booster' ),
						$version_display
					);
			}
		}
		$what_changes[] = '' !== $branch
			? sprintf(
				/* translators: %s: tracked branch name. */
				__( 'Pushes to %s are ignored on this site.', 'ran-booster' ),
				$branch
			)
			: __( 'Pushes to the tracked branch are ignored on this site.', 'ran-booster' );
		$choices = array( $confirmation );
		if ( ! empty( $confirmation['matching_release'] ) && is_array( $confirmation['matching_release'] ) ) {
			$choices[] = $confirmation['matching_release'];
		}
		$forms = array();
		foreach ( $choices as $index => $choice ) {
			$choice_relationship = $choice['relationship'];
			$choice_version      = $this->bounded_string( $choice['release_version'], 64 );
			if ( 'same' === $choice_relationship ) {
				/* translators: %s: release version to install. */
				$label = __( 'Install the %s release', 'ran-booster' );
			} elseif ( 'newer' === $choice_relationship ) {
				/* translators: %s: release version to install. */
				$label = __( 'Upgrade to %s (latest)', 'ran-booster' );
			} elseif ( 0 === $index ) {
				/* translators: %s: release version to install. */
				$label = __( 'Install %s (latest)', 'ran-booster' );
			} else {
				/* translators: %s: release version to install. */
				$label = _x( 'Install %s', 'release version', 'ran-booster' );
			}
			$target_note = 0 !== $index ? $this->switch_relationship_note( $choice_relationship, false ) : '';
			$hidden      = array(
				'release_channel'       => $confirmation['channel'],
				'confirm_switch'        => '1',
				'switch_release_choice' => 'same' === $choice_relationship
					? 'installed'
					: ( 0 !== $index && 'older' === $choice_relationship ? 'older' : 'latest' ),
			);
			if ( ! empty( $choice['confirmed_installed_version'] ) ) {
				$hidden['confirmed_installed_version'] = $choice['confirmed_installed_version'];
			}
			$forms[] = array(
				'nonce'          => $nonce_action,
				'primary'        => 0 === $index,
				'hidden'         => $hidden + array(
					'artifact_identity'          => $choice['artifact_identity'],
					'artifact_sha256'            => $choice['artifact_sha256'],
					'confirmed_release_identity' => $choice['release_identity'],
					'confirmed_release_tag'      => $choice['release_tag'],
					'confirmed_release_version'  => $choice['release_version'],
					'confirmed_release_nonce'    => $choice['confirmed_release_nonce'],
					'confirmed_release_older'    => 'older' === $choice_relationship ? '1' : '0',
				),
				'older_checkbox' => 'older' === $choice_relationship ? 'confirm_older_release' : '',
				'target_note'    => $target_note,
				'label'          => sprintf( $label, $choice_version ),
			);
		}
		$fallback_message = trim( $confirmation['fallback_message'] );
		$notice_parts     = array_filter(
			array(
				$fallback_message,
				$this->switch_relationship_note( $relationship, false ),
			)
		);
		$notice_intent    = 'older' === $relationship || '' !== $fallback_message ? 'warning' : 'info';
		$this->render_source_switch_confirmation(
			$package,
			$status,
			'enable',
			$cancel_url,
			array(
				'heading_id'    => 'ran-booster-switch-confirmation-heading',
				'heading'       => __( 'Switch to releases?', 'ran-booster' ),
				'version_line'  => $version_line,
				'what_changes'  => $what_changes,
				'notice'        => implode( ' ', $notice_parts ),
				'notice_intent' => $notice_intent,
				'busy_message'  => __( 'Switching to published releases. This can take a few seconds.', 'ran-booster' ),
			),
			$forms
		);
	}

	/**
	 * Inline fallback confirmation region for a Branch->Releases switch without JavaScript.
	 *
	 * @param array{heading_id:string,heading:string,version_line:string,what_changes:list<string>,notice:string,notice_intent:'info'|'warning',busy_message:string} $copy
	 * @param list<array{nonce:string,primary:bool,hidden:array<string,string>,older_checkbox:string,target_note?:string,label:string}> $forms
	 */
	private function render_source_switch_confirmation( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status, string $operation, string $cancel_url, array $copy, array $forms ): void {
		$outline_link_class   = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$outline_button_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' );
		$primary_button_class = \RAN\Admin\Component\ButtonClasses::primary();
		$footer_forms         = array();
		$target_forms         = array();
		foreach ( $forms as $form ) {
			if ( '' !== ( $form['target_note'] ?? '' ) ) {
				$target_forms[] = $form;
			} else {
				$footer_forms[] = $form;
			}
		}
		?>
		<div class="ran-booster-switch-confirmation" data-ran-booster-switch-confirmation role="region" aria-labelledby="<?php echo esc_attr( $copy['heading_id'] ); ?>">
			<div class="ran-booster-switch-confirmation__summary">
				<div class="ran-booster-switch-confirmation__overview">
					<h4 id="<?php echo esc_attr( $copy['heading_id'] ); ?>" class="ran-booster-switch-confirmation__title"><?php echo esc_html( $copy['heading'] ); ?></h4>
					<p class="ran-booster-switch-confirmation__versions"><?php echo esc_html( $copy['version_line'] ); ?></p>
				</div>
				<?php if ( array() !== $copy['what_changes'] ) { ?>
					<div class="ran-booster-switch-confirmation__changes">
						<h5><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h5>
						<ul>
							<?php foreach ( $copy['what_changes'] as $change_line ) { ?>
								<li><?php echo esc_html( $change_line ); ?></li>
							<?php } ?>
						</ul>
					</div>
				<?php } ?>
			</div>
			<?php $this->render_switch_notice( $copy['notice'], $copy['notice_intent'] ); ?>
			<?php foreach ( $footer_forms as $index => $form ) { ?>
				<?php $this->render_switch_consent( $form['older_checkbox'], false, 'ran-booster-switch-confirmation-form-' . $index ); ?>
			<?php } ?>
			<div class="ran-booster-switch-panel__footer">
				<?php foreach ( $footer_forms as $index => $form ) { ?>
					<?php $this->render_switch_confirmation_form( $package, $operation, $form, $form['primary'] ? $primary_button_class : $outline_button_class, $copy['busy_message'], 'ran-booster-switch-confirmation-form-' . $index ); ?>
				<?php } ?>
				<a href="<?php echo esc_url( $cancel_url . '#ran-booster-advanced-source-settings' ); ?>" class="<?php echo esc_attr( $outline_link_class ); ?>" data-ran-booster-switch-releases-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
				<span class="ran-booster-switch-panel__footer-end">
					<?php TagReleaseWorkflowSnippet::render_trigger_button( $package, $status, 'switch_panel' ); ?>
				</span>
			</div>
			<?php foreach ( $target_forms as $form ) { ?>
				<div class="ran-booster-switch-confirmation__older-target" data-ran-booster-switch-older-target>
					<?php $this->render_switch_confirmation_form( $package, $operation, $form, $outline_button_class, $copy['busy_message'], '' ); ?>
				</div>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * The single switch notice: info for non-destructive notes, warning for downgrades or fallbacks.
	 *
	 * @param 'info'|'warning' $intent
	 */
	private function render_switch_notice( string $message, string $intent = 'warning' ): void {
		if ( '' === $message ) {
			return;
		}
		$safe_intent = 'info' === $intent ? 'info' : 'warning';
		?>
		<div class="notice notice-<?php echo esc_attr( $safe_intent ); ?> inline ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $safe_intent ); ?> ran-booster-switch-confirmation__note" data-ran-booster-switch-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $safe_intent ); ?>"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $message ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( $safe_intent ); ?></div>
		<?php
	}

	/**
	 * The checkbox every source switch needs before its button installs anything. A downgrade
	 * names the signed older-consent field the server enforces; any other switch is gated here only.
	 */
	private function render_switch_consent( string $older_field, bool $branch, string $form_id = '' ): void {
		if ( '' !== $older_field ) {
			$label = $branch
				? __( 'I understand this will immediately replace the installed files with older branch code, Updates will be set to Manual, and the database won\'t be rolled back.', 'ran-booster' )
				: __( 'I understand this will immediately replace the installed files with the older release, Updates will be set to Manual, and the database won\'t be rolled back.', 'ran-booster' );
		} else {
			$label = $branch
				? __( 'I understand this will immediately replace the installed files with incoming branch code. Updates will be set to Manual.', 'ran-booster' )
				: __( 'I understand this will immediately replace the installed files with the release build. Updates will be set to Manual.', 'ran-booster' );
		}
		?>
		<label class="ran-booster-switch-confirmation__consent">
			<input type="checkbox"<?php echo '' !== $older_field ? ' name="' . esc_attr( $older_field ) . '" value="1"' : ''; ?><?php echo '' !== $form_id ? ' form="' . esc_attr( $form_id ) . '"' : ''; ?> required data-ran-booster-switch-consent>
			<span><?php echo esc_html( $label ); ?></span>
		</label>
		<?php
	}

	/**
	 * The sentence a same or older target adds to the switch notice; a newer target adds none.
	 */
	private function switch_relationship_note( string $relationship, bool $branch ): string {
		return match ( $relationship ) {
			'same'  => $branch
				? ''
				: __( 'Same version: this replaces the installed files with the release.', 'ran-booster' ),
			'older' => $branch
				? __( 'This branch version is older than what\'s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' )
				: __( 'This release is older than what\'s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' ),
			default => '',
		};
	}

	/**
	 * @param array{nonce:string,primary:bool,hidden:array<string,string>,older_checkbox:string,target_note?:string,label:string} $form
	 */
	private function render_switch_confirmation_form( PackageDisplayProjection $package, string $operation, array $form, string $button_class, string $busy_message, string $form_id ): void {
		$target_note   = (string) ( $form['target_note'] ?? '' );
		$target_intent = '' !== $form['older_checkbox'] ? 'warning' : 'info';
		?>
		<form<?php echo '' !== $form_id ? ' id="' . esc_attr( $form_id ) . '"' : ''; ?> action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-switch-confirmation__form" data-ran-booster-source-transition data-ran-booster-package-mutation>
			<?php $this->admin_post_fields( $operation, $package, $form['nonce'] ); ?>
			<?php foreach ( $form['hidden'] as $name => $value ) { ?>
				<?php $escaped_hidden_value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo $escaped_hidden_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like release, tag, or artifact identities survive browser attribute round-trip. ?>">
			<?php } ?>
			<?php if ( '' !== $target_note ) { ?>
				<div class="notice notice-<?php echo esc_attr( $target_intent ); ?> inline ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $target_intent ); ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $target_intent ); ?>"><div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php echo esc_html( $form['label'] ); ?></div><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $target_note ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( $target_intent ); ?></div>
				<?php $this->render_switch_consent( $form['older_checkbox'], false ); ?>
				<div class="ran-booster-switch-confirmation__older-actions">
			<?php } ?>
			<button type="submit" class="<?php echo esc_attr( $button_class ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( $busy_message ); ?>"><?php echo esc_html( $form['label'] ); ?></button>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			<?php if ( '' !== $target_note ) { ?>
				</div>
			<?php } ?>
		</form>
		<?php
	}

	/** @param array<string,string> $nonce_actions */
	private function render_managed_candidate_browser( ?ReleaseTrackingStatus $status, array $nonce_actions, bool $enabled, ?string $branch_channel = null, string $display_name = '', bool $has_noscript_browse = false, string $release_view_url = '' ): void {
		$list_nonce      = $enabled ? ( $nonce_actions['list_candidates'] ?? '' ) : '';
		$inspect_nonce   = $enabled ? ( $nonce_actions['inspect_candidate'] ?? '' ) : '';
		$screen_is_theme = null !== $status && 'theme' === $status->type();
		$is_multisite    = is_multisite();
		$screen_file     = $screen_is_theme ? 'themes.php' : 'plugins.php';
		$screen_cap      = $screen_is_theme ? ( $is_multisite ? 'manage_network_themes' : 'switch_themes' ) : ( $is_multisite ? 'manage_network_plugins' : 'activate_plugins' );
		$screen_url      = null === $status || ! current_user_can( $screen_cap ) ? '' : ( $is_multisite ? network_admin_url( $screen_file ) : admin_url( $screen_file ) );
		$search_term     = trim( $display_name );
		if ( '' !== $screen_url && '' !== $search_term ) {
			$search_key = $screen_is_theme && ! $is_multisite ? 'search' : 's';
			$screen_url = add_query_arg( $search_key, rawurlencode( $search_term ), $screen_url );
		}
		?>
		<div
			class="ran-booster-managed-release-browser<?php echo null !== $branch_channel ? ' hide-if-no-js' : ''; ?><?php echo $enabled ? '' : ' is-disabled'; ?>"
			data-ran-booster-managed-release-browser
			data-ran-booster-managed-release-browser-disabled="<?php echo $enabled ? 'false' : 'true'; ?>"
			<?php if ( $enabled && null !== $status ) { ?>
			data-ran-booster-managed-release-type="<?php echo esc_attr( $status->type() ); ?>"
			data-ran-booster-managed-release-identifier="<?php echo esc_attr( $status->identifier() ); ?>"
			data-ran-booster-managed-release-revision="<?php echo esc_attr( (string) $status->source_revision() ); ?>"
			data-ran-booster-managed-release-channel="<?php echo esc_attr( $branch_channel ?? $status->channel() ); ?>"
			data-ran-booster-managed-release-list-nonce="<?php echo esc_attr( null !== $branch_channel ? $nonce_actions[ 'branch_list_' . $branch_channel ] : $list_nonce ); ?>"
				<?php if ( null !== $branch_channel ) { ?>
				data-ran-booster-branch-stable="<?php echo esc_attr( $nonce_actions['branch_list_stable'] ); ?>"
				data-ran-booster-branch-preview="<?php echo esc_attr( $nonce_actions['branch_list_prerelease'] ); ?>"
				<?php } else { ?>
				data-ran-booster-managed-release-post-url="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				data-ran-booster-managed-release-older="<?php echo 'manual' === $status->deployment_policy() ? 'true' : 'false'; ?>"
				data-ran-booster-managed-release-inspect-nonce="<?php echo esc_attr( $inspect_nonce ); ?>"
				<?php } ?>
			data-ran-booster-managed-release-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-ran-booster-managed-release-wordpress-url="<?php echo esc_url( $screen_url ); ?>"
			<?php } ?>
		>
			<div class="ran-booster-managed-release-browser__header">
				<h4><?php echo null !== $branch_channel ? esc_html__( 'Releases on the selected track', 'ran-booster' ) : esc_html__( 'Releases on the saved track', 'ran-booster' ); ?></h4>
			</div>
			<div class="notice notice-warning inline ran-booster-managed-release-browser__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-managed-release-error hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p data-ran-booster-managed-release-error-message></p>
			</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
			<div class="ran-booster-release-candidates ran-booster-release-candidates--pending hide-if-no-js" aria-hidden="true" data-ran-booster-managed-release-placeholder>
				<p class="ran-booster-release-candidates__heading"><?php esc_html_e( 'Available published releases', 'ran-booster' ); ?></p>
				<label class="ran-booster-release-candidate ran-booster-release-candidate--placeholder">
					<input type="radio" disabled tabindex="-1">
					<span class="ran-booster-release-candidate__skeleton"></span>
				</label>
				<label class="ran-booster-release-candidate ran-booster-release-candidate--placeholder">
					<input type="radio" disabled tabindex="-1">
					<span class="ran-booster-release-candidate__skeleton"></span>
				</label>
				<p class="ran-booster-release-candidates__note"><?php echo null !== $branch_channel || $enabled ? esc_html__( 'Checking published releases…', 'ran-booster' ) : esc_html__( 'Published release browsing is currently unavailable.', 'ran-booster' ); ?></p>
			</div>
			<?php if ( null === $branch_channel && ! $has_noscript_browse ) { ?>
				<noscript>
					<?php if ( $enabled && null !== $status && '' !== $list_nonce && '' !== $release_view_url && in_array( $status->channel(), array( 'stable', 'prerelease' ), true ) ) { ?>
						<?php
						$list_base_url = strtok( $release_view_url, '#' );
						$list_url      = add_query_arg(
							array(
								'ran_booster_release_list' => rawurlencode( $status->channel() ),
								'_ran_booster_release_list_nonce' => array(
									$status->channel() => rawurlencode( $list_nonce ),
								),
							),
							is_string( $list_base_url ) ? $list_base_url : $release_view_url
						) . '#ran-booster-release-track-settings';
						?>
						<p class="ran-booster-release-candidates__actions">
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $list_url ); ?>" data-ran-booster-managed-release-no-js-list><?php esc_html_e( 'List published releases', 'ran-booster' ); ?></a>
						</p>
					<?php } ?>
					<p class="ran-booster-release-candidates__note" data-ran-booster-managed-release-no-js-note><?php esc_html_e( 'Enable JavaScript to browse and review individual published releases here, or use Check now above.', 'ran-booster' ); ?></p>
				</noscript>
			<?php } ?>
			<fieldset class="ran-booster-release-candidates" data-ran-booster-managed-release-candidates hidden>
				<legend class="screen-reader-text"><?php esc_html_e( 'Available published releases', 'ran-booster' ); ?></legend>
				<div data-ran-booster-managed-release-candidate-list></div>
			</fieldset>
			<?php if ( $enabled && null === $branch_channel ) { ?>
				<div hidden data-ran-booster-managed-release-chosen></div>
			<?php } ?>
			<div class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-managed-release-status>
				<h4 data-ran-booster-managed-release-heading><?php esc_html_e( 'Published releases', 'ran-booster' ); ?></h4>
				<p data-ran-booster-managed-release-message></p>
			</div>
			<div class="description" data-ran-booster-release-observations role="status" aria-live="polite" hidden></div>
		</div>
		<?php
	}

	/**
	 * Renders the Update source footer actions for a Releases package:
	 * Review <version> (plus Update to %s while a native offer is active) on the left,
	 * and Open WordPress updates on the right (#894, #1428).
	 */
	public function render_update_source_actions(
		?ReleaseTrackingStatus $status,
		bool $updates_forced_off = false,
		bool $review_available = false,
		string $type = 'plugin',
		bool $repository_changed_blocked = false,
		string $repository_changed_notice_id = '',
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): void {
		$effective_type     = null !== $status ? $status->type() : $type;
		$repository_blocker = null !== $status ? ReleaseTrackingOperations::repository_blocker( $status ) : '';
		$hard_blocked       = $repository_changed_blocked || $working_copy_blocked;
		$review_reason      = match ( true ) {
			$repository_changed_blocked => __( 'The repository changed identity.', 'ran-booster' ),
			$working_copy_blocked       => PackagePagePresenter::working_copy_disabled_reason(),
			'' !== $repository_blocker  => __( 'Resolve the repository notice above before reviewing a release.', 'ran-booster' ),
			! $review_available         => __( 'Release review is unavailable until release status and controls are ready.', 'ran-booster' ),
			default                     => __( 'Select a release from the list above to review it. Requires JavaScript.', 'ran-booster' ),
		};
		$review_describedby = match ( true ) {
			$repository_changed_blocked && '' !== $repository_changed_notice_id => $repository_changed_notice_id,
			$working_copy_blocked && '' !== $working_copy_notice_id             => $working_copy_notice_id,
			default                                                             => 'ran-booster-managed-release-review-reason',
		};
		$updates_cap = 'theme' === $effective_type ? 'update_themes' : 'update_plugins';
		$updates_url = current_user_can( $updates_cap )
			? ( is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ) )
			: '';
		?>
		<div class="ran-booster-update-source__footer-start">
			<span class="ran-booster-reason-tooltip" data-ran-booster-reason-tooltip>
				<button
					type="button"
					class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"
					<?php echo $hard_blocked ? 'disabled="disabled"' : ''; ?>
					<?php echo $repository_changed_blocked ? 'data-ran-booster-repository-changed="1"' : ''; ?>
					<?php echo $working_copy_blocked ? 'data-ran-booster-working-copy="1"' : ''; ?>
					aria-disabled="true"
					aria-describedby="<?php echo esc_attr( $review_describedby ); ?>"
					title="<?php echo esc_attr( $review_reason ); ?>"
					data-ran-booster-managed-release-review
					data-ran-booster-review-available="<?php echo $review_available && ! $hard_blocked ? '1' : '0'; ?>"
				><?php esc_html_e( 'Review release', 'ran-booster' ); ?></button>
				<span id="ran-booster-managed-release-review-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-managed-release-review-reason hidden><?php echo esc_html( $review_reason ); ?></span>
			</span>
			<?php $this->render_native_update_action( $updates_forced_off ? null : $status, $repository_changed_blocked, $repository_changed_notice_id, $working_copy_blocked, $working_copy_notice_id ); ?>
		</div>
		<?php if ( '' !== $updates_url ) { ?>
			<div class="ran-booster-update-source__footer-end">
				<a class="ran-booster-update-source__updates-link" href="<?php echo esc_url( $updates_url ); ?>"><?php esc_html_e( 'Open WordPress updates', 'ran-booster' ); ?></a>
			</div>
		<?php } ?>
		<?php
	}

	/** Renders the current native offer in the Update source footer when WordPress holds an authorized offer. */
	public function render_native_update_action(
		?ReleaseTrackingStatus $status,
		bool $repository_changed_blocked = false,
		string $repository_changed_notice_id = '',
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): void {
		$version = null === $status ? '' : ManagedReleaseBrowserOperations::persisted_offer_version( $status );
		$url     = null !== $status && '' !== $version ? $this->native_update_url( $status ) : '';
		if ( '' === $url ) {
			return;
		}
		/* translators: %s: release version. */
		$label = sprintf( __( 'Update to %s', 'ran-booster' ), $version );
		if ( $repository_changed_blocked || $working_copy_blocked ) {
			$button_class = \RAN\Admin\Component\ButtonClasses::secondary();
			$reason       = $repository_changed_blocked
				? __( 'The repository changed identity.', 'ran-booster' )
				: PackagePagePresenter::working_copy_disabled_reason();
			$describedby  = match ( true ) {
				$repository_changed_blocked && '' !== $repository_changed_notice_id => $repository_changed_notice_id,
				$working_copy_blocked && '' !== $working_copy_notice_id             => $working_copy_notice_id,
				default                                                             => 'ran-booster-managed-release-native-update-reason',
			};
			?>
			<span class="ran-booster-reason-tooltip" data-ran-booster-reason-tooltip>
				<button
					type="button"
					class="<?php echo esc_attr( $button_class . ' ran-booster-managed-release-native-update' ); ?>"
					disabled="disabled"
					aria-disabled="true"
					aria-describedby="<?php echo esc_attr( $describedby ); ?>"
					title="<?php echo esc_attr( $reason ); ?>"
					data-ran-booster-managed-release-native-update
					<?php echo $repository_changed_blocked ? 'data-ran-booster-repository-changed="1"' : ''; ?>
					<?php echo $working_copy_blocked ? 'data-ran-booster-working-copy="1"' : ''; ?>
				><?php echo esc_html( $label ); ?></button>
				<span id="ran-booster-managed-release-native-update-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-managed-release-native-update-reason hidden><?php echo esc_html( $reason ); ?></span>
			</span>
			<?php
			return;
		}
		$class = \RAN\Admin\Component\ButtonClasses::secondary( false, true );
		?>
		<span class="ran-booster-reason-tooltip">
			<a class="<?php echo esc_attr( $class . ' ran-booster-managed-release-native-update' ); ?>" href="<?php echo esc_url( $url ); ?>" data-ran-booster-managed-release-native-update><?php echo esc_html( $label ); ?></a>
			<span id="ran-booster-managed-release-native-update-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-managed-release-native-update-reason hidden></span>
		</span>
		<?php
	}

	public function native_update_url( ReleaseTrackingStatus $status ): string {
		$type       = $status->type();
		$identifier = $status->identifier();
		if ( 'plugin' === $type ) {
			if ( ! current_user_can( 'activate_plugins' ) || ! current_user_can( 'update_plugins' ) ) {
				return '';
			}
			return wp_nonce_url(
				add_query_arg(
					array(
						'action'  => 'update-selected',
						'plugins' => rawurlencode( $identifier ),
					),
					self_admin_url( 'plugins.php' )
				),
				'bulk-plugins'
			);
		}

		if ( 'theme' !== $type || ! current_user_can( 'update_themes' ) ) {
			return '';
		}

		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'upgrade-theme',
					'theme'  => rawurlencode( $identifier ),
				),
				self_admin_url( 'update.php' )
			),
			'upgrade-theme_' . $identifier
		);
	}


	/**
	 * @param array<string,string> $nonce_actions
	 * @param array{providers?:list<string>,list_candidates?:string,inspect?:string,install?:string} $prospective
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}}|null $switch_confirmation
	 * @param list<array{version:string,tag:string,prerelease:bool,version_relationship?:string}> $browse_candidates
	 * @param array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null $last_check The stored release check; false when it cannot be read.
	 * @param ReturnConfirmation|null $return_confirmation
	 * @param array{has_releases?:bool,rate_limited?:bool,failed?:bool,access_reason?:?string,checked_at?:int}|null $recheck_outcome
	 * @param ReturnLookup|null $return_lookup
	 * @param RepositoryState|null $repository_state
	 * @param StoredSwitchCheckRecord|null $kept_switch_check
	 * @param array<string, mixed>|null $return_branch_list
	 */
	public function render_advanced_source_section(
		string $mode,
		string $type,
		string $selected_source,
		?object $package,
		?ReleaseTrackingStatus $status,
		string $page_url,
		string $selected_channel = '',
		array $nonce_actions = array(),
		array $prospective = array(),
		bool $eligibility_recheck = false,
		string $operation_notice_html = '',
		array $repository_conflict = array(),
		bool $updates_forced_off = false,
		?array $switch_confirmation = null,
		string $browse_message = '',
		string $readiness_message = '',
		string $browse_channel = 'stable',
		array $browse_candidates = array(),
		array|false|null $last_check = null,
		bool $return_provider_available = true,
		?array $return_confirmation = null,
		?string $manage_credentials_url = null,
		?array $recheck_outcome = null,
		?bool $release_immutable = null,
		string $return_notice_html = '',
		?array $return_lookup = null,
		string $return_branch_input = '',
		?array $repository_state = null,
		?array $kept_switch_check = null,
		bool $switch_releases_open = false,
		bool $return_branch_list_available = false,
		?array $return_branch_list = null,
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = ''
	): void {
		if ( ! in_array( $mode, array( 'create', 'edit' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}
		if ( 'create' === $mode ) {
			$this->render_prospective_setup( $type, $prospective );
			return;
		}
		if ( null === $package ) {
			return;
		}

		$source = null !== $status
			? $status->source()
			: ( $this->is_projection( $package ) ? $package->source() : $selected_source );

		if ( 'release_asset' === $source && 'release_asset' !== $selected_source ) {
			return;
		}
		if ( 'branch' === $source || 'release_asset' === $source ) {
			$this->render_settings( $package, $status, $page_url, $selected_channel, $nonce_actions, $eligibility_recheck, $operation_notice_html, $repository_conflict, $updates_forced_off, $switch_confirmation, $browse_message, $readiness_message, $browse_channel, $browse_candidates, $last_check, $return_provider_available, $return_confirmation, $manage_credentials_url, $recheck_outcome, $release_immutable, $return_notice_html, $return_lookup, $return_branch_input, $repository_state, $kept_switch_check, $switch_releases_open, $return_branch_list_available, $return_branch_list, $working_copy_blocked, $working_copy_notice_id );
		}
	}

	/**
	 * @param ReturnConfirmation|null   $return_confirmation
	 * @param ReturnLookup|null         $return_lookup
	 * @param array<string, mixed>|null $return_branch_list
	 */
	private function render_return_to_branch(
		PackageDisplayProjection $package,
		?string $nonce_action,
		string $operation_notice_html = '',
		bool $automatic_policy = false,
		bool $updates_forced_off = false,
		bool $policy_disabled = false,
		bool $provider_unavailable = false,
		bool $source_paused = false,
		string $return_preflight_nonce = '',
		?array $return_confirmation = null,
		string $cancel_url = '',
		?array $return_lookup = null,
		string $return_branch_input = '',
		bool $repository_changed_blocked = false,
		string $repository_changed_notice_id = '',
		bool $return_branch_list_available = false,
		?array $return_branch_list = null
	): void {
		$enabled               = null !== $nonce_action && 'release_asset' === $package->source();
		$blocked               = ! $enabled || $updates_forced_off || $policy_disabled || $provider_unavailable || $source_paused || $repository_changed_blocked;
		$ready                 = ! $blocked;
		$has_preflight         = $ready && '' !== $return_preflight_nonce;
		$retained_branch       = is_callable( array( $package, 'branch' ) ) && is_string( $package->branch() )
			? trim( (string) $package->branch() )
			: '';
		$retained_subdirectory = is_callable( array( $package, 'subdirectory' ) ) && is_string( $package->subdirectory() )
			? trim( (string) $package->subdirectory() )
			: '';
		$branch_value          = '' !== trim( $return_branch_input )
			? trim( $return_branch_input )
			: ( null !== $return_lookup && '' !== trim( $return_lookup['branch'] ) ? trim( $return_lookup['branch'] ) : $retained_branch );
		$blocked_notice_html   = '';
		$tooltip_text          = __( 'Branch switching is temporarily unavailable.', 'ran-booster' );
		if ( ! $enabled ) {
			$tooltip_text = __( 'Branch cannot be selected because source transition controls are temporarily unavailable.', 'ran-booster' );
		} elseif ( $repository_changed_blocked ) {
			$tooltip_text        = __( 'The repository changed identity.', 'ran-booster' );
			$blocked_notice_html = esc_html( $tooltip_text );
		} elseif ( $updates_forced_off ) {
			$tooltip_text        = __( 'Updates are turned off by this site\'s configuration, so this package can\'t switch to Branch.', 'ran-booster' );
			$blocked_notice_html = esc_html( $tooltip_text );
		} elseif ( $policy_disabled ) {
			$tooltip_text        = __( 'Updates are disabled for this package. Set Updates to Manual to switch.', 'ran-booster' );
			$blocked_notice_html = $this->policy_disabled_notice_html();
		} elseif ( $source_paused ) {
			$tooltip_text        = __( 'Updates are paused by a site setting, so this package can\'t switch to Branch.', 'ran-booster' );
			$blocked_notice_html = esc_html( $tooltip_text );
		} elseif ( $provider_unavailable ) {
			$tooltip_text        = __( 'The Git provider or its branch archive support is unavailable, so this package can\'t switch to Branch.', 'ran-booster' );
			$blocked_notice_html = esc_html( $tooltip_text );
		}
		$reason_id           = 'ran-booster-release-return-reason';
		$return_describedby  = $repository_changed_blocked && '' !== $repository_changed_notice_id ? $repository_changed_notice_id : $reason_id;
		$return_form_id      = 'ran-booster-return-branch-form';
		$resolved_cancel_url = '' !== $cancel_url ? $cancel_url : $package->settings_url();
		$cancel_href         = $resolved_cancel_url . '#ran-booster-advanced-source-settings';
		$cancel_class        = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$showing_confirm     = null !== $return_confirmation && $ready && null !== $nonce_action;
		$lookup_message      = null !== $return_lookup ? $return_lookup['message'] : '';
		$branch_field_error  = $ready ? $this->extract_return_branch_field_error( $operation_notice_html ) : '';
		if ( '' !== $branch_field_error ) {
			$operation_notice_html = '';
		}
		$branch_error_id    = 'ran-booster-return-target-branch-error';
		$branch_describedby = '' !== $branch_field_error
			? $branch_error_id . ' ran-booster-release-return-branch-hint'
			: 'ran-booster-release-return-branch-hint';
		$hx_request         = $_SERVER['HTTP_HX_REQUEST'] ?? null;
		$is_htmx_request    = is_string( $hx_request ) && 'true' === strtolower( $hx_request );
		$branch_autofocus   = '' !== $branch_field_error && ! $is_htmx_request;
		?>
		<div class="ran-booster-release-return" data-ran-booster-switch-to-branch-panel<?php echo '' !== $retained_subdirectory ? ' data-ran-booster-return-subdirectory="' . esc_attr( $retained_subdirectory ) . '"' : ''; ?>>
			<?php if ( $has_preflight && ! $showing_confirm ) { ?>
				<template data-ran-booster-return-webhook-readiness><!-- ran-booster:return-branch-webhook-readiness --></template>
			<?php } ?>
			<div class="ran-booster-return-step ran-booster-return-step--choose" data-ran-booster-return-step="choose"<?php echo $showing_confirm ? ' hidden' : ''; ?>>
				<?php if ( '' !== $operation_notice_html || ! $enabled ) { ?>
					<div class="ran-booster-release-notices"<?php echo '' !== $operation_notice_html ? ' data-ran-booster-release-notices' : ''; ?>>
						<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured trusted admin operation notice. ?>
						<?php echo $operation_notice_html; ?>
						<?php if ( ! $enabled ) { ?>
							<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'Branch cannot be selected because source transition controls are temporarily unavailable. No package settings were changed.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
						<?php } ?>
					</div>
				<?php } ?>
				<?php if ( $automatic_policy ) { ?>
					<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
						<p><?php esc_html_e( 'Returning resets Automatic to Manual. Existing repository webhook configuration is unchanged.', 'ran-booster' ); ?></p>
					</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
				<?php } ?>
				<?php $this->render_warning_notice_html( $blocked_notice_html ); ?>
				<?php
				$branch_list_open    = null !== $return_branch_list;
				$branch_list_data    = is_array( $return_branch_list['data'] ?? null ) ? $return_branch_list['data'] : array();
				$branch_list_ok      = true === ( $return_branch_list['success'] ?? false );
				$branch_list_filter  = is_string( $return_branch_list['filter'] ?? null ) ? trim( $return_branch_list['filter'] ) : '';
				$branch_list_default = is_string( $branch_list_data['default_branch'] ?? null ) ? trim( $branch_list_data['default_branch'] ) : '';
				$branch_list_message = is_string( $branch_list_data['message'] ?? null ) ? trim( $branch_list_data['message'] ) : '';
				$raw_listed_branches = is_array( $branch_list_data['branches'] ?? null ) ? $branch_list_data['branches'] : array();
				$listed_branches     = array();
				foreach ( $raw_listed_branches as $candidate_branch ) {
					if ( ! is_string( $candidate_branch ) || '' === $candidate_branch ) {
						continue;
					}
					if ( '' !== $branch_list_filter && false === stripos( $candidate_branch, $branch_list_filter ) ) {
						continue;
					}
					$listed_branches[] = $candidate_branch;
				}
				if ( $branch_list_open && $branch_list_ok && '' === $branch_list_message ) {
					if ( array() === $raw_listed_branches ) {
						$branch_list_message = __( 'No branches were returned for this repository. Type a branch name directly if needed.', 'ran-booster' );
					} elseif ( array() === $listed_branches && '' !== $branch_list_filter ) {
						$branch_list_message = __( 'No listed branches match your filter. Type a branch name directly if needed.', 'ran-booster' );
					}
				}
				?>
				<form id="<?php echo esc_attr( $return_form_id ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-release-return-form ran-booster-source-transition" data-ran-booster-source-transition data-ran-booster-return-form<?php echo $has_preflight ? ' data-ran-booster-return-preflight-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-ran-booster-return-preflight-action="ran_booster_branch_return_preflight" data-ran-booster-return-lookup-action="ran_booster_branch_return_lookup" data-ran-booster-return-preflight-nonce="' . esc_attr( $return_preflight_nonce ) . '"' . ( $return_branch_list_available ? ' data-ran-booster-return-list-action="ran_booster_branch_return_list"' : '' ) : ''; ?><?php echo $ready ? ' data-ran-booster-package-mutation' : ''; ?>>
					<?php if ( $ready ) { ?>
						<?php $this->admin_post_fields( 'return_to_branch', $package, $nonce_action ); ?>
					<?php } ?>
					<div class="ran-booster-release-return__branch-field">
						<label for="ran-booster-return-target-branch" class="ran-booster-release-return__branch-label"><?php esc_html_e( 'Target branch', 'ran-booster' ); ?></label>
						<div class="ran-booster-release-return__branch-row">
							<input id="ran-booster-return-target-branch" type="text" name="target_branch" value="<?php echo esc_attr( $branch_value ); ?>" placeholder="<?php echo esc_attr( __( 'Repository default branch', 'ran-booster' ) ); ?>" maxlength="255" autocomplete="off" aria-describedby="<?php echo esc_attr( $branch_describedby ); ?>" data-error-target="<?php echo esc_attr( $branch_error_id ); ?>"<?php echo '' !== $branch_field_error ? ( $branch_autofocus ? ' aria-invalid="true" autofocus' : ' aria-invalid="true"' ) : ''; ?><?php echo $ready ? '' : ' disabled="disabled"'; ?>>
							<button type="submit" name="return_branch_action" value="lookup" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-return-lookup data-ran-booster-busy-label="<?php echo esc_attr( __( 'Looking up…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Looking up the branch on the Git provider.', 'ran-booster' ) ); ?>"<?php echo $ready ? '' : ' disabled="disabled"'; ?> aria-disabled="<?php echo $ready ? 'false' : 'true'; ?>"><?php esc_html_e( 'Look up', 'ran-booster' ); ?></button>
							<?php if ( $return_branch_list_available ) { ?>
								<button type="submit" name="return_branch_action" value="list_branches" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-return-branch-list data-ran-booster-busy-label="<?php echo esc_attr( __( 'Listing…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Listing branches on the Git provider.', 'ran-booster' ) ); ?>"<?php echo $ready ? '' : ' disabled="disabled"'; ?> aria-disabled="<?php echo $ready ? 'false' : 'true'; ?>"><?php esc_html_e( 'List branches', 'ran-booster' ); ?></button>
							<?php } ?>
						</div>
						<p id="<?php echo esc_attr( $branch_error_id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-return-branch-error<?php echo '' === $branch_field_error ? ' hidden' : ''; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span data-ran-booster-return-branch-error-text><?php echo esc_html( $branch_field_error ); ?></span></p>
						<span id="ran-booster-release-return-branch-hint" class="description"><?php esc_html_e( 'Leave empty to use the repository’s default branch.', 'ran-booster' ); ?></span>
						<p class="ran-booster-release-return__lookup-status<?php echo '' !== $lookup_message ? ' is-ok' : ''; ?>" data-ran-booster-return-lookup-status<?php echo '' === $lookup_message ? ' hidden' : ''; ?>><?php echo esc_html( $lookup_message ); ?></p>
						<?php if ( $return_branch_list_available ) { ?>
							<div class="ran-booster-repository-picker ran-booster-branch-picker" data-ran-booster-return-branch-picker-panel<?php echo $branch_list_open ? '' : ' hidden'; ?>>
								<div class="ran-booster-repository-picker__toolbar ran-booster-branch-picker__toolbar">
									<label class="screen-reader-text" for="ran-booster-return-branch-filter"><?php esc_html_e( 'Filter branches', 'ran-booster' ); ?></label>
									<input id="ran-booster-return-branch-filter" type="search" name="return_branch_filter" value="<?php echo esc_attr( $branch_list_filter ); ?>" class="ran-booster-branch-picker__filter" placeholder="<?php echo esc_attr( __( 'Filter branches…', 'ran-booster' ) ); ?>" autocomplete="off" data-ran-booster-branch-picker-filter>
									<button type="submit" name="return_branch_action" value="list_branches" class="hide-if-js <?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>"><?php esc_html_e( 'Filter', 'ran-booster' ); ?></button>
									<button type="button" class="hide-if-no-js <?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'minimal', false, false ) ); ?> ran-booster-branch-picker__close" data-ran-booster-branch-picker-close><?php esc_html_e( 'Close', 'ran-booster' ); ?></button>
								</div>
								<?php
								$branch_list_status_html = ProviderTabLinks::message_with_credential_link_html(
									$branch_list_message,
									! $branch_list_ok ? ( $branch_list_data['credential_link'] ?? null ) : null
								);
								?>
								<div class="ran-booster-repository-picker__status ran-booster-branch-picker__status<?php echo $branch_list_open && ! $branch_list_ok ? ' is-error' : ''; ?>" data-ran-booster-branch-picker-status<?php echo '' === $branch_list_message ? ' hidden' : ''; ?>><?php echo $branch_list_status_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ProviderTabLinks::message_with_credential_link_html() escapes text and closed http(s) URL. ?></div>
								<ul class="ran-booster-repository-picker__list ran-booster-branch-picker__list" data-ran-booster-branch-picker-list<?php echo array() === $listed_branches ? ' hidden' : ''; ?>>
									<?php foreach ( $listed_branches as $listed_branch ) { ?>
										<?php $is_default_branch = '' !== $branch_list_default && hash_equals( $branch_list_default, $listed_branch ); ?>
										<li class="ran-booster-repository-picker__item-row ran-booster-branch-picker__row">
											<button type="submit" name="select_return_branch" value="<?php echo esc_attr( $listed_branch ); ?>" class="ran-booster-repository-picker__item ran-booster-branch-picker__item" data-ran-booster-branch-option="<?php echo esc_attr( $listed_branch ); ?>">
												<span class="ran-booster-repository-picker__repo ran-booster-branch-picker__name">
													<code class="ran-booster-branch-picker__branch"><?php echo esc_html( $listed_branch ); ?></code>
													<?php if ( $is_default_branch ) { ?>
														<?php echo \RAN\Admin\Component\StatusBadge::for_intent( __( 'Default', 'ran-booster' ), 'none', array( 'class' => 'ran-booster-branch-picker__default' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
													<?php } ?>
												</span>
											</button>
										</li>
									<?php } ?>
								</ul>
							</div>
						<?php } ?>
					</div>
					<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				</form>
				<div class="ran-booster-switch-panel__footer">
					<span class="ran-booster-reason-tooltip"<?php echo $blocked ? ' data-ran-booster-reason-tooltip' : ''; ?>>
						<button type="submit" form="<?php echo esc_attr( $return_form_id ); ?>" data-ran-booster-use-branch data-ran-booster-use-branch-ready="<?php echo $ready ? 'true' : 'false'; ?>" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Switching to Branch. This can take a few seconds.', 'ran-booster' ) ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"<?php echo $repository_changed_blocked ? ' disabled="disabled" data-ran-booster-repository-changed="1"' : ''; ?> aria-disabled="<?php echo $ready ? 'false' : 'true'; ?>"<?php echo $blocked ? ' aria-describedby="' . esc_attr( $return_describedby ) . '"' : ''; ?>><?php esc_html_e( 'Use branch', 'ran-booster' ); ?></button>
						<span id="<?php echo esc_attr( $reason_id ); ?>" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden><?php echo esc_html( $tooltip_text ); ?></span>
					</span>
					<a href="<?php echo esc_url( $cancel_href ); ?>" class="<?php echo esc_attr( $cancel_class ); ?>" data-ran-booster-return-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
				</div>
			</div>
			<div class="ran-booster-return-step ran-booster-return-step--confirm" data-ran-booster-return-step="confirm"<?php echo $showing_confirm ? '' : ' hidden'; ?>>
				<?php if ( $showing_confirm && null !== $return_confirmation && null !== $nonce_action ) { ?>
					<?php $this->render_return_confirmation( $package, $return_confirmation, $nonce_action, $resolved_cancel_url, $retained_subdirectory ); ?>
				<?php } ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Inline Step 2 confirmation inside the Switch to branch panel (rendered server-side without JS).
	 *
	 * @param ReturnConfirmation $confirmation
	 */
	private function render_return_confirmation(
		PackageDisplayProjection $package,
		array $confirmation,
		string $nonce_action,
		string $cancel_url,
		string $subdirectory = ''
	): void {
		$installed    = $this->bounded_string( $confirmation['installed_version'], 64 );
		$branch       = $this->bounded_string( $confirmation['branch'], 255 );
		$short_commit = $this->bounded_string( $confirmation['short_commit'], 16 );
		$branch_ver   = $this->bounded_string( $confirmation['branch_version'], 64 );
		$relationship = $confirmation['relationship'];
		$is_older     = 'older' === $relationship;
		$version_line = sprintf(
			/* translators: 1: currently installed version, 2: target branch name, 3: 7-character commit SHA, 4: branch package version. */
			__( 'Installed: %1$s → Branch %2$s @ %3$s (%4$s).', 'ran-booster' ),
			$installed,
			$branch,
			$short_commit,
			$branch_ver
		);
		$confirm_label = match ( $relationship ) {
			/* translators: %s: branch version to install. */
			'same'  => sprintf( __( 'Switch and reinstall %s', 'ran-booster' ), $branch_ver ),
			/* translators: %s: branch version to install. */
			'older' => sprintf( __( 'Switch and downgrade to %s', 'ran-booster' ), $branch_ver ),
			/* translators: %s: branch version to install. */
			default => sprintf( __( 'Switch and update to %s', 'ran-booster' ), $branch_ver ),
		};
		$notice        = ltrim( $this->switch_relationship_note( $relationship, true ) . ' ' . __( 'Existing repository Push-to-Deploy webhook configuration will not be changed.', 'ran-booster' ) );
		$notice_intent = $is_older ? 'warning' : 'info';
		$primary_class = \RAN\Admin\Component\ButtonClasses::primary();
		$outline_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$cancel_href   = $cancel_url . '#ran-booster-advanced-source-settings';
		$hidden        = array(
			'confirm_return'              => '1',
			'confirmed_branch'            => $confirmation['branch'],
			'confirmed_commit'            => $confirmation['commit'],
			'confirmed_branch_version'    => $confirmation['branch_version'],
			'confirmed_installed_version' => $confirmation['installed_version'],
			'confirmed_branch_older'      => $is_older ? '1' : '0',
			'confirmed_return_nonce'      => $confirmation['confirmed_return_nonce'],
		);
		?>
		<div class="ran-booster-switch-confirmation" data-ran-booster-return-confirmation role="region" aria-labelledby="ran-booster-return-confirmation-heading">
			<div class="ran-booster-return-readiness">
				<h4 class="ran-booster-return-readiness__heading"><?php esc_html_e( 'Branch readiness', 'ran-booster' ); ?></h4>
				<ul class="ran-booster-readiness-list">
					<li class="ran-booster-readiness-item is-ok">
						<?php \RAN\Admin\Component\NoticeIcon::print_status( 'success' ); ?>
						<strong><?php esc_html_e( 'Branch', 'ran-booster' ); ?></strong>
						<span>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: 1: target branch name, 2: short commit hash. */
									__( 'Branch <code>%1$s</code> found @ <code>%2$s</code>.', 'ran-booster' ),
									esc_html( $branch ),
									esc_html( $short_commit )
								)
							);
							?>
						</span>
					</li>
					<li class="ran-booster-readiness-item is-ok">
						<?php \RAN\Admin\Component\NoticeIcon::print_status( 'success' ); ?>
						<strong><?php esc_html_e( 'Package build', 'ran-booster' ); ?></strong>
						<span>
							<?php
							echo wp_kses_post(
								'' !== $subdirectory
									? sprintf(
										/* translators: 1: branch package version, 2: configured subdirectory. */
										__( 'Version <code>%1$s</code> found in subdirectory <code>%2$s</code>.', 'ran-booster' ),
										esc_html( $branch_ver ),
										esc_html( $subdirectory )
									)
									: sprintf(
										/* translators: %s: branch package version. */
										__( 'Version <code>%s</code> found at repository root.', 'ran-booster' ),
										esc_html( $branch_ver )
									)
							);
							?>
						</span>
					</li>
					<!-- ran-booster:return-branch-webhook-readiness -->
				</ul>
			</div>
			<div class="ran-booster-switch-confirmation__summary">
				<div class="ran-booster-switch-confirmation__overview">
					<h4 id="ran-booster-return-confirmation-heading" class="ran-booster-switch-confirmation__title" tabindex="-1"><?php esc_html_e( 'Switch to Branch?', 'ran-booster' ); ?></h4>
					<p class="ran-booster-switch-confirmation__versions"><?php echo esc_html( $version_line ); ?></p>
				</div>
				<div class="ran-booster-switch-confirmation__changes">
					<h5><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h5>
					<ul>
						<li><?php esc_html_e( 'Installs the branch build immediately and replaces the current package files.', 'ran-booster' ); ?></li>
						<li><?php esc_html_e( 'New releases are no longer offered as updates on this site.', 'ran-booster' ); ?></li>
					</ul>
				</div>
			</div>
			<?php $this->render_switch_notice( $notice, $notice_intent ); ?>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-switch-confirmation__form" data-ran-booster-source-transition data-ran-booster-package-mutation>
				<?php $this->admin_post_fields( 'return_to_branch', $package, $confirmation['return_nonce'] ?? $nonce_action ); ?>
				<?php foreach ( $hidden as $name => $value ) { ?>
					<?php $escaped_hidden_value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo $escaped_hidden_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like branch or version confirmation values survive browser attribute round-trip. ?>">
				<?php } ?>
				<?php $this->render_switch_consent( $is_older ? 'confirm_older_branch' : '', true ); ?>
				<div class="ran-booster-switch-panel__footer">
					<button type="submit" class="<?php echo esc_attr( $primary_class ); ?>" data-ran-booster-return-confirm-submit data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Switching to Branch. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php echo esc_html( $confirm_label ); ?></button>
					<a href="<?php echo esc_url( $cancel_href ); ?>" class="<?php echo esc_attr( $outline_class ); ?>" data-ran-booster-return-change-branch><?php esc_html_e( 'Choose another branch', 'ran-booster' ); ?></a>
					<a href="<?php echo esc_url( $cancel_href ); ?>" class="<?php echo esc_attr( $outline_class ); ?>" data-ran-booster-return-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
				</div>
				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			</form>
		</div>
		<?php
	}


	public function advanced_source_summary(
		string $fallback,
		string $mode,
		string $selected_source,
		?object $package,
		?ReleaseTrackingStatus $status
	): string {
		if ( 'create' === $mode ) {

			return 'release_asset' === $selected_source
				? __( 'Releases · Stable', 'ran-booster' )
				: $fallback;
		}
		if ( null === $package ) {
			return $fallback;
		}
		if ( null === $status ) {
			return $fallback;
		}
		return 'branch' === $status->source()
			? __( 'Branch · Active', 'ran-booster' )
			: __( 'Releases · Active', 'ran-booster' );
	}

	/**
	 * @return array{heading:string,badges:list<array{label:string}>,status?:string}
	 * @param array{heading:string,badges:list<array{label:string}>,status?:string} $fallback
	 */
	public function advanced_source_summary_projection(
		array $fallback,
		string $mode,
		?object $package,
		?ReleaseTrackingStatus $status
	): array {
		if ( 'create' === $mode ) {
			return $fallback;
		}
		if ( null === $package || null === $status ) {
			return $fallback;
		}

		if ( 'branch' === $status->source() ) {
			$subdirectory = is_callable( array( $package, 'subdirectory' ) )
				&& is_string( $package->subdirectory() )
				? trim( (string) $package->subdirectory() )
				: '';
			$badges       = array();
			if ( '' !== $subdirectory ) {
				$badges[] = array(
					'label' => $subdirectory,
				);
			}
			return array(
				'heading' => __( 'Branch', 'ran-booster' ),
				'badges'  => $badges,
				'status'  => __( 'Active', 'ran-booster' ),
			);
		}

		return array(
			'heading' => __( 'Releases', 'ran-booster' ),
			'badges'  => array(
				array(
					'label' => PackageStatusProjection::release_track_label( $status->channel(), true ),
				),
			),
			'status'  => __( 'Active', 'ran-booster' ),
		);
	}


	public function release_provider_supported( object $package, ?ReleaseTrackingStatus $status ): ?bool {
		if ( ! $this->is_projection( $package ) ) {
			return null;
		}

		if ( null === $status ) {
			return null;
		}
		return 'unsupported_provider' !== $status->eligibility()->code();
	}

	/**
	 * Return the bare preview version (without leading v) when the version is a SemVer prerelease.
	 */
	public static function preview_version( string $version ): string {
		$bare = ltrim( trim( $version ), 'vV' );
		if ( '' === $bare || strlen( $bare ) > 100 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $bare ) ) {
			return '';
		}
		if ( class_exists( ReleaseVersion::class, false ) ) {
			return ReleaseVersion::is_prerelease( $bare ) ? $bare : '';
		}

		return 1 === preg_match(
			'/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)-(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*\z/D',
			$bare
		) ? $bare : '';
	}

	/**
	 * Return the highest selectable older or matching stable release version (without leading v)
	 * when a preview version is currently installed, or an empty string when none applies.
	 *
	 * @param list<array{version?:string,prerelease?:bool}> $candidates
	 */
	public static function go_back_stable_version(
		?ReleaseTrackingStatus $status,
		array $candidates = array(),
		bool $after_track_change = false
	): string {
		$policy = null !== $status ? $status->deployment_policy() : '';
		if ( null === $status || ( $after_track_change ? 'disabled' === $policy : 'manual' !== $policy ) ) {
			return '';
		}
		$installed_preview = self::preview_version( $status->installed_version() );
		if ( '' === $installed_preview ) {
			return '';
		}
		$compare  = static function ( string $left, string $right ): ?int {
			if ( class_exists( ReleaseVersion::class, false ) ) {
				return ReleaseVersion::compare( $left, $right );
			}
			$result = version_compare( $left, $right );
			return $result < 0 ? -1 : ( $result > 0 ? 1 : 0 );
		};
		$best     = '';
		$consider = static function ( string $raw_version, bool $is_prerelease ) use ( $installed_preview, $compare, &$best ): void {
			if ( $is_prerelease ) {
				return;
			}
			$bare = ltrim( trim( $raw_version ), 'vV' );
			if ( '' === $bare || strlen( $bare ) > 64 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $bare ) || '' !== self::preview_version( $bare ) ) {
				return;
			}
			$relation = $compare( $bare, $installed_preview );
			if ( null === $relation || $relation > 0 ) {
				return;
			}
			if ( '' === $best || 1 === $compare( $bare, $best ) ) {
				$best = $bare;
			}
		};

		foreach ( $candidates as $candidate ) {
			$version    = is_string( $candidate['version'] ?? null ) ? $candidate['version'] : '';
			$prerelease = $candidate['prerelease'] ?? null;
			$consider( $version, true === $prerelease );
		}
		if ( '' !== $best ) {
			return $best;
		}
		foreach ( array( $status->latest_version(), $status->preflight()?->latest_version() ?? '' ) as $known ) {
			$consider( $known, false );
		}

		return $best;
	}

	/**
	 * Build the shared ask-first confirmation copy for a release track change, or null when no confirmation applies.
	 *
	 * Ask-first applies in two cases only:
	 * 1. The change resets Updates from Automatic to Manual.
	 * 2. Turning previews off leaves an installed preview waiting for a newer Stable release.
	 *
	 * @return array{heading:string,confirm_label:string,descriptions:list<string>}|null
	 */
	public static function channel_change_confirmation(
		ReleaseTrackingStatus $status,
		string $target_channel,
		string $go_back_stable = ''
	): ?array {
		if ( 'release_asset' !== $status->source()
			|| ! in_array( $target_channel, array( 'stable', 'prerelease' ), true )
			|| $status->channel() === $target_channel ) {
			return null;
		}

		$is_automatic      = 'automatic' === $status->deployment_policy();
		$installed_preview = 'stable' === $target_channel && 'prerelease' === $status->channel()
			? self::preview_version( $status->installed_version() )
			: '';
		$leaving_preview   = '' !== $installed_preview;
		if ( ! $is_automatic && ! $leaving_preview ) {
			return null;
		}

		$descriptions = array();
		if ( $is_automatic ) {
			$descriptions[] = __( 'Updates will change from Automatic to Manual.', 'ran-booster' );
		}
		if ( $leaving_preview ) {
			$descriptions[] = sprintf(
				/* translators: %s: currently installed preview version without leading v. */
				__( 'v%s is a preview. It stays installed until a Stable release newer than it is published.', 'ran-booster' ),
				$installed_preview
			);
			$stable = 'disabled' === $status->deployment_policy() ? '' : ltrim( trim( $go_back_stable ), 'vV' );
			if ( '' !== $stable && '' === self::preview_version( $stable ) ) {
				$descriptions[] = sprintf(
					/* translators: %s: available stable release version without leading v. */
					__( 'To go back sooner, install v%s from Releases after saving.', 'ran-booster' ),
					$stable
				);
			}
		}

		return array(
			'heading'       => 'stable' === $target_channel
				? __( 'Turn off preview releases?', 'ran-booster' )
				: __( 'Include preview releases?', 'ran-booster' ),
			'confirm_label' => 'stable' === $target_channel
				? __( 'Turn off preview releases', 'ran-booster' )
				: __( 'Include preview releases', 'ran-booster' ),
			'descriptions'  => $descriptions,
		);
	}

	/**
	 * @param array{stable:string,prerelease:string} $preflight_nonces
	 * @param list<array{version:string,tag:string,prerelease:bool,version_relationship?:string}> $browse_candidates
	 */
	private function render_release_track_settings(
		string $mode,
		bool $disabled,
		?string $selected_channel,
		PackageDisplayProjection $package,
		?string $nonce_action,
		string $form_id,
		?string $preflight_action = null,
		array $preflight_nonces = array(
			'stable'     => '',
			'prerelease' => '',
		),
		?ReleaseTrackingStatus $status = null,
		array $browse_candidates = array()
	): void {
		$has_mutation      = ! $disabled && null !== $nonce_action;
		$has_preflight     = 'branch' === $mode
			&& $has_mutation
			&& null !== $preflight_action
			&& '' !== $preflight_nonces['stable']
			&& '' !== $preflight_nonces['prerelease'];
		$managed           = 'managed' === $mode;
		$installed_preview = $managed && null !== $status ? self::preview_version( $status->installed_version() ) : '';
		$go_back_confirm   = $managed ? self::go_back_stable_version( $status, $browse_candidates, true ) : '';
		$go_back_inline    = $managed ? self::go_back_stable_version( $status, $browse_candidates ) : '';
		?>
		<form id="<?php echo esc_attr( $form_id ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="<?php echo esc_attr( 'branch' === $mode ? 'ran-booster-release-switch-form' : 'ran-booster-release-channel-form' ); ?>"<?php echo 'branch' === $mode ? ' data-ran-booster-source-transition' : ''; ?><?php echo $has_preflight ? ' data-ran-booster-switch-preflight-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-ran-booster-switch-preflight-action="' . esc_attr( $preflight_action ) . '" data-ran-booster-switch-preflight-nonces="' . esc_attr( (string) wp_json_encode( $preflight_nonces ) ) . '"' : ''; ?><?php echo $has_mutation ? ' data-ran-booster-package-mutation' : ''; ?><?php echo $managed ? ' data-ran-booster-submit-busy data-ran-booster-release-channel-current="' . esc_attr( (string) ( $selected_channel ?? '' ) ) . '" data-ran-booster-release-channel-policy="' . esc_attr( null !== $status ? $status->deployment_policy() : '' ) . '"' : ''; ?><?php echo '' !== $installed_preview ? ' data-ran-booster-release-channel-installed-preview="' . esc_attr( $installed_preview ) . '"' : ''; ?><?php echo '' !== $go_back_confirm ? ' data-ran-booster-go-back-version="' . esc_attr( $go_back_confirm ) . '"' : ''; ?>>
			<?php if ( $has_mutation ) { ?>
				<?php $this->admin_post_fields( 'branch' === $mode ? 'enable' : 'change_channel', $package, $nonce_action ); ?>
				<?php if ( $managed ) { ?>
					<input type="hidden" name="release_channel_switch" value="1">
					<input type="hidden" name="confirm_channel_change" value="0" data-ran-booster-confirm-input>
				<?php } ?>
			<?php } ?>

		<?php
		$track_description = 'branch' === $mode
			? __( 'Adds alpha, beta and release-candidate builds to the release offered here and to update offers.', 'ran-booster' )
			: null;
		$this->render_release_track( $selected_channel, $mode, $disabled, 'ran-booster-release-track-description', $track_description, $form_id );

		if ( $managed && 'stable' === $selected_channel && '' !== $installed_preview ) {
			?>
			<div class="ran-booster-release-track-waiting" data-ran-booster-release-track-waiting>
				<p><?php echo esc_html( sprintf( /* translators: %s: currently installed preview version without leading v. */ __( 'v%s is a preview. It stays installed until a Stable release newer than it is published.', 'ran-booster' ), $installed_preview ) ); ?></p>
				<?php if ( '' !== $go_back_inline ) { ?>
					<p data-ran-booster-release-track-go-back><?php echo esc_html( sprintf( /* translators: %s: available stable release version without leading v. */ __( 'To go back sooner, choose v%s below.', 'ran-booster' ), $go_back_inline ) ); ?></p>
				<?php } else { ?>
					<p data-ran-booster-release-track-go-back hidden></p>
				<?php } ?>
			</div>
			<?php
		}

		if ( 'branch' === $mode ) {
			echo '<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>';
		}

		echo '</form>';
	}

	private function render_release_track( ?string $selected_channel, string $mode = 'branch', bool $disabled = false, string $description_id = 'ran-booster-release-track-description', ?string $custom_description = null, string $form_id = '', string $input_id = 'ran-booster-release-channel' ): void {
		$managed     = 'managed' === $mode;
		$preview     = 'prerelease' === $selected_channel;
		$label_id    = $input_id . '-label';
		$description = $custom_description ?? __( 'Adds alpha, beta and release-candidate builds to the releases below and to update offers. Saves when changed. Nothing installs until you choose a release.', 'ran-booster' );
		?>
		<fieldset class="ran-booster-release-track-control<?php echo $disabled ? ' is-disabled' : ''; ?>"<?php disabled( $disabled ); ?><?php echo 'branch' === $mode ? ' data-ran-booster-release-channel-control' : ''; ?>>
			<legend class="screen-reader-text"><?php esc_html_e( 'Release track', 'ran-booster' ); ?></legend>
			<label id="<?php echo esc_attr( $label_id ); ?>" class="ran-booster-settings__switch-label" for="<?php echo esc_attr( $input_id ); ?>"><?php esc_html_e( 'Include preview releases', 'ran-booster' ); ?></label>
			<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="release-channel"><label class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback for="<?php echo esc_attr( $input_id ); ?>"><input id="<?php echo esc_attr( $input_id ); ?>" type="checkbox" role="switch" aria-labelledby="<?php echo esc_attr( $label_id ); ?>" aria-describedby="<?php echo esc_attr( $description_id ); ?>" name="release_channel" value="prerelease"<?php checked( $preview ); ?><?php disabled( $disabled ); ?><?php echo '' !== $form_id ? ' form="' . esc_attr( $form_id ) . '"' : ''; ?><?php echo 'branch' === $mode ? ' data-ran-booster-release-channel' : ' data-ran-booster-managed-release-channel'; ?>><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></label><span data-ran-booster-ui-switch-mount></span></span>
			<?php
			\RAN\Admin\Component\StatusBadge::print_intent(
				$preview ? __( 'On', 'ran-booster' ) : __( 'Off', 'ran-booster' ),
				$preview ? 'stable' : 'none',
				array(
					'data-ran-booster-toggle-status' => '',
					'role'                           => 'status',
				)
			);
			?>
			</div>
			<p id="<?php echo esc_attr( $description_id ); ?>" class="description"><?php echo esc_html( $description ); ?></p>
			<?php if ( $managed ) { ?>
				<?php if ( ! $disabled ) { ?>
					<div class="ran-booster-release-track-actions">
						<button id="ran-booster-save-release-channel" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save data-ran-booster-busy-label="<?php echo esc_attr( __( 'Saving…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Saving the release track. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
					</div>
				<?php } ?>
				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			<?php } ?>
		</fieldset>
		<?php
	}


	/**
	 * @param array{providers?:list<string>,list_candidates?:string,inspect?:string,install?:string} $prospective
	 */
	private function render_prospective_setup( string $type, array $prospective ): void {
		$candidates_nonce    = is_string( $prospective['list_candidates'] ?? null ) ? $prospective['list_candidates'] : null;
		$inspect_nonce       = is_string( $prospective['inspect'] ?? null ) ? $prospective['inspect'] : null;
		$install_nonce       = is_string( $prospective['install'] ?? null ) ? $prospective['install'] : null;
		$supported_providers = is_array( $prospective['providers'] ?? null ) ? $prospective['providers'] : array();
		$select_id           = 'ran-booster-release-select-' . $type;
		$select_error_id     = 'ran-booster-release-select-error-' . $type;
		$select_help_id      = 'ran-booster-release-select-help-' . $type;
		?>
		<div
			id="ran-booster-source-pane-release_asset"
			class="ran-booster-package-source-pane ran-booster-release-pane ran-booster-release-pane--create"
			aria-labelledby="ran-booster-source-tab-release_asset"
			data-ran-booster-source-pane="release_asset"
			data-ran-booster-release-setup
			data-ran-booster-release-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-ran-booster-release-admin-post-url="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-ran-booster-release-type="<?php echo esc_attr( $type ); ?>"
			data-ran-booster-release-other-install-url="<?php echo esc_url( ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster-' . ( 'theme' === $type ? 'plugins' : 'themes' ) . '-create' ); ?>"
			data-ran-booster-release-supported-providers="<?php echo esc_attr( implode( ',', $supported_providers ) ); ?>"
			data-ran-booster-release-candidates-nonce="<?php echo esc_attr( $candidates_nonce ?? '' ); ?>"
			data-ran-booster-release-inspect-nonce="<?php echo esc_attr( $inspect_nonce ?? '' ); ?>"
			data-ran-booster-release-install-nonce="<?php echo esc_attr( $install_nonce ?? '' ); ?>"
			hidden
		>
			<input type="hidden" name="expected_type" value="<?php echo esc_attr( $type ); ?>">
			<input type="hidden" name="ran_booster_release_install_nonce" value="<?php echo esc_attr( $install_nonce ?? '' ); ?>">
			<input type="hidden" name="release_id" value="">
			<input type="hidden" name="release_tag" value="">
			<input type="hidden" name="release_fingerprint" value="">
			<input type="hidden" name="release_artifact_identity" value="">
			<input type="hidden" name="release_artifact_sha256" value="">
			<input type="hidden" name="release_listing_proof" value="">
			<input type="hidden" name="ran_booster_release_install_another" value="">
			<div class="ran-booster-release-status" role="status" aria-live="polite" aria-atomic="true" data-ran-booster-release-status hidden>
				<div>
					<h4 data-ran-booster-release-status-heading><?php esc_html_e( 'Published releases', 'ran-booster' ); ?></h4>
					<p>
						<span data-ran-booster-release-status-message><?php esc_html_e( 'Choose a repository, then select Releases.', 'ran-booster' ); ?></span>
						<button type="button" class="button-link" data-ran-booster-release-switch-branch hidden><?php esc_html_e( 'Use branch', 'ran-booster' ); ?></button>
					</p>
				</div>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-release-retry hidden><?php esc_html_e( 'Retry release check', 'ran-booster' ); ?></button>
			</div>
			<div data-ran-booster-ui-disclosure="package-release-advanced" data-ran-booster-ui-disclosure-density="compact" class="ran-booster-release-advanced-disclosure">
				<details id="ran-booster-release-advanced-disclosure" class="ran-booster-settings-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure>
					<summary>
						<h4 id="ran-booster-release-advanced-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php esc_html_e( 'Advanced: release track', 'ran-booster' ); ?></h4>
					</summary>
					<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body">
						<div class="ran-booster-release-picker-field" data-ran-booster-release-candidates hidden>
							<label for="<?php echo esc_attr( $select_id ); ?>"><?php esc_html_e( 'Release', 'ran-booster' ); ?></label>
							<div class="ran-booster-release-picker-field__row">
								<select id="<?php echo esc_attr( $select_id ); ?>" name="ran_booster_release_candidate" aria-describedby="<?php echo esc_attr( $select_help_id ); ?>" data-ran-booster-release-select></select>
							</div>
							<p id="<?php echo esc_attr( $select_error_id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-release-field-error hidden><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span data-ran-booster-release-field-error-text></span></p>
							<div class="ran-booster-release-check-failure__actions" data-ran-booster-release-field-actions hidden>
								<button type="button" class="button-link" data-ran-booster-release-field-switch-branch><?php esc_html_e( 'Use Branch instead', 'ran-booster' ); ?></button>
							</div>
							<p id="<?php echo esc_attr( $select_help_id ); ?>" class="description"><?php esc_html_e( 'Checked when you install. Earlier releases remain available if the latest fails validation.', 'ran-booster' ); ?></p>
						</div>
						<?php
						$this->render_release_track(
							'stable',
							'branch',
							false,
							'ran-booster-release-channel-description-' . $type,
							__( 'Preview also includes alpha, beta and release-candidate builds. Drafts remain excluded.', 'ran-booster' ),
							'',
							'ran-booster-release-channel-' . $type
						);
						?>
					</div>
				</details>
			</div>
			<button type="submit" formaction="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" formmethod="post" name="action" value="ran_booster_release_install" data-ran-booster-release-install hidden tabindex="-1" aria-hidden="true"></button>
		</div>
		<?php
	}

	/**
	 * @param array<string, array<string, mixed>> $rows
	 * @param list<object>                        $packages
	 * @return array<string, array<string, mixed>>
	 * @param array<string,ReleaseTrackingStatus|null> $statuses
	 */
	public function present_management( array $rows, string $surface, array $packages, array $statuses ): array {
		if ( ! in_array( $surface, array( 'plugin', 'theme' ), true ) ) {
			return $rows;
		}

		$projected = array_filter(
			$packages,
			fn ( mixed $package ): bool => is_object( $package )
				&& $this->is_projection( $package )
				&& $surface === $package->type()
				&& 'release_asset' === $package->source()
				&& isset( $rows[ $package->identifier() ] )
		);
		if ( array() === $projected ) {
			return $rows;
		}

		foreach ( $projected as $package ) {
			$identifier = $package->identifier();
			try {
				$status = $statuses[ $identifier ] ?? null;
				if ( null === $status || ! $this->status_matches( $status, $package ) ) {
					$rows[ $identifier ] = $this->mark_management_status_unavailable( $rows[ $identifier ] );
					continue;
				}
				$rows[ $identifier ]['channel'] = 'prerelease' === $status->channel() ? 'prerelease' : 'stable';
				if ( '' === (string) ( $rows[ $identifier ]['status'] ?? '' ) ) {
					if ( '' !== $status->failure_code() ) {
						$rows[ $identifier ]['status'] = $this->eligibility_explains_failure( $status )
							? $this->eligibility_message( $status->eligibility(), $status->source() )
							: $this->diagnostic_message( $status->failure_code(), null === $status->preflight() ? '' : $status->preflight()->reason_code() );
					} else {
						$rows[ $identifier ]['status'] = $this->release_status_message( $status, $status->update_available() ? $status->latest_version() : '' );
					}
				}

				if ( 'release_asset' === $status->source() && '' !== $status->failure_code() ) {
					$rows[ $identifier ] = $this->append_exceptional_badge(
						$rows[ $identifier ],
						array(
							'label' => __( 'Needs attention', 'ran-booster' ),
							'tone'  => 'error',
						)
					);
				} elseif ( 'release_asset' === $status->source() && $status->update_available() ) {
					$rows[ $identifier ] = $this->append_exceptional_badge(
						$rows[ $identifier ],
						array(
							'label' => __( 'Update available', 'ran-booster' ),
							'tone'  => 'pending',
						)
					);
				}
			} catch ( Throwable ) {
				unset( $rows[ $identifier ]['status'] );
				$rows[ $identifier ] = $this->mark_management_status_unavailable( $rows[ $identifier ] );
			}
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function mark_management_status_unavailable( array $row ): array {
		if ( ! is_string( $row['status'] ?? null ) || '' === $row['status'] ) {
			$row['status'] = __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' );
		}

		return $this->append_exceptional_badge(
			$row,
			array(
				'label' => __( 'Release status unavailable', 'ran-booster' ),
				'tone'  => 'warning',
			)
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $actions
	 * @return array<string, array<string, mixed>>
	 */

	public function present_management_actions( array $actions, string $surface, object $package, ?ReleaseTrackingStatus $status, ?string $refresh_nonce_action ): array {
		if ( ! in_array( $surface, array( 'plugin', 'theme' ), true )
			|| ! $this->is_projection( $package )
			|| $surface !== $package->type()
			|| 'release_asset' !== $package->source() ) {
			return $actions;
		}

		$available = null !== $status && $status->eligible();
		$key       = 'ran-booster-release:refresh';
		if ( ! $status?->update_available() && ! isset( $actions[ $key ] ) ) {

			$nonce_action = $available ? $refresh_nonce_action : null;
			if ( null === $nonce_action ) {
				$actions[ $key ] = array(
					'key'           => $key,
					'label'         => __( 'Release check unavailable', 'ran-booster' ),
					'type'          => 'link',
					'url'           => '',
					'disabled'      => true,
					'external'      => false,
					'described_by'  => '',
					'screen_reader' => $this->bounded_string( $package->display_name(), 96 ),
					'busy_label'    => __( 'Working…', 'ran-booster' ),
				);
			} else {
				$actions[ $key ] = array(
					'key'           => $key,
					'label'         => __( 'Check releases', 'ran-booster' ),
					'type'          => 'post',
					'url'           => admin_url( 'admin-post.php' ),
					'hidden'        => array(
						'action'                   => self::ADMIN_POST_ACTIONS['refresh'],
						'_wpnonce'                 => $nonce_action,
						'expected_type'            => $package->type(),
						'expected_identifier'      => $package->identifier(),
						'expected_source_revision' => (string) $package->source_revision(),
					),
					'disabled'      => false,
					'external'      => false,
					'described_by'  => '',
					'screen_reader' => $this->bounded_string( $package->display_name(), 96 ),
					'busy_label'    => __( 'Working…', 'ran-booster' ),
				);
			}
		}

		$native_key = 'ran-booster-release:native-update';
		if ( null !== $status && $status->update_available() && ! isset( $actions[ $native_key ] ) ) {
			$actions[ $native_key ] = array(
				'key'           => $native_key,
				'label'         => __( 'Open WordPress updates', 'ran-booster' ),
				'type'          => 'link',
				'url'           => is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ),
				'disabled'      => false,
				'external'      => false,
				'described_by'  => '',
				'screen_reader' => $this->bounded_string( $package->display_name(), 96 ),
			);
		}

		return $actions;
	}

	private function normalize_release_channel( mixed $channel ): ?string {
		return is_string( $channel )
			&& in_array( $channel, array( 'stable', 'prerelease' ), true )
				? $channel
				: null;
	}

	private function release_track_label( mixed $channel ): string {
		return PackageStatusProjection::release_track_label( $this->normalize_release_channel( $channel ) );
	}

	/**
	 * Format release choice rows for the package page using the decided "version · name" pattern.
	 *
	 * @param list<array{version:string,tag:string,prerelease:bool,version_relationship?:string}> $candidates
	 * @return list<string>
	 */
	private function release_choice_labels( array $candidates, ?ReleaseTrackingStatus $status ): array {
		$allow_older   = null !== $status && 'manual' === $status->deployment_policy();
		$relationships = array();
		$comparable    = array();
		$preferred     = null;

		foreach ( $candidates as $index => $candidate ) {
			$raw_relationship        = $candidate['version_relationship'] ?? 'invalid';
			$relationship            = in_array( $raw_relationship, array( 'newer', 'same', 'older' ), true )
				? $raw_relationship
				: 'invalid';
			$relationships[ $index ] = $relationship;
			$is_comparable           = 'invalid' !== $relationship;
			$comparable[ $index ]    = $is_comparable;
			if ( null === $preferred && ( 'newer' === $relationship || 'same' === $relationship || ( $allow_older && 'older' === $relationship ) ) ) {
				$preferred = $index;
			}
		}

		if ( null === $preferred && array() !== $candidates ) {
			$preferred = 0;
		}

		$latest_stable = null;
		foreach ( $candidates as $index => $candidate ) {
			if ( ! $candidate['prerelease'] && $comparable[ $index ] ) {
				$latest_stable = $index;
				break;
			}
		}

		$latest_prerelease = null !== $preferred && $candidates[ $preferred ]['prerelease'] && $comparable[ $preferred ]
			? $preferred
			: null;

		$labels = array();
		foreach ( $candidates as $index => $candidate ) {
			$version     = $candidate['version'];
			$tag         = '' !== $candidate['tag'] && ltrim( $candidate['tag'], 'vV' ) !== $version
				? $candidate['tag']
				: '';
			$choice_name = '';
			if ( $comparable[ $index ] && $index === $latest_stable ) {
				$choice_name = __( 'Latest stable', 'ran-booster' );
			} elseif ( $comparable[ $index ] && $index === $latest_prerelease ) {
				$choice_name = __( 'Latest pre-release', 'ran-booster' );
			} elseif ( $candidate['prerelease'] ) {
				$choice_name = __( 'Pre-release', 'ran-booster' );
			}

			$marker = match ( $relationships[ $index ] ) {
				'older'   => __( 'Older than installed', 'ran-booster' ),
				'same'    => __( 'Installed', 'ran-booster' ),
				'newer'   => __( 'Newer than installed', 'ran-booster' ),
				'invalid' => __( 'Version comparison unavailable', 'ran-booster' ),
			};

			$labels[] = implode(
				' · ',
				array_filter(
					array( $version, $tag, $choice_name, $marker ),
					static fn ( string $part ): bool => '' !== $part
				)
			);
		}

		return $labels;
	}

	private function status_matches( ReleaseTrackingStatus $status, PackageDisplayProjection $package ): bool {
		return hash_equals( $package->type(), $status->type() )
			&& hash_equals( $package->identifier(), $status->identifier() )
			&& hash_equals( $package->source(), $status->source() )
			&& $package->source_revision() === $status->source_revision();
	}

	/**
	 * @param array<string, mixed>              $row
	 * @param array{label:string,tone:string}   $badge
	 * @return array<string, mixed>
	 */
	private function append_exceptional_badge( array $row, array $badge ): array {
		$existing_badges = is_array( $row['badges'] ?? null ) ? $row['badges'] : array();
		$row['badges']   = array_merge( $existing_badges, array( $badge ) );

		return $row;
	}

	private function admin_post_fields( string $operation, PackageDisplayProjection $package, string $nonce ): void {
		$escaped_expected_identifier = htmlspecialchars( $package->identifier(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ADMIN_POST_ACTIONS[ $operation ] ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">
		<input type="hidden" name="expected_type" value="<?php echo esc_attr( $package->type() ); ?>">
		<input type="hidden" name="expected_identifier" value="<?php echo $escaped_expected_identifier; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php survive browser attribute round-trip. ?>">
		<input type="hidden" name="expected_source_revision" value="<?php echo esc_attr( (string) $package->source_revision() ); ?>">
		<?php
	}

	private function render_controls_unavailable(): void {
		?>
		<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'Published release controls are temporarily unavailable. No package settings were changed.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
		<?php
	}

	/** Render a closed-code release operation notice, linking Activity and provider Credentials strictly from Core routes. */
	public function render_operation_notice(
		string $code,
		bool $successful,
		string $type = '',
		string $identifier = '',
		string $channel = '',
		?ReleaseTrackingStatus $status = null,
		string $reason = '',
		string $detail = '',
		string $reload_url = '',
		string $provider_code = '',
		?string $credential_id = null,
		?ProviderTabLinks $links = null
	): void {
		if ( '' === $code ) {
			return;
		}

		$message = $this->result_message( $code, $successful, $type, $channel, $status, $reason, $detail );
		if ( $successful && 'release_enabled' === $code ) {
			echo FeedbackFlash::container( FeedbackFlash::item( $code, 'success', $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FeedbackFlash escapes the settled message for its static fallback.
			return;
		}

		$message_html = $this->linked_switch_result_html( $code, $successful, $type, $identifier, $reload_url, $provider_code, $credential_id, $links );
		if ( null === $message_html
			&& ! $successful
			&& ( ( in_array( $code, array( 'unable_to_check', 'preflight_unavailable' ), true )
					&& in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) )
				|| in_array( $code, array( 'rate_limited', 'lookup_rate_limited' ), true ) ) ) {
			$message_html = ProviderFailure::rate_limit_html( $this->rate_limit_from_detail( $detail ) );
			if ( 'lookup_rate_limited' === $code ) {
				$message_html .= ' ' . esc_html__( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' );
			}
		}
		$review            = ! $successful && in_array( $code, array( 'installed_but_unmanaged', 'management_state_uncertain', 'installation_cleanup_failed', 'wordpress_uncertain' ), true );
		$check             = $successful ? null : FeedbackFlash::check_result( $code, $detail );
		$check_detail_html = null !== $check && '' !== $check[2]
			? FeedbackFlash::check_result_detail_html( $code, $provider_code, $type, $identifier )
			: '';
		$check_split       = '' !== $check_detail_html && null === $message_html && ! $review;
		$title             = $review
			? ( 'installed_but_unmanaged' === $code ? __( 'Package present, Booster management not established', 'ran-booster' ) : __( 'Installation outcome needs review', 'ran-booster' ) )
			: ( $check_split ? $message : '' );
		$tone              = $successful
			? 'notice-success'
			: ( null !== $check ? 'notice-' . $check[0] : ( in_array( $code, array( 'installed_but_unmanaged', 'management_state_uncertain', 'installation_cleanup_failed', 'wordpress_uncertain', 'release_repository_conflict', 'repository_release_owner_exists', 'refresh_unchecked', 'refresh_rejected', 'switch_not_confirmed', 'switch_superseded' ), true )
				? 'notice-warning'
				: 'notice-error' ) );
		$branch_error      = ! $successful && self::is_return_branch_field_error_code( $code );
		?>
		<div<?php echo null === $check ? '' : ' data-feedback-key="' . esc_attr( $code ) . '" role="' . ( 'notice-error' === $tone ? 'alert' : 'status' ) . '"'; ?><?php echo $branch_error ? ' data-ran-booster-return-branch-error-code="' . esc_attr( $code ) . '"' : ''; ?> class="notice <?php echo esc_attr( $tone ); ?><?php echo \RAN\Admin\BoosterNoticeScope::is_booster_screen() ? ' inline' : ''; ?> ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( substr( $tone, 7 ) ); ?>"<?php echo $successful ? ' data-ran-booster-package-success' : ''; ?> data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( substr( $tone, 7 ) ); ?>" data-ran-booster-ui-notice-scope="global">
		<?php if ( '' !== $title ) { ?>
			<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php echo esc_html( $title ); ?></div>
		<?php } ?>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
			<?php if ( $check_split ) { ?>
				<p><?php echo $check_detail_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FeedbackFlash::check_result_detail_html() escapes every text fragment and closed Activity URL. ?></p>
			<?php } else { ?>
				<?php if ( null !== $message_html ) { ?>
					<p><?php echo $message_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every interpolated URL and text fragment inside is escaped with esc_url() and esc_html*(). ?></p>
				<?php } else { ?>
					<p><?php echo esc_html( $message ); ?></p>
				<?php } ?>
				<?php if ( '' !== $check_detail_html ) { ?>
					<p><?php echo $check_detail_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FeedbackFlash::check_result_detail_html() escapes every text fragment and closed Activity URL. ?></p>
				<?php } ?>
			<?php } ?>
			<?php if ( $review ) { ?>
				<?php
				$review_guidance = 'installed_but_unmanaged' === $code || null === $status
					? ( 'theme' === $type
						? __( 'Inspect the installed version, activation state and Booster management before using Connect an installed theme or retrying.', 'ran-booster' )
						: ( 'plugin' === $type
							? __( 'Inspect the installed version, activation state and Booster management before using Connect an installed plugin or retrying.', 'ran-booster' )
							: __( 'Inspect the installed version, activation state and Booster management before using Connect an installed plugin or Connect an installed theme, or retrying.', 'ran-booster' ) ) )
					: __( 'Inspect the installed version, activation state and Booster management before retrying.', 'ran-booster' );
				?>
				<p><?php echo esc_html( $review_guidance ); ?></p>
			<?php } ?>
		</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( substr( $tone, 7 ) ); ?>
			<?php if ( ! $successful && $this->is_diagnostic_code( $code ) ) { ?>
				<?php $this->render_failure_help( $code, $message, $reason, $detail ); ?>
			<?php } ?>
		</div>
		<?php
	}

	public function switch_fallback_message( string $reason, string $skipped_version ): string {
		if ( '' === $reason ) {
			return '';
		}
		$explanation = match ( $reason ) {
			'digest_missing', 'package_asset_missing', 'package_asset_ambiguous', 'release_incompatible' => $this->preflight_failure_message( 'release_unavailable', $reason, $skipped_version ),
			'release_identity_mismatch' => __( 'The ZIP’s folder or main file does not match this package.', 'ran-booster' ),
			'package_header_missing' => $this->preflight_failure_message( 'release_header_missing' ),
			'package_header_invalid' => $this->preflight_failure_message( 'release_header_invalid' ),
			'package_archive_unreadable' => $this->preflight_failure_message( 'release_archive_unreadable' ),
			default => $this->diagnostic_message( $reason, default_message: __( 'Booster could not validate that release.', 'ran-booster' ) ),
		};
		if ( '' === $skipped_version ) {
			return sprintf(
				/* translators: %s: reason the newer release was skipped. */
				__( 'A newer release was skipped. %s', 'ran-booster' ),
				$explanation
			);
		}
		return sprintf(
			/* translators: 1: skipped release version, 2: reason it was skipped. */
			__( 'Release %1$s was skipped. %2$s', 'ran-booster' ),
			$skipped_version,
			$explanation
		);
	}

	public static function is_return_branch_field_error_code( string $code ): bool {
		return in_array(
			$code,
			array(
				'invalid_branch',
				'provider_reference_unavailable',
				'package_type_mismatch',
			),
			true
		);
	}

	private function extract_return_branch_field_error( string $operation_notice_html ): string {
		if ( '' === $operation_notice_html || ! str_contains( $operation_notice_html, 'data-ran-booster-return-branch-error-code="' ) ) {
			return '';
		}
		if ( 1 !== preg_match( '/data-ran-booster-ui-notice-content[^>]*>\s*<p>([^<]+)<\/p>/s', $operation_notice_html, $matches ) ) {
			return '';
		}

		return trim( html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public function preflight_failure_message( string $code, string $reason = '', string $detail = '' ): string {
		return $this->result_message( $code, false, '', '', null, $reason, $detail );
	}

	private function linked_switch_result_html(
		string $code,
		bool $successful,
		string $type,
		string $identifier,
		string $reload_url,
		string $provider_code = '',
		?string $credential_id = null,
		?ProviderTabLinks $links = null
	): ?string {
		if ( 'switch_not_confirmed' === $code ) {
			if ( '' === $reload_url && '' !== $identifier && in_array( $type, array( 'plugin', 'theme' ), true ) ) {
				$reload_url = add_query_arg(
					array(
						'page'    => 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes',
						'package' => $identifier,
					),
					is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
				);
			}
			$label = esc_html__( 'Reload this page', 'ran-booster' );
			$link  = '' !== $reload_url
				? '<a href="' . esc_url( $reload_url ) . '">' . $label . '</a>'
				: $label;

			return sprintf(
				/* translators: %s: link to reload the package settings page. */
				esc_html__( 'Booster hasn\'t confirmed the switch yet. %s to check.', 'ran-booster' ),
				$link
			);
		}

		if ( ! $successful && in_array( $code, array( 'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' ), true ) ) {
			$credential_link = ProviderTabLinks::credential_link( $links, $provider_code, $credential_id );
			if ( null !== $credential_link ) {
				$link = '<a href="' . esc_url( $credential_link['url'] ) . '">' . esc_html__( 'saved credential', 'ran-booster' ) . '</a>';

				return sprintf(
					/* translators: %s: link to the Git provider's Credentials page. */
					esc_html__( 'The Git provider rejected access to this repository. Check the %s and try again.', 'ran-booster' ),
					$link
				);
			}
		}

		return null;
	}

	private function result_message( string $code, bool $successful, string $type, string $channel, ?ReleaseTrackingStatus $status, string $reason = '', string $detail = '' ): string {
		if ( ! $successful && $this->is_diagnostic_code( $code ) ) {
			return $this->diagnostic_message( $code, $reason, $detail );
		}

		return match ( $code ) {
			'release_repository_conflict',
			'repository_release_owner_exists' => __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' ),
			'chosen_installed' => __( 'The chosen release was installed.', 'ran-booster' ),
			'chosen_installed_manual_set' => __( 'The chosen release was installed. Updates are set to Manual.', 'ran-booster' ),
			'confirmation_changed' => __( 'The release or installed version changed. Inspect the release again.', 'ran-booster' ),
			'confirmation_changed_manual_set' => __( 'The release or installed version changed. Inspect the release again. Updates stayed on Manual.', 'ran-booster' ),
			'install_refused_manual_set' => __( 'The chosen release was not installed. Updates stayed on Manual.', 'ran-booster' ),
			'install_failed_manual_set' => __( 'The install request could not be completed. Review installed packages before retrying because the final state was not reported. Updates stayed on Manual.', 'ran-booster' ),
			'chosen_forced_off' => __( 'Updates are turned off by this site\'s configuration. No settings were changed.', 'ran-booster' ),
			'chosen_blocked' => __( 'Resolve the repository notice above before installing a release. No settings were changed.', 'ran-booster' ),
			'chosen_ineligible' => __( 'The installed plugin or theme identity is not eligible for published release tracking. No settings were changed.', 'ran-booster' ),
			'chosen_self_target' => __( 'Booster itself cannot be installed from this picker. Use WordPress Updates instead. No settings were changed.', 'ran-booster' ),
			'chosen_native_offer' => __( 'This release is the update WordPress offers, so it installs as an update. No settings were changed.', 'ran-booster' ),
			'chosen_older_manual_required' => __( 'Older releases need Updates set to Manual. No settings were changed.', 'ran-booster' ),
			'chosen_lock_unavailable' => __( 'The WordPress package updater lock is busy. Wait for any running update or deployment to finish, then try again. No settings were changed.', 'ran-booster' ),
			'installed' => __( 'The published release was installed and is now managed by Booster. WordPress activation was not changed.', 'ran-booster' ),
			'connected' => 'theme' === $type
				? __( 'Theme connected. Booster replaced its files with the published release. WordPress activation was not changed.', 'ran-booster' )
				: __( 'Plugin connected. Booster replaced its files with the published release. WordPress activation was not changed.', 'ran-booster' ),
			'connected_unchanged' => 'theme' === $type
				? __( 'Theme connected with updates disabled. Its files were not changed.', 'ran-booster' )
				: __( 'Plugin connected with updates disabled. Its files were not changed.', 'ran-booster' ),
			'connect_ineligible' => 'theme' === $type
				? __( 'This theme can\'t be connected to this release. No files were changed. Refresh the page and try again.', 'ran-booster' )
				: __( 'This plugin can\'t be connected to this release. No files were changed. Refresh the page and try again.', 'ran-booster' ),
			'connect_not_confirmed' => __( 'Confirm that Booster should replace the installed files. No files were changed.', 'ran-booster' ),
			'connect_release_older' => __( 'This release is older than what\'s installed. Connecting replaces the code but cannot roll back database changes. Have a recent database backup ready. No files were changed.', 'ran-booster' ),
			'working_copy_policy_required' => __( 'A working copy connects with Updates set to Disabled. No files were changed.', 'ran-booster' ),
			'release_enabled' => $this->switch_enabled_message( $status ),
			'switch_failed_unchanged' => $this->switch_failed_unchanged_message( $type, $status ),
			'switch_superseded' => __( 'This switch result no longer matches the current package settings. Review the current source and installed version.', 'ran-booster' ),
			'switch_not_confirmed' => __( 'Booster hasn\'t confirmed the switch yet. Reload this page to check.', 'ran-booster' ),
			'switch_check_recent' => __( 'Checked just now. Showing the last check result.', 'ran-booster' ),
			'policy_disabled' => __( 'Updates are disabled for this package. Set Updates to Manual to switch.', 'ran-booster' ),
			'policy_forced_off' => __( 'Updates are turned off by this site\'s configuration, so this package can\'t switch to releases.', 'ran-booster' ),
			'release_selection_changed' => __( 'The selected release changed or your confirmation expired. Choose Use releases to open a new confirmation.', 'ran-booster' ),
			'release_older' => __( 'This release is older than what\'s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' ),
			'release_channel_changed',
			'branch_restored' => FeedbackFlash::release_operation_success( $code ) ?? '',
			'release_channel_current' => sprintf(
				/* translators: 1: package type, 2: release track. */
				__( 'This %1$s is already using the %2$s release track. No settings were changed.', 'ran-booster' ),
				( 'theme' === $type ? __( 'theme', 'ran-booster' ) : __( 'plugin', 'ran-booster' ) ),
				$this->release_track_label( $channel )
			),
			'release_current',
			'release_update_available' => $this->refreshed_result_message( $status ),
			'refresh_unchecked',
			'refresh_failed',
			'refresh_skipped_disabled',
			'refresh_skipped_forced_off',
			'refresh_recent',
			'refresh_newer_while_off',
			'refresh_current_while_off',
			'refresh_rejected',
			'refresh_rate_limited',
			'refresh_check_failed' => FeedbackFlash::check_result( $code, $detail )[1] ?? '',
			'source_changed' => __( 'Package settings changed after this browser page was opened. Refresh the page, review the current settings, then try again.', 'ran-booster' ),
			'lock_unavailable' => __( 'The WordPress package updater lock blocked the switch to Branch. Wait for any running update or deployment to finish, then choose Use branch again. If the lock remains, ask your site administrator to check for an interrupted update.', 'ran-booster' ),
			'branch_switch_unavailable' => __( 'Booster could not verify the switch to Branch. Reload this page to check the current source. If the problem continues, ask your site administrator to check Booster’s storage.', 'ran-booster' ),
			'invalid_branch' => __( 'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.', 'ran-booster' ),
			'branch_selection_changed' => __( 'The branch build or installed version changed, or your confirmation expired. Choose Use branch to open a new confirmation.', 'ran-booster' ),
			'downgrade_blocked' => __( 'This branch version is older than what\'s installed. Confirm the older branch build before switching.', 'ran-booster' ),
			'provider_unavailable' => __( 'The Git provider or its branch archive support is unavailable. No files were changed.', 'ran-booster' ),
			'provider_reference_unavailable' => __( 'Branch not found in the repository. Check the branch name and try again.', 'ran-booster' ),
			'provider_repository_changed' => __( 'The live repository no longer matches the saved repository identity. No files were changed.', 'ran-booster' ),
			'provider_repository_missing' => __( 'The configured repository could not be found on the Git provider. No files were changed.', 'ran-booster' ),
			'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' => __( 'The Git provider rejected access to this repository. Check the saved credential and try again.', 'ran-booster' ),
			'provider_failed' => __( 'The Git provider could not supply the branch archive. Try again.', 'ran-booster' ),
			'archive_download_failed', 'archive_integrity_failed', 'archive_zip_invalid', 'archive_layout_invalid', 'archive_path_unsafe', 'archive_path_collision', 'archive_entry_invalid', 'archive_entry_limit', 'archive_encrypted', 'archive_entry_unsupported', 'archive_compressed_too_large', 'archive_expanded_too_large', 'archive_url_invalid', 'archive_revision_invalid', 'archive_cleanup_failed', 'archive_limit_invalid' => __( 'The branch archive failed Booster’s safety and integrity checks. No files were changed.', 'ran-booster' ),
			'package_type_mismatch' => match ( $type ) {
				'theme' => __( 'The selected branch holds a plugin, not a theme. Check the branch and subdirectory. No files were changed.', 'ran-booster' ),
				'plugin' => __( 'The selected branch holds a theme, not a plugin. Check the branch and subdirectory. No files were changed.', 'ran-booster' ),
				default => __( 'The selected branch does not contain a compatible installable build for this package. No files were changed.', 'ran-booster' ),
			},
			'package_subdirectory_missing', 'package_plugin_missing', 'package_theme_missing', 'package_multiple_plugins', 'package_identity_mismatch', 'package_header_missing', 'package_header_unreadable', 'package_version_missing', 'package_version_invalid', 'package_compatibility_invalid', 'package_requires_newer_php', 'package_requires_newer_wordpress', 'package_single_file_unsupported' => __( 'The selected branch does not contain a compatible installable build for this package. No files were changed.', 'ran-booster' ),
			'deployment_zip_extension_missing', 'deployment_filesystem_unsupported', 'deployment_directory_unwritable', 'deployment_disk_space_low', 'deployment_maintenance_active', 'policy_blocked' => __( 'This site could not prepare the branch installation. No files were changed.', 'ran-booster' ),
			'source_paused' => __( 'Updates are paused by a site setting. No files were changed.', 'ran-booster' ),
			'target_already_uses_ran_updater' => __( 'This package already registers its own release updater. Use one release owner only.', 'ran-booster' ),
			'forbidden' => __( 'You are not authorized to perform this published release operation. No package was installed or adopted.', 'ran-booster' ),
			'unsupported_provider' => __( 'Published releases are not available for this Git provider. Use Branch tracking instead.', 'ran-booster' ),
			'invalid_request' => __( 'The published release request was invalid. No package was installed or adopted. Reload and try again.', 'ran-booster' ),
			'service_unavailable' => __( 'Published release controls are temporarily unavailable. No package settings were changed. No package was installed.', 'ran-booster' ),
			'package_already_exists' => __( 'That plugin or theme is already installed or managed. No package was overwritten.', 'ran-booster' ),
			'operation_in_progress' => __( 'Another deployment is still running or needs attention. No package was installed.', 'ran-booster' ),
			'installed_but_unmanaged' => __( 'A package is present, but Booster did not establish management for it.', 'ran-booster' ),
			'management_state_uncertain',
			'wordpress_uncertain' => __( 'Booster could not confirm the final installation or management state.', 'ran-booster' ),
			'installation_cleanup_failed' => __( 'Booster could not confirm the installation or management state after finalization failed.', 'ran-booster' ),
			'wordpress_refused',
			'wordpress_failed',
			'wordpress_restored',
			'operation_mismatch' => __( 'WordPress did not install the selected published release, and Booster did not adopt it.', 'ran-booster' ),
			'install_failed' => __( 'The install request could not be completed. Review installed packages before retrying because the final state was not reported.', 'ran-booster' ),
			'no_releases' => __( 'No eligible published release is available for the selected track. No package was installed.', 'ran-booster' ),
			'release_invalid' => __( 'The selected release does not satisfy the selected track requirements. No package was installed.', 'ran-booster' ),
			'release_changed' => __( 'The release changed after it was inspected. No package was installed. Use Check releases and try again.', 'ran-booster' ),
			'rate_limited' => ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) ),
			'lookup_rate_limited' => trim(
				ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) )
				. ' '
				. __( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' )
			),
			'version_comparison_unavailable' => __( 'Booster could not compare the installed version with the published release version. No package was installed.', 'ran-booster' ),
			'unable_to_check' => $this->unable_to_check_message( $reason, $detail ),
			default => $successful
				? __( 'The published release operation completed.', 'ran-booster' )
				: __( 'The published release operation could not be completed.', 'ran-booster' ),
		};
	}

	private function switch_enabled_message( ?ReleaseTrackingStatus $status ): string {
		$version = null !== $status ? $this->bounded_string( $status->installed_version(), 64 ) : '';

		$message = '' !== $version
			/* translators: %s: installed release version. */
			? sprintf( __( 'Switched to releases. Version %s is installed.', 'ran-booster' ), $version )
			: __( 'Switched to releases.', 'ran-booster' );
		return null !== $status && 'manual' === $status->deployment_policy()
			? $message . ' ' . __( 'Updates are set to Manual. You choose when to install the next release.', 'ran-booster' )
			: $message;
	}

	private function switch_failed_unchanged_message( string $type, ?ReleaseTrackingStatus $status ): string {
		$version = null !== $status ? $this->bounded_string( $status->installed_version(), 64 ) : '';
		if ( 'theme' === $type ) {
			return '' !== $version
				/* translators: %s: currently installed version. */
				? sprintf( __( 'Install couldn\'t complete before any files changed. This theme is still on Branch, version %s. Choose Use releases to try again.', 'ran-booster' ), $version )
				: __( 'Install couldn\'t complete before any files changed. This theme is still on Branch. Choose Use releases to try again.', 'ran-booster' );
		}

		return '' !== $version
			/* translators: %s: currently installed version. */
			? sprintf( __( 'Install couldn\'t complete before any files changed. This plugin is still on Branch, version %s. Choose Use releases to try again.', 'ran-booster' ), $version )
			: __( 'Install couldn\'t complete before any files changed. This plugin is still on Branch. Choose Use releases to try again.', 'ran-booster' );
	}

	private function diagnostic_message( string $code, string $reason = '', string $detail = '', ?string $default_message = null ): string {
		$code = $this->normalize_diagnostic_code( $code );
		if ( 'release_unavailable' === $code ) {
			return match ( $reason ) {
				'no_releases' => __( 'No eligible releases were found in this search.', 'ran-booster' ),
				'digest_missing' => __( 'The release ZIP has no published digest.', 'ran-booster' ),
				'package_asset_missing' => '' !== $detail
					/* translators: %s: release tag, for example v1.2.0. */
					? sprintf( __( 'Release %s has no .zip package asset.', 'ran-booster' ), $detail )
					: __( 'The published release has no .zip package asset.', 'ran-booster' ),
				'package_asset_ambiguous' => '' !== $detail
					/* translators: %s: release tag, for example v1.2.0. */
					? sprintf( __( 'Release %s has more than one .zip package asset.', 'ran-booster' ), $detail )
					: __( 'The published release has more than one .zip package asset.', 'ran-booster' ),
				'release_incompatible' => __( 'A published release was found, but it does not have exactly one package ZIP, or its header or Update URI does not match.', 'ran-booster' ),
				'package_type_mismatch' => DeploymentOutcomeMessage::for_code( 'package_type_mismatch' ),
				'download_digest_mismatch',
				'package_archive_unreadable',
				'package_archive_size_invalid',
				'package_archive_too_large',
				'package_archive_path_unsafe',
				'package_archive_path_duplicate',
				'package_archive_root_invalid',
				'package_archive_entry_limit',
				'package_header_missing',
				'package_header_invalid',
				'package_header_ambiguous',
				'package_update_uri_missing',
				'package_update_uri_invalid',
				'package_compatibility_invalid',
				'release_version_mismatch',
				'release_version_invalid' => $this->diagnostic_message( $reason ),
				default => __( 'Booster could not confirm an eligible published release for this track.', 'ran-booster' ),
			};
		}
		if ( 'invalid_release_assets' === $code && 'release_identity_mismatch' === $reason && '' !== $detail ) {
			/* translators: %s: package folder and main file name found in the ZIP, for example example/example.php. */
			return sprintf( __( 'The ZIP’s folder or main file (%s) does not match this package.', 'ran-booster' ), $detail );
		}
		$outcome_code = $this->native_failure_outcome_code( $code );
		if ( null !== $outcome_code ) {
			return DeploymentOutcomeMessage::for_code( $outcome_code );
		}

		return match ( $code ) {
			'release_repository_conflict',
			'repository_release_owner_exists' => __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' ),
			'subdirectory_not_supported' => __( 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.', 'ran-booster' ),
			'release_configuration_invalid',
			'target_registration_failed' => __( 'This package uses retired published-release settings, so Booster could not start its release checker. Return it to Branch, then validate and switch it back to Published releases.', 'ran-booster' ),
			'release_version_mismatch' => __( 'Release version mismatch — check published releases.', 'ran-booster' ),
			'release_header_missing' => __( 'The published package is missing its WordPress version header.', 'ran-booster' ),
			'package_header_missing' => __( 'The published package is missing a required WordPress plugin or theme header.', 'ran-booster' ),
			'release_header_invalid' => __( 'The published package has an invalid WordPress version header.', 'ran-booster' ),
			'package_header_invalid' => __( 'The published package has an invalid WordPress plugin or theme header.', 'ran-booster' ),
			'release_archive_unreadable',
			'package_archive_unreadable' => __( 'The published release archive could not be inspected.', 'ran-booster' ),
			'invalid_release_assets' => __( 'The published release assets could not be validated.', 'ran-booster' ),
			'preflight_unavailable' => match ( true ) {
				'operation_in_progress' === $reason => __( 'Another deployment is still running or needs attention. No package was installed.', 'ran-booster' ),
				in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) => ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) ),
				in_array( $reason, ProviderFailure::REQUEST_REASONS, true ) => ( new ProviderFailure( $reason ) )->message(),
				default => __( 'Published release validation is temporarily unavailable.', 'ran-booster' ),
			},
			'release_runtime_unavailable' => __( 'This server cannot currently run the published-release validator.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'The published ZIP is missing the required Update URI header.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'The published ZIP’s Update URI does not match its configured repository.', 'ran-booster' ),
			'package_compatibility_missing',
			'package_compatibility_invalid' => __( 'The published release is not compatible with this WordPress site.', 'ran-booster' ),
			'download_digest_mismatch' => __( 'The downloaded ZIP does not match the published digest.', 'ran-booster' ),
			'download_size_mismatch' => __( 'The downloaded ZIP does not match the published size.', 'ran-booster' ),
			'archive_php_requirement_incompatible' => __( 'The release ZIP requires a different PHP version.', 'ran-booster' ),
			'archive_wordpress_requirement_incompatible' => __( 'The release ZIP requires a different WordPress version.', 'ran-booster' ),
			'package_zip_extension_unavailable' => __( 'This server cannot inspect ZIP packages because its ZIP extension is unavailable.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'The downloaded release ZIP size does not match the size reported by the release.', 'ran-booster' ),
			'package_archive_too_large' => __( 'The published ZIP exceeds the maximum allowed size.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'The published ZIP contains an unsafe file path.', 'ran-booster' ),
			'package_archive_path_duplicate',
			'package_archive_entry_duplicate' => __( 'The published ZIP contains duplicate file paths.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'The published ZIP does not have a single top-level package folder.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'The published ZIP exceeds the maximum allowed number of files.', 'ran-booster' ),
			'package_header_ambiguous' => __( 'The published ZIP contains multiple or duplicate WordPress package headers.', 'ran-booster' ),
			'release_version_invalid' => __( 'The published release tag does not contain a valid package version.', 'ran-booster' ),
			// Grouped operator-actionable buckets for the 35 github_updater_* status and registration codes (#1134).
			'github_updater_installed_header_missing' => __( 'The installed plugin or theme is missing a required header (such as Version or Update URI).', 'ran-booster' ),
			'github_updater_installed_update_uri_mismatch' => __( 'The installed package Update URI header does not match its configured repository.', 'ran-booster' ),
			'github_updater_installed_header_ambiguous',
			'github_updater_installed_header_invalid' => __( 'The installed plugin or theme header is invalid or ambiguous.', 'ran-booster' ),
			'github_updater_installed_requirement_incompatible' => __( 'This site does not meet the PHP or WordPress version required by the installed package header.', 'ran-booster' ),
			'github_updater_installed_file_invalid',
			'github_updater_installed_file_missing',
			'github_updater_installed_file_unreadable',
			'github_updater_installed_file_not_regular',
			'github_updater_installed_file_symlink',
			'github_updater_installed_file_outside_root',
			'github_updater_installed_file_root_ambiguous',
			'github_updater_installed_file_changed',
			'github_updater_plugin_root_level_unsupported',
			'github_updater_theme_header_file_invalid',
			'github_updater_theme_nested_identity_unsupported' => __( 'The installed package files or folder layout do not meet WordPress release-update requirements.', 'ran-booster' ),
			'github_updater_declaration_invalid',
			'github_updater_provider_code_invalid',
			'github_updater_repository_locator_invalid',
			'github_updater_repository_identity_invalid',
			'github_updater_release_channel_invalid',
			'github_updater_update_policy_invalid',
			'github_updater_credential_resolver_invalid',
			'github_updater_maximum_artifact_bytes_invalid' => __( 'This package’s saved release configuration or site download limit is invalid.', 'ran-booster' ),
			'github_updater_unsupported_provider',
			'github_updater_target_declaration_conflict',
			'github_updater_target_composition_failed' => __( 'The release updater could not attach to this package’s Git provider or target.', 'ran-booster' ),
			'github_updater_release_incompatible' => __( 'A published release was found, but its ZIP asset, folder layout, version or Update URI does not match this package.', 'ran-booster' ),
			'github_updater_activation_boundary_missed',
			'github_updater_runtime_environment_invalid',
			'github_updater_runtime_selection_inactive',
			'github_updater_runtime_load_failed',
			'github_updater_runtime_handoff_invalid',
			'github_updater_protocol_conflict_inactive',
			'github_updater_status_unavailable' => __( 'Booster’s published-release runtime is inactive or unavailable for this package.', 'ran-booster' ),
			default => $default_message ?? __( 'Published release status needs attention.', 'ran-booster' ),
		};
	}

	private function is_diagnostic_code( string $code ): bool {
		if ( in_array( $code, array( 'release_repository_conflict', 'repository_release_owner_exists', 'release_changed', 'release_selection_changed', 'release_invalid', 'release_older', 'package_already_exists', 'package_type_mismatch' ), true ) ) {
			return false;
		}
		$normalized = $this->normalize_diagnostic_code( $code );
		return str_starts_with( $normalized, 'package_' )
			|| str_starts_with( $normalized, 'release_' )
			|| str_starts_with( $normalized, 'github_updater_' )
			|| null !== $this->native_failure_outcome_code( $normalized )
			|| in_array( $normalized, array( 'invalid_release_assets', 'preflight_unavailable', 'subdirectory_not_supported', 'target_registration_failed', 'download_digest_mismatch', 'download_size_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ), true );
	}

	/**
	 * Normalize bare native release-updater codes onto their canonical single-source diagnostic keys.
	 */
	private function normalize_diagnostic_code( string $code ): string {
		return match ( $code ) {
			'installed_file_changed',
			'installed_file_missing',
			'installed_file_not_regular',
			'installed_file_outside_root',
			'installed_file_symlink',
			'installed_file_unreadable',
			'installed_header_ambiguous',
			'installed_header_invalid',
			'installed_header_missing',
			'installed_requirement_incompatible',
			'installed_update_uri_mismatch' => 'github_updater_' . $code,
			'archive_header_duplicate' => 'package_header_ambiguous',
			'archive_update_uri_mismatch' => 'package_update_uri_invalid',
			'archive_version_mismatch' => 'release_version_mismatch',
			default => $code,
		};
	}

	/**
	 * Map native release-updater failure codes onto their single-source DeploymentOutcomeMessage buckets.
	 */
	private function native_failure_outcome_code( string $code ): ?string {
		return match ( $code ) {
			'acquisition_failed',
			'acquisition_identity_invalid' => 'archive_download_failed',
			'archive_changed_before_extraction',
			'binding_fence_lost',
			'remote_release_changed' => 'deployment_snapshot_changed',
			'archive_encrypted' => 'archive_encrypted',
			'archive_entry_limit' => 'archive_entry_limit',
			'archive_entry_unreadable',
			'archive_unreadable' => 'archive_zip_invalid',
			'archive_file_identity_mismatch',
			'archive_metadata_identity_mismatch',
			'runtime_package_identity_invalid',
			'staged_package_identity_invalid' => 'package_identity_mismatch',
			'archive_header_missing' => 'package_header_missing',
			'archive_header_unreadable' => 'package_header_unreadable',
			'archive_path_duplicate' => 'archive_path_collision',
			'archive_path_unsafe' => 'archive_path_unsafe',
			'archive_root_mismatch' => 'archive_layout_invalid',
			'archive_size_limit' => 'archive_expanded_too_large',
			'archive_target_policy_invalid',
			'policy_blocked' => 'policy_blocked',
			'archive_zip_extension_unavailable' => 'deployment_zip_extension_missing',
			'descriptor_admission_rejected',
			'outcome_uncertain',
			'runtime_liveness_lost',
			'unverified_install_result' => 'restoration_uncertain',
			'target_is_working_copy' => 'target_is_working_copy',
			'unverified_pre_download',
			'unverified_pre_download_result',
			'unverified_pre_install' => 'worker_stopped',
			default => null,
		};
	}

	private function diagnostic_action( string $code, string $reason = '', string $detail = '' ): string {
		$code = $this->normalize_diagnostic_code( $code );
		if ( 'release_unavailable' === $code ) {
			return match ( $reason ) {
				'digest_missing' => __( 'Publish the release ZIP again so its digest is available, then use Check releases.', 'ran-booster' ),
				'no_releases' => __( 'Review the release picker for skipped releases and the selected track, then use Check releases.', 'ran-booster' ),
				'package_asset_missing' => __( 'Attach exactly one .zip package to the release, then use Check releases.', 'ran-booster' ),
				'package_asset_ambiguous' => __( 'Keep exactly one .zip package on the release, then use Check releases.', 'ran-booster' ),
				'release_incompatible' => __( 'Make sure the release has exactly one package ZIP asset, and that its plugin or theme header and Update URI match this repository. Then use Check releases.', 'ran-booster' ),
				'package_type_mismatch' => __( 'Attach a plugin ZIP for a plugin repository or a theme ZIP for a theme repository, then use Check releases.', 'ran-booster' ),
				'download_digest_mismatch',
				'package_archive_unreadable',
				'package_archive_size_invalid',
				'package_archive_too_large',
				'package_archive_path_unsafe',
				'package_archive_path_duplicate',
				'package_archive_root_invalid',
				'package_archive_entry_limit',
				'package_header_missing',
				'package_header_invalid',
				'package_header_ambiguous',
				'package_update_uri_missing',
				'package_update_uri_invalid',
				'package_compatibility_invalid',
				'release_version_mismatch',
				'release_version_invalid' => $this->diagnostic_action( $reason ),
				default => __( 'Publish a release for the selected Stable or Preview track, make sure it has one package ZIP whose header and Update URI match this repository, then use Check releases.', 'ran-booster' ),
			};
		}

		if ( 'invalid_release_assets' === $code && 'release_identity_mismatch' === $reason && '' !== $detail ) {
			return __( 'Publish a ZIP whose folder and main file name match this package, then use Check releases.', 'ran-booster' );
		}

		return match ( $code ) {
			'release_repository_conflict',
			'repository_release_owner_exists' => __( 'Stop managing the other packages in Booster before switching this package to releases. Their files can stay installed.', 'ran-booster' ),
			'subdirectory_not_supported' => __( 'Return the package to Branch to keep its configured repository subdirectory.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'Add the exact Update URI: https://github.com/owner/repo line to the main plugin file or theme style.css, publish a new release ZIP, then use Check releases.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'Change the Update URI header in the main plugin file or theme style.css to match this repository (Update URI: https://github.com/owner/repo), publish a new release ZIP, then use Check releases.', 'ran-booster' ),
			'download_digest_mismatch',
			'download_size_mismatch' => __( 'Check the uploaded ZIP on the release, then use Check releases to get a fresh offer.', 'ran-booster' ),
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
			'package_compatibility_missing',
			'package_compatibility_invalid' => __( 'Publish a package whose WordPress and PHP compatibility headers include this site, or choose a compatible release track.', 'ran-booster' ),
			'release_version_mismatch' => __( 'Align the packaged WordPress Version header with the release tag, publish a corrected ZIP, then use Check releases.', 'ran-booster' ),
			'release_version_invalid' => __( 'Publish the release under a valid version tag (for example v1.2.0) with a matching packaged Version header, then use Check releases.', 'ran-booster' ),
			'package_archive_unreadable',
			'release_archive_unreadable' => __( 'Rebuild and upload a valid, readable release .zip asset, then use Check releases.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'Verify the published release ZIP asset is intact and not truncated or corrupted, re-upload it if needed, then use Check releases.', 'ran-booster' ),
			'package_archive_too_large' => __( 'Reduce the release ZIP size by removing unneeded files so it fits within the allowed limit, re-upload the asset, then use Check releases.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'Rebuild the release ZIP without symlinks, absolute paths, or parent-directory segments (..), re-upload the asset, then use Check releases.', 'ran-booster' ),
			'package_archive_path_duplicate',
			'package_archive_entry_duplicate' => __( 'Rebuild the release ZIP without duplicate or case-colliding file paths, re-upload the asset, then use Check releases.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'Repackage the release ZIP so all package files live inside a single matching top-level directory, re-upload the asset, then use Check releases.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'Reduce the number of files packaged in the release ZIP (for example by excluding development or build files), re-upload the asset, then use Check releases.', 'ran-booster' ),
			'release_header_missing',
			'release_header_invalid' => __( 'Correct the plugin or theme header in the distributable ZIP, publish a new release asset, then recheck.', 'ran-booster' ),
			'package_header_missing' => __( 'Add the required WordPress plugin or theme header fields (such as Plugin Name or Theme Name and Version) to the main plugin file or theme style.css in the distributable ZIP, publish a new release asset, then use Check releases.', 'ran-booster' ),
			'package_header_invalid' => __( 'Fix malformed WordPress plugin or theme header values (such as Version, Template, or compatibility fields) in the main plugin file or theme style.css, publish a new release ZIP, then use Check releases.', 'ran-booster' ),
			'package_header_ambiguous' => __( 'Remove extra header files or duplicate header declarations so the distributable ZIP declares one unambiguous plugin or theme header, publish a new release asset, then use Check releases.', 'ran-booster' ),
			'release_runtime_unavailable',
			'package_zip_extension_unavailable',
			'archive_zip_extension_unavailable' => __( 'Enable the PHP ZIP extension and confirm temporary-file storage is writable on this server, then retry.', 'ran-booster' ),
			'release_configuration_invalid',
			'target_registration_failed' => __( 'Return the package to Branch, verify its repository settings, then validate and switch it back to Published releases.', 'ran-booster' ),
			'github_updater_installed_header_missing' => __( 'Check that the main plugin file or theme style.css declares a valid Plugin Name or Theme Name, Version and Update URI header, deploy the corrected package, then run Check now.', 'ran-booster' ),
			'github_updater_installed_update_uri_mismatch' => __( 'Add or update the exact Update URI: https://github.com/owner/repo line in the main plugin file or theme style.css, deploy the corrected package, then run Check now.', 'ran-booster' ),
			'github_updater_installed_header_ambiguous',
			'github_updater_installed_header_invalid' => __( 'Ensure the package has one valid Plugin Name or Theme Name, Version and Update URI header in its main plugin file or theme style.css, then run Check now.', 'ran-booster' ),
			'github_updater_installed_requirement_incompatible' => __( 'Update this site’s PHP or WordPress version to meet Requires PHP and Requires at least, or install a compatible package version, then run Check now.', 'ran-booster' ),
			'github_updater_installed_file_invalid',
			'github_updater_installed_file_missing',
			'github_updater_installed_file_unreadable',
			'github_updater_installed_file_not_regular',
			'github_updater_installed_file_symlink',
			'github_updater_installed_file_outside_root',
			'github_updater_installed_file_root_ambiguous',
			'github_updater_installed_file_changed',
			'github_updater_plugin_root_level_unsupported',
			'github_updater_theme_header_file_invalid',
			'github_updater_theme_nested_identity_unsupported' => __( 'Verify the plugin or theme is installed as regular readable files inside its own directory under wp-content/plugins/ or wp-content/themes/ (no symlinks or loose root-level plugin files), then run Check now.', 'ran-booster' ),
			'github_updater_declaration_invalid',
			'github_updater_provider_code_invalid',
			'github_updater_repository_locator_invalid',
			'github_updater_repository_identity_invalid',
			'github_updater_release_channel_invalid',
			'github_updater_update_policy_invalid',
			'github_updater_credential_resolver_invalid',
			'github_updater_maximum_artifact_bytes_invalid' => __( 'Check this package’s repository, credential, release track and RAN_BOOSTER_MAX_DOWNLOAD_BYTES setting, or switch the package to Branch and back to Published releases.', 'ran-booster' ),
			'github_updater_unsupported_provider',
			'github_updater_target_declaration_conflict',
			'github_updater_target_composition_failed' => __( 'Confirm the GitHub provider is active and no other plugin registers a release updater for this same package, then run Check now.', 'ran-booster' ),
			'github_updater_release_incompatible' => __( 'Confirm the release has one .zip asset whose top-level folder, Version, Update URI, Requires PHP and Requires at least headers match this package, then run Check now.', 'ran-booster' ),
			'github_updater_activation_boundary_missed',
			'github_updater_runtime_environment_invalid',
			'github_updater_runtime_selection_inactive',
			'github_updater_runtime_load_failed',
			'github_updater_runtime_handoff_invalid',
			'github_updater_protocol_conflict_inactive',
			'github_updater_status_unavailable' => __( 'No package-level fix applies here. Review Published release runtime and protocol conflicts in Documentation and Troubleshooting → Installation.', 'ran-booster' ),
			'descriptor_admission_rejected',
			'outcome_uncertain',
			'runtime_liveness_lost',
			'unverified_install_result' => __( 'Inspect the installed plugin or theme version and activation state on Plugins or Themes and review Activity before allowing another update. If it still needs attention, open Troubleshooting with the error code below.', 'ran-booster' ),
			'preflight_unavailable' => 'operation_in_progress' === $reason
				? __( 'Wait for the running deployment to finish or resolve it before switching this package to releases.', 'ran-booster' )
				: __( 'Review the release, repository access and packaged WordPress headers, then retry. If it still fails, open Troubleshooting with the error code below.', 'ran-booster' ),
			default => __( 'Review the release, repository access and packaged WordPress headers, then retry. If it still fails, open Troubleshooting with the error code below.', 'ran-booster' ),
		};
	}

	private function unable_to_check_message( string $reason, string $detail ): string {
		if ( in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) );
		}
		if ( in_array( $reason, ProviderFailure::REQUEST_REASONS, true ) ) {
			return ( new ProviderFailure( $reason ) )->message();
		}

		return __( 'Published releases could not be checked. No package was installed and no package settings were changed.', 'ran-booster' );
	}

	/**
	 * Parse a bounded PRG detail payload (`<retry_at>`, `<retry_at>:<provider>`, or `:<provider>`) back into rate-limit facts.
	 *
	 * @return array{provider:string,retry_at:int|null}|null
	 */
	private function rate_limit_from_detail( string $detail ): ?array {
		if ( '' === $detail ) {
			return null;
		}
		if ( 1 === preg_match( '/\A([1-9][0-9]{0,14})(?::(.*))?\z/D', $detail, $matches ) ) {
			return array(
				'provider' => $matches[2] ?? '',
				'retry_at' => (int) $matches[1],
			);
		}
		if ( str_starts_with( $detail, ':' ) ) {
			return array(
				'provider' => substr( $detail, 1 ),
				'retry_at' => null,
			);
		}

		return null;
	}

	private function refreshed_result_message( ?ReleaseTrackingStatus $status ): string {
		return null === $status
			? __( 'The release check completed, but its version result is unavailable. Review the package status below.', 'ran-booster' )
			: FeedbackFlash::release_checked();
	}

	private function release_status_message( ReleaseTrackingStatus $status, string $offered_version ): string {
		$installed = $this->bounded_string( $status->installed_version(), 64 );
		$latest    = $this->bounded_string( $offered_version, 64 );
		if ( '' !== $latest ) {
			return sprintf(
				/* translators: 1: installed version, 2: available version. */
				__( 'You have version %1$s. An update to version %2$s is available.', 'ran-booster' ),
				'' !== $installed ? $installed : __( 'unknown', 'ran-booster' ),
				$latest
			);
		}

		$message = match ( true ) {
			/* translators: %s is the installed version. */
			'disabled' === $status->deployment_policy() => __( 'Version %s is installed. Updates are off for this package.', 'ran-booster' ),
			/* translators: %s is the installed version. */
			$status->update_available() => __( 'Version %s is installed. WordPress has no current update offer.', 'ran-booster' ),
			/* translators: %s is the installed version. */
			default => __( 'Version %s is installed. No newer eligible release was found.', 'ran-booster' ),
		};
		return sprintf( $message, '' !== $installed ? $installed : __( 'unknown', 'ran-booster' ) );
	}

	/** Render the exact Update URI header copy notice for an ineligible package. */
	private function render_update_uri_remediation( string $package_type, string $expected_update_uri ): void {
		$file_hint = 'theme' === $package_type
			? __( 'Add this line to style.css in the theme header:', 'ran-booster' )
			: __( 'Add this line to the main plugin file header:', 'ran-booster' );
		?>
		<div class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info ran-booster-release-remediation" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info">
			<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php esc_html_e( 'Add this exact header, deploy the corrected package, then check again:', 'ran-booster' ); ?></div>
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php echo esc_html( $file_hint ); ?></p>
				<?php
				$copy_value = 'Update URI: ' . $expected_update_uri;
				$copy_label = __( 'Copy Update URI header', 'ran-booster' );
				include dirname( __DIR__, 3 ) . '/views/copy-displayed-value.php';
				?>
			</div>
			<?php \RAN\Admin\Component\NoticeIcon::print_intent( 'info' ); ?>
		</div>
		<?php
	}

	/** Map a release diagnostic code to its matching Documentation anchor. */
	private function diagnostic_docs_anchor( string $code ): string {
		return match ( $this->normalize_diagnostic_code( $code ) ) {
			'github_updater_activation_boundary_missed',
			'github_updater_runtime_environment_invalid',
			'github_updater_runtime_selection_inactive',
			'github_updater_runtime_load_failed',
			'github_updater_runtime_handoff_invalid',
			'github_updater_protocol_conflict_inactive',
			'github_updater_status_unavailable',
			'runtime_liveness_lost' => 'ran-booster-release-runtime',
			'github_updater_installed_requirement_incompatible',
			'release_runtime_unavailable',
			'package_zip_extension_unavailable',
			'archive_zip_extension_unavailable',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible' => 'ran-booster-requirements',
			'github_updater_installed_file_invalid',
			'github_updater_installed_file_missing',
			'github_updater_installed_file_unreadable',
			'github_updater_installed_file_not_regular',
			'github_updater_installed_file_symlink',
			'github_updater_installed_file_outside_root',
			'github_updater_installed_file_root_ambiguous',
			'github_updater_installed_file_changed',
			'github_updater_plugin_root_level_unsupported',
			'github_updater_theme_header_file_invalid',
			'github_updater_theme_nested_identity_unsupported' => 'ran-booster-package-requirements',
			default => 'ran-booster-release-requirements',
		};
	}

	/** Render the expandable failure remediation panel with targeted Documentation and Troubleshooting links. */
	private function render_failure_help( string $code, string $message = '', string $reason = '', string $detail = '' ): void {
		$admin_base            = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$docs_anchor           = $this->diagnostic_docs_anchor( $code );
		$troubleshooting_panel = in_array( $docs_anchor, array( 'ran-booster-release-runtime', 'ran-booster-requirements' ), true )
			? 'installation'
			: 'logging';
		$troubleshooting_url   = add_query_arg(
			array(
				'page'  => 'ran-booster',
				'tab'   => 'troubleshooting',
				'panel' => $troubleshooting_panel,
			),
			$admin_base
		);
		$troubleshooting_label = 'installation' === $troubleshooting_panel
			? __( 'Open Troubleshooting installation', 'ran-booster' )
			: __( 'Open Troubleshooting', 'ran-booster' );
		$documentation_url     = add_query_arg(
			array(
				'page' => 'ran-booster',
				'tab'  => 'documentation',
			),
			$admin_base
		) . '#' . $docs_anchor;
		?>
		<div data-ran-booster-ui-disclosure="release-failure-help" data-ran-booster-ui-disclosure-density="compact">
		<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure">
			<summary><?php esc_html_e( 'Why this happened and how to fix it', 'ran-booster' ); ?></summary>
			<div data-ran-booster-ui-disclosure-content class="ran-booster-disclosure__body">
			<p><strong><?php esc_html_e( 'What Booster found:', 'ran-booster' ); ?></strong> <?php echo esc_html( '' !== $message ? $message : $this->diagnostic_message( $code, $reason ) ); ?></p>
			<p><strong><?php esc_html_e( 'What to do:', 'ran-booster' ); ?></strong> <?php echo esc_html( $this->diagnostic_action( $code, $reason, $detail ) ); ?></p>
			<p><a href="<?php echo esc_url( $documentation_url ); ?>"><?php esc_html_e( 'Read documentation', 'ran-booster' ); ?></a> · <a href="<?php echo esc_url( $troubleshooting_url ); ?>"><?php echo esc_html( $troubleshooting_label ); ?></a></p>
			<p><strong><?php esc_html_e( 'Technical reason:', 'ran-booster' ); ?></strong> <code><?php echo esc_html( $code ); ?></code></p>
			</div>
		</details></div>
		<?php
	}

	/** @param \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility $eligibility */
	private function eligibility_message( object $eligibility, string $source ): string {
		return match ( $eligibility->code() ) {
			'subdirectory_not_supported' => 'branch' === $source
				? __( 'Published releases require this plugin or theme to be at the repository root. This package can continue using its configured repository subdirectory with Branch deployments.', 'ran-booster' )
				: __( 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.', 'ran-booster' ),
			'missing_update_uri' => __( 'This package header does not declare an Update URI for its configured repository.', 'ran-booster' ),
			'mismatched_update_uri' => __( 'This package header Update URI does not match its configured repository.', 'ran-booster' ),
			'unsupported_provider' => __( 'The Git provider does not support published release tracking.', 'ran-booster' ),
			'invalid_repository' => __( 'The configured repository is invalid.', 'ran-booster' ),
			'target_already_uses_ran_updater' => __( 'This package already registers its own release updater. Use either that updater or Booster published-release tracking, not both.', 'ran-booster' ),
			default => __( 'The installed plugin or theme identity is not eligible for published release tracking.', 'ran-booster' ),
		};
	}

	/** A status failure whose condition the package's own eligibility check already states, in its own sentence. */
	private function eligibility_explains_failure( ReleaseTrackingStatus $status ): bool {
		return match ( $this->normalize_diagnostic_code( $status->failure_code() ) ) {
			'github_updater_installed_header_missing' => 'missing_update_uri' === $status->eligibility()->code(),
			'github_updater_installed_update_uri_mismatch' => 'mismatched_update_uri' === $status->eligibility()->code(),
			default => false,
		};
	}

	/** @param \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility $eligibility */
	private function requires_update_uri_remediation( object $eligibility ): bool {
		return '' !== $eligibility->expected_update_uri()
			&& in_array( $eligibility->code(), array( 'missing_update_uri', 'mismatched_update_uri' ), true );
	}

	/** @phpstan-assert-if-true =PackageDisplayProjection $package */
	private function is_projection( object $package ): bool {
		if ( ! $package instanceof PackageDisplayProjection ) {
			return false;
		}

		return in_array( $package->type(), array( 'plugin', 'theme' ), true )
			&& in_array( $package->source(), array( 'branch', 'release_asset' ), true )
			&& '' !== $package->identifier()
			&& $package->source_revision() > 0;
	}

	private function bounded_string( string $value, int $maximum_bytes ): string {
		if ( strlen( $value ) <= $maximum_bytes ) {
			return $value;
		}

		return function_exists( 'mb_strcut' )
			? mb_strcut( $value, 0, $maximum_bytes, 'UTF-8' )
			: substr( $value, 0, $maximum_bytes );
	}
}
