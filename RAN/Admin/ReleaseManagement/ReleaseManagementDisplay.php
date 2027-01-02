<?php
/**
 * Admin presentation and notice rendering for published release management surfaces.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * @internal Contributes release-specific state and actions to Core-owned package pages.
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 * @phpstan-import-type Candidate from ManagedReleaseBrowserOperations
 * @phpstan-type ReturnConfirmation array{branch:string,commit:string,short_commit:string,branch_version:string,installed_version:string,relationship:'newer'|'same'|'older',version_relationship:'newer'|'same'|'older',is_older:bool,return_nonce:string,confirmed_return_nonce:string}
 * @phpstan-type ReturnLookup array{branch:string,short_commit:string,is_default:bool,message:string}
 * @phpstan-type RepositoryState array{confirm_result?:array{outcome:'current'|'renamed'|'different'|'unavailable',repository?:string,repository_id?:string}|null,persisted_repository_id?:string,stored_deployment_policy?:?string,blocked?:bool,notice_id?:string}
 */
final class ReleaseManagementDisplay {
	public const array ADMIN_POST_ACTIONS = array(
		'enable'           => 'ran_booster_release_enable',
		'refresh'          => 'ran_booster_release_refresh',
		'change_channel'   => 'ran_booster_release_change_channel',
		'return_to_branch' => 'ran_booster_release_return_to_branch',
		'switch_check'     => 'ran_booster_release_switch_check',
	);

	private readonly ReleaseDiagnosticPresenter $diagnostics;

	public function __construct( ?ReleaseDiagnosticPresenter $diagnostics = null ) {
		$this->diagnostics = $diagnostics ?? new ReleaseDiagnosticPresenter();
	}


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
	 * Render release settings or the Switch to releases panel for a validated package display projection.
	 *
	 * @param array<string,string> $nonce_actions
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}}|null $switch_confirmation
	 * @param list<array{version:string,tag:string,prerelease:bool,version_relationship?:string}> $browse_candidates
	 * @param array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null $last_check The stored release check; false when it cannot be read.
	 * @param ReturnConfirmation|null $return_confirmation
	 * @param ReturnLookup|null $return_lookup
	 * @param RepositoryState|null $repository_state
	 * @param StoredSwitchCheckRecord|null $kept_switch_check
	 * @param array<string, mixed>|null $return_branch_list
	 * @param array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>}|null $last_update_outcome
	 */
	public function render_settings(
		object $package,
		?ReleaseTrackingStatus $status,
		string $settings_url,
		string $selected_channel = '',
		array $nonce_actions = array(),
		string $operation_notice_html = '',
		array $repository_conflict = array(),
		bool $updates_forced_off = false,
		?array $switch_confirmation = null,
		string $browse_message = '',
		array $browse_candidates = array(),
		array|false|null $last_check = null,
		bool $return_provider_available = true,
		?array $return_confirmation = null,
		?string $manage_credentials_url = null,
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
		string $working_copy_notice_id = '',
		?array $last_update_outcome = null
	): void {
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
		$status_notice_visible      = $status_available && '' !== $failure_code && ! $repository_blocked && ! $this->diagnostics->eligibility_explains_failure( $status );
		$readiness_context          = array(
			'repository_blocker'     => $repository_blocker,
			'updates_forced_off'     => $updates_forced_off,
			'manage_credentials_url' => $manage_credentials_url,
			// Check now inspects release metadata only; omit unchecked ZIP-content gates unless a failure was recorded.
			'checked_through'        => 'single_zip',
		);
		$package_policy             = $status_available
			? $status->deployment_policy()
			: $package->deployment_policy();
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
		$gate_notice                = match ( true ) {
			$repository_conflict_code => __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' ),
			$repository_source_blocked => '',
			! $status_available => __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' ),
			null !== $eligibility && ! $eligibility->eligible() && ! $subdirectory_status_notice => $this->diagnostics->eligibility_message( $eligibility, $source ),
			default => '',
		};
		$release_track_short   = null === $selected_channel ? __( 'Unknown', 'ran-booster' ) : ReleaseDiagnosticPresenter::release_track_label( $selected_channel );
		$release_track_summary = null === $selected_channel ? __( 'Unknown', 'ran-booster' ) : PackageStatusProjection::release_track_label( $selected_channel, true );
		$update_outcome_notice = $this->diagnostics->release_update_outcome_notice( $last_update_outcome, $package->provider_code(), $package->type(), $package->identifier(), $working_copy_blocked );
		?>
		<div class="ran-booster-release-management-pane">
			<?php ob_start(); ?>
				<?php $this->render_gate_notice( $gate_notice, $repository_conflict_code, $repository_conflict, $repository_source_blocked ); ?>
				<?php if ( $status_available && ! $eligibility->eligible() && $this->diagnostics->requires_update_uri_remediation( $eligibility ) ) { ?>
					<?php $this->diagnostics->render_update_uri_remediation( $package->type(), $eligibility->expected_update_uri() ); ?>
				<?php } ?>
				<?php if ( '' !== $operation_notice_html || $status_notice_visible || null !== $update_outcome_notice ) { ?>
					<div class="ran-booster-release-notices" data-ran-booster-release-notices>
						<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Retain the public named-parameter contract. Captured trusted admin operation notice. ?>
						<?php echo $operation_notice_html; ?>
						<?php
						if ( null !== $update_outcome_notice ) {
							\RAN\Admin\Component\AdminNotice::print(
								$update_outcome_notice['intent'],
								$update_outcome_notice['description_html'],
								array(
									'title'      => $update_outcome_notice['title'],
									'attributes' => array( 'data-ran-booster-release-update-outcome' => $update_outcome_notice['state'] ),
								)
							);
						}
						?>
						<?php if ( $status_notice_visible ) { ?>
							<?php $status_reason = null === $status->preflight() ? '' : $status->preflight()->reason_code(); ?>
							<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-release-status-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
								<p><?php echo esc_html( $this->diagnostics->diagnostic_message( $failure_code, $status_reason ) ); ?></p>
							</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?>
							<?php $this->diagnostics->render_failure_help( $failure_code, '', $status_reason ); ?></div>
						<?php } ?>
					</div>
				<?php } ?>
			<?php $pane_header = trim( (string) ob_get_clean() ); ?>
			<?php if ( '' !== $pane_header ) { ?>
				<div class="ran-booster-package-source-pane__header">
					<?php echo $pane_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured markup rendered by this class. ?>
				</div>
			<?php } ?>
			<div class="ran-booster-release-stack">
				<?php if ( $working_copy_blocked ) { ?>
					<?php
					$disabled_branch_switch = \RAN\Admin\Component\AdminDisclosure::disabled_trigger(
						__( 'Switch to branch', 'ran-booster' ),
						'ran-booster-switch-to-branch',
						'ran-booster-switch-to-branch-heading',
						array(
							'icon'              => 'arrow-switch',
							'describedby'       => $working_copy_notice_id,
							'title'             => PackagePagePresenter::working_copy_disabled_reason(),
							'attributes'        => array( 'data-ran-booster-working-copy-switch' => 'branch' ),
							'button_attributes' => array( 'data-ran-booster-working-copy' => '1' ),
						)
					);
					echo $disabled_branch_switch; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled_trigger() escapes all owned values.
					?>
				<?php } else { ?>
					<?php
					$switch_to_branch_open = ! $repository_changed_blocked
						&& ( null !== $return_confirmation
							|| null !== $return_lookup
							|| null !== $return_branch_list
							|| '' !== trim( $return_branch_input )
							|| '' !== $return_notice_html );
					ob_start();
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
					\RAN\Admin\Component\AdminDisclosure::print(
						'package-switch-to-branch',
						__( 'Switch to branch', 'ran-booster' ),
						(string) ob_get_clean(),
						array(
							'open'                 => $switch_to_branch_open,
							'heading_tag'          => 'h4',
							'heading_id'           => 'ran-booster-switch-to-branch-heading',
							'icon'                 => 'arrow-switch',
							'details_id'           => 'ran-booster-switch-to-branch',
							'details_attributes'   => array( 'data-ran-booster-package-disclosure' => true ),
							'disabled'             => $repository_changed_blocked,
							'disabled_describedby' => $resolved_changed_notice_id,
						)
					);
					?>
				<?php } ?>
			<section class="ran-booster-release-management" aria-labelledby="ran-booster-release-management-heading">
			<?php
			ob_start();
			\RAN\Admin\Component\ReadinessList::print(
				$readiness['gates'],
				array(
					'aria_label' => __( 'Release readiness checks', 'ran-booster' ),
					'key_attr'   => 'data-ran-booster-readiness-gate',
				)
			);
			?>
			<div class="ran-booster-readiness-item ran-booster-readiness-note is-info" data-ran-booster-readiness-zip-note>
				<?php \RAN\Admin\Component\NoticeIcon::print_status( 'info' ); ?>
				<strong><?php esc_html_e( 'Release ZIP checks', 'ran-booster' ); ?></strong>
				<span class="ran-booster-readiness-item__message">
					<?php esc_html_e( 'Check now verifies release metadata and readiness. ZIP folder, headers, and compatibility are checked when inspecting a release or installing an update.', 'ran-booster' ); ?>
					<?php if ( $browser_enabled ) { ?>
						<a href="#ran-booster-release-track-heading" data-ran-booster-review-release-link><?php esc_html_e( 'Review a release', 'ran-booster' ); ?></a>
					<?php } ?>
				</span>
			</div>
			<?php
			if ( array() !== $readiness['warnings'] ) {
				\RAN\Admin\Component\ReadinessList::print(
					$readiness['warnings'],
					array(
						'classes'    => array( 'ran-booster-readiness-warnings' ),
						'aria_label' => __( 'Release readiness warnings', 'ran-booster' ),
						'key_attr'   => 'data-ran-booster-readiness-warning',
					)
				);
			}
			?>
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
									<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', true, true ) . ' ran-wp-ui-notice__action-button' ); ?>" href="<?php echo esc_url( $readopt_url ); ?>" data-ran-booster-readopt-shortcut><?php esc_html_e( 'Stop managing and connect again', 'ran-booster' ); ?></a>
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
							<button type="submit" id="ran-booster-release-readiness-check" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"<?php disabled( ! $refresh_enabled ); ?> aria-disabled="<?php echo $refresh_enabled ? 'false' : 'true'; ?>"<?php echo $refresh_enabled ? ' data-ran-booster-save-and-check data-ran-booster-release-check-now' : ''; ?> data-ran-booster-busy-label="<?php echo esc_attr( __( 'Checking…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Checking release metadata and readiness. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php esc_html_e( 'Check now', 'ran-booster' ); ?></button>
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
				</div>
				<?php TagReleaseWorkflowSnippet::render_dialog_source( $package, $status ); ?>
			<?php
			\RAN\Admin\Component\AdminDisclosure::print(
				'package-release-readiness',
				__( 'Release readiness', 'ran-booster' ),
				(string) ob_get_clean(),
				array(
					'open'               => $readiness_open,
					'heading_tag'        => 'h4',
					'heading_id'         => 'ran-booster-release-management-heading',
					'icon'               => 'checklist',
					'attributes'         => array( 'data-ran-booster-readiness-session-key' => $readiness_session_key ),
					'details_id'         => 'ran-booster-release-readiness',
					'details_attributes' => array( 'data-ran-booster-package-disclosure' => true ),
					'meta_html'          => \RAN\Admin\Component\StatusBadge::for_intent( $readiness['badge_label'], $readiness['badge_intent'] ),
					'meta_tag'           => 'small',
					'meta_id'            => 'ran-booster-release-readiness-status',
					'meta_classes'       => array( 'ran-booster-advanced-source-summary' ),
					'body_classes'       => array( 'ran-booster-readiness-disclosure__body' ),
				)
			);
			?>
			</section>
			</div>
		</div>
		<?php
		$release_track_open  = ! $readiness_open || '' !== $browse_message || array() !== $browse_candidates;
		$release_track_badge = \RAN\Admin\Component\StatusBadge::for_intent(
			(string) $release_track_summary,
			'none',
			array(
				'data-ran-booster-track-stable-label'    => __( 'Stable track', 'ran-booster' ),
				'data-ran-booster-track-preview-label'   => __( 'Preview track', 'ran-booster' ),
				'data-ran-booster-track-stable-short'    => __( 'Stable', 'ran-booster' ),
				'data-ran-booster-track-preview-short'   => __( 'Preview', 'ran-booster' ),
				'data-ran-booster-track-short'           => (string) $release_track_short,
				'data-ran-booster-release-track-summary' => '',
			)
		);
		ob_start();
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
		$this->render_managed_candidate_browser( $status, $nonce_actions, $browser_enabled, $package->display_name(), '' !== $browse_message || array() !== $browse_candidates, $release_view_url, $release_track_open );
		if ( '' !== $browse_message || array() !== $browse_candidates ) {
			?>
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
			<?php
		}
		\RAN\Admin\Component\AdminDisclosure::print(
			'package-release-track',
			__( 'Release track', 'ran-booster' ),
			(string) ob_get_clean(),
			array(
				'open'               => $release_track_open,
				'heading_tag'        => 'h4',
				'heading_id'         => 'ran-booster-release-track-heading',
				'icon'               => 'tag',
				'details_id'         => 'ran-booster-release-track-settings',
				'details_attributes' => array( 'data-ran-booster-package-disclosure' => true ),
				'meta_html'          => $release_track_badge,
				'meta_tag'           => 'small',
				'meta_classes'       => array( 'ran-booster-advanced-source-summary' ),
			)
		);
	}

	/**
	 * Inline Switch to releases disclosure panel on Branch package edit screens (#894 slice 3, #1476, #1604).
	 * Renders either the full disclosure card or, when `$htmx_fragment` is provided, only the inner
	 * `#ran-booster-switch-to-releases-panel` partial plus the OOB `#ran-booster-switch-to-releases-status` meta.
	 *
	 * @param array<string,string> $nonce_actions
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}}|null $switch_confirmation
	 * @param RepositoryState|null $repository_state
	 * @param StoredSwitchCheckRecord|null $kept_switch_check
	 * @param array{check_notice?:string,release_candidates?:list<Candidate>,release_picker_message?:string,selected_release_id?:string}|null $htmx_fragment
	 */
	public function render_switch_to_releases_panel(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status,
		string $settings_url,
		string $selected_channel,
		array $nonce_actions,
		string $operation_notice_html = '',
		array $repository_conflict = array(),
		bool $updates_forced_off = false,
		?array $switch_confirmation = null,
		?string $manage_credentials_url = null,
		?array $repository_state = null,
		?array $kept_switch_check = null,
		bool $switch_releases_open = false,
		bool $working_copy_blocked = false,
		string $working_copy_notice_id = '',
		?array $htmx_fragment = null
	): void {
		$is_htmx_fragment           = null !== $htmx_fragment;
		$check_notice               = is_string( $htmx_fragment['check_notice'] ?? null ) ? $htmx_fragment['check_notice'] : '';
		$release_candidates         = is_array( $htmx_fragment['release_candidates'] ?? null ) ? $htmx_fragment['release_candidates'] : array();
		$release_picker_message     = is_string( $htmx_fragment['release_picker_message'] ?? null ) ? $htmx_fragment['release_picker_message'] : '';
		$selected_release_id        = is_string( $htmx_fragment['selected_release_id'] ?? null ) ? $htmx_fragment['selected_release_id'] : '';
		$eligibility                = $status?->eligibility();
		$status_available           = null !== $status && null !== $eligibility;
		$expected_update_uri        = $status_available ? $eligibility->expected_update_uri() : '';
		$repository_changed_blocked = (bool) ( $repository_state['blocked'] ?? false );
		$repository_notice_id       = (string) ( $repository_state['notice_id'] ?? '' );
		$resolved_changed_notice_id = $repository_changed_blocked
			? ( '' !== $repository_notice_id ? $repository_notice_id : 'ran-booster-branch-saved-repository-status' )
			: '';
		if ( ! $is_htmx_fragment && $working_copy_blocked ) {
			$disabled_releases_switch = \RAN\Admin\Component\AdminDisclosure::disabled_trigger(
				__( 'Switch to releases', 'ran-booster' ),
				'ran-booster-switch-to-releases',
				'ran-booster-switch-to-releases-heading',
				array(
					'icon'              => 'arrow-switch',
					'describedby'       => $working_copy_notice_id,
					'title'             => PackagePagePresenter::working_copy_disabled_reason(),
					'classes'           => array( 'ran-booster-switch-releases-disclosure' ),
					'attributes'        => array( 'data-ran-booster-working-copy-switch' => 'releases' ),
					'button_attributes' => array( 'data-ran-booster-working-copy' => '1' ),
				)
			);
			echo $disabled_releases_switch; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled_trigger() escapes all owned values.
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
		$effective_channel         = ReleaseDiagnosticPresenter::normalize_release_channel( $selected_channel )
			?? ( $has_kept ? $kept_switch_check['channel'] : 'stable' );
		$preflight_nonces          = array(
			'stable'     => (string) ( $nonce_actions['preflight_stable'] ?? '' ),
			'prerelease' => (string) ( $nonce_actions['preflight_prerelease'] ?? '' ),
		);
		$has_check_nonces          = '' !== $preflight_nonces['stable'] && '' !== $preflight_nonces['prerelease'];
		$preflight_action          = ! $switch_blocked && $has_check_nonces ? 'ran_booster_release_switch_preflight' : null;
		$track_form_id             = 'ran-booster-release-track-form';
		$branch_view_url           = add_query_arg( array( 'source_view' => 'branch' ), $settings_url );
		$cancel_href               = $branch_view_url . '#ran-booster-advanced-source-settings';
		$cancel_class              = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$tracked_branch            = trim( $package->branch() );
		$deployed_commit           = is_callable( array( $package, 'deployed_commit' ) ) && is_string( $package->deployed_commit() ) ? trim( $package->deployed_commit() ) : '';
		$package_policy            = $status_available ? $status->deployment_policy() : $package->deployment_policy();
		if ( $has_kept ) {
			$gates        = $kept_switch_check['gates'];
			$is_ready     = $kept_switch_check['is_ready'];
			$summary_text = self::format_closed_summary( $kept_switch_check );
			$checked_html = $this->checked_time_html( $kept_switch_check['checked_at'] );
			$release_line = self::format_release_line( $kept_switch_check );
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
			$failed_count = max( 1, count( array_filter( $gates, static fn ( array $gate ): bool => in_array( $gate['state'], array( 'is-error', 'is-warning' ), true ) ) ) );
			$fail_line    = 1 === $failed_count
				? __( 'Can\'t switch yet. Fix the failed item, then Recheck.', 'ran-booster' )
				: sprintf(
					/* translators: %d: number of failed release readiness items. */
					_n( 'Can\'t switch yet. Fix the %d failed item, then Recheck.', 'Can\'t switch yet. Fix the %d failed items, then Recheck.', $failed_count, 'ran-booster' ),
					$failed_count
				);
		}

		$showing_confirm     = null !== $switch_confirmation && null !== $track_nonce_action && ! $switch_blocked;
		$panel_open          = ! $repository_changed_blocked && ( $switch_releases_open || $showing_confirm || '' !== $operation_notice_html );
		$use_releases_locked = $switch_blocked || ( $has_kept ? ! $is_ready : $is_htmx_fragment );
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
		$gate_notice     = match ( true ) {
			$repository_conflict_code => __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' ),
			$repository_source_blocked => '',
			! $status_available => __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' ),
			$eligibility->eligible() && null === $track_nonce_action => __( 'Published releases cannot be selected because source transition controls are temporarily unavailable.', 'ran-booster' ),
			default => '',
		};
		$emit_ready_flash        = $is_htmx_fragment && $is_ready && '' === $check_notice;
		$emit_check_notice_toast = $is_htmx_fragment && '' !== $check_notice;
		$emit_fail_notice_toast  = $is_htmx_fragment && '' === $check_notice && '' !== $fail_line;
		$announce_text           = $is_htmx_fragment && ! $emit_ready_flash
			? implode( ' ', array_filter( array( $summary_text, $check_notice, '' === $summary_text ? $fail_line : '' ), static fn ( string $part ): bool => '' !== $part ) )
			: '';
		if ( ! $is_htmx_fragment ) {
			ob_start();
		}
		?>
		<div
			id="ran-booster-switch-to-releases-panel"
			class="ran-booster-switch-to-releases"
			data-ran-booster-switch-to-releases-panel
			data-ran-booster-switch-releases-has-kept="<?php echo $has_kept ? '1' : '0'; ?>"
			data-ran-booster-switch-checked-channel="<?php echo esc_attr( $effective_channel ); ?>"
			data-ran-booster-switch-base-blocked="<?php echo $switch_blocked ? '1' : '0'; ?>"
			data-ran-booster-switch-type="<?php echo esc_attr( $package->type() ); ?>"
			data-ran-booster-switch-identifier="<?php echo esc_attr( $package->identifier() ); ?>"
			data-ran-booster-switch-revision="<?php echo esc_attr( (string) $package->source_revision() ); ?>"
			<?php echo '' !== $tracked_branch ? ' data-ran-booster-switch-branch="' . esc_attr( $tracked_branch ) . '"' : ''; ?>
			<?php echo '' !== $deployed_commit ? ' data-ran-booster-switch-commit="' . esc_attr( $deployed_commit ) . '"' : ''; ?>
			<?php echo $recheck_enabled ? ' data-ran-booster-switch-check-nonces="' . esc_attr( (string) wp_json_encode( $preflight_nonces ) ) . '"' : ''; ?>
			<?php echo '' !== $announce_text ? ' data-ran-booster-switch-announce="' . esc_attr( $announce_text ) . '"' : ''; ?>
		>
			<div class="ran-booster-switch-releases-step ran-booster-switch-releases-step--check" data-ran-booster-switch-releases-step="check"<?php echo $showing_confirm ? ' hidden' : ''; ?>>
				<?php if ( '' !== $operation_notice_html || '' !== $gate_notice || $repository_source_blocked ) { ?>
					<div class="ran-booster-release-notices" data-ran-booster-release-notices>
						<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured trusted admin operation notice. ?>
						<?php echo $operation_notice_html; ?>
						<?php $this->render_gate_notice( $gate_notice, $repository_conflict_code, $repository_conflict, $repository_source_blocked ); ?>
					</div>
				<?php } ?>
				<?php $this->render_warning_notice_html( $switch_blocked_notice_html ); ?>
				<?php if ( $emit_ready_flash ) { ?>
					<?php
					$switch_ready_flash_html = FeedbackFlash::container(
						FeedbackFlash::item(
							'release_switch_check_ready',
							'success',
							FeedbackFlash::release_switch_check_ready()
						)
					);
					echo $switch_ready_flash_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FeedbackFlash::container() escapes every dynamic value; the key is a closed code.
					?>
				<?php } ?>
				<?php if ( '' !== $check_notice ) { ?>
					<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-switch-check-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning"<?php echo $emit_check_notice_toast ? ' data-feedback-key="release_switch_check_notice"' : ''; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-switch-check-notice-message><?php echo esc_html( $check_notice ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'warning' ); ?></div>
				<?php } ?>
				<?php
				\RAN\Admin\Component\ReadinessList::print(
					$gates,
					array(
						'aria_label' => __( 'Release readiness checks', 'ran-booster' ),
						'attributes' => array( 'data-ran-booster-switch-readiness-list' => true ),
						'key_attr'   => 'data-ran-booster-readiness-gate',
					)
				);
				?>
				<?php if ( $status_available && ! $eligibility->eligible() && $this->diagnostics->requires_update_uri_remediation( $eligibility ) ) { ?>
					<?php $this->diagnostics->render_update_uri_remediation( $package->type(), $expected_update_uri ); ?>
				<?php } ?>
				<?php $this->render_release_track_settings( 'branch', $toggle_disabled, $effective_channel, $package, $track_nonce_action, $track_form_id, $preflight_action, $preflight_nonces, $status, array() ); ?>
				<?php
				if ( ! $switch_blocked && null !== $preflight_action ) {
					if ( ! $is_htmx_fragment && $has_kept ) {
						?>
						<div id="ran-booster-switch-release-picker" class="hide-if-no-js" data-ran-booster-switch-release-picker-slot<?php echo $recheck_enabled ? ' hx-post="' . esc_url( wp_make_link_relative( admin_url( 'admin-post.php' ) ) ) . '" hx-trigger="ran-booster:load-picker" hx-target="this" hx-swap="outerHTML show:none" hx-include="#ran-booster-switch-to-releases-panel .ran-booster-switch-check-form" hx-vals=\'{"kept_only":"1"}\'' : ''; ?>></div>
						<?php
					} else {
						$this->render_switch_release_picker( $effective_channel, $release_candidates, $release_picker_message, $selected_release_id );
					}
				}
				?>
				<?php if ( '' !== $fail_line ) { ?>
					<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error"<?php echo $is_htmx_fragment ? '' : ' role="alert"'; ?> data-ran-booster-switch-fail-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"<?php echo $emit_fail_notice_toast ? ' data-feedback-key="release_switch_check"' : ''; ?>><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-switch-fail-notice-message><?php echo esc_html( $fail_line ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
				<?php } ?>
				<div class="ran-booster-readiness-actions ran-booster-switch-releases__check-row">
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-switch-check-form" data-ran-booster-switch-check-form<?php echo $recheck_enabled ? ' hx-post="' . esc_url( wp_make_link_relative( admin_url( 'admin-post.php' ) ) ) . '" hx-target="#ran-booster-switch-to-releases-panel" hx-swap="outerHTML show:none" hx-sync="this:replace"' : ''; ?>>
						<?php if ( $recheck_enabled ) { ?>
							<?php $this->admin_post_fields( 'switch_check', $package, $recheck_nonce ); ?>
							<input type="hidden" name="release_channel" value="<?php echo esc_attr( $effective_channel ); ?>" data-ran-booster-switch-check-channel>
							<input type="hidden" name="selected_release_id" value="<?php echo esc_attr( $selected_release_id ); ?>" data-ran-booster-switch-check-selected-release>
						<?php } ?>
						<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-switch-recheck data-ran-booster-busy-label="<?php echo esc_attr( __( 'Checking…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Checking published releases and readiness. This can take a few seconds.', 'ran-booster' ) ); ?>"<?php disabled( ! $recheck_enabled ); ?> aria-disabled="<?php echo $recheck_enabled ? 'false' : 'true'; ?>"><?php echo $has_kept ? esc_html__( 'Recheck', 'ran-booster' ) : esc_html__( 'Check', 'ran-booster' ); ?></button>
					</form>
					<span class="ran-booster-readiness-actions__meta" data-ran-booster-switch-checked-release<?php echo '' === $release_line ? ' hidden' : ''; ?>><?php echo esc_html( $release_line ); ?></span>
					<span class="ran-booster-readiness-actions__meta" data-ran-booster-switch-checked-time<?php echo '' === $checked_html ? ' hidden' : ''; ?>><?php echo $checked_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Check timestamp is escaped above. ?></span>
				</div>
				<?php
				$has_switch_preflight = ! $toggle_disabled
					&& null !== $track_nonce_action
					&& null !== $preflight_action
					&& '' !== $preflight_nonces['stable']
					&& '' !== $preflight_nonces['prerelease'];
				$switch_preflight_url = wp_make_link_relative( admin_url( 'admin-post.php' ) );
				?>
				<div class="ran-booster-switch-panel__footer">
					<span class="ran-booster-reason-tooltip"<?php echo $use_releases_locked ? ' data-ran-booster-reason-tooltip' : ''; ?>>
						<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Switching to published releases. This can take a few seconds.', 'ran-booster' ) ); ?>" form="<?php echo esc_attr( $track_form_id ); ?>" data-ran-booster-use-releases data-ran-booster-use-releases-ready="<?php echo $use_releases_locked ? 'false' : 'true'; ?>"<?php echo $repository_changed_blocked ? ' disabled="disabled" data-ran-booster-repository-changed="1"' : ''; ?> aria-disabled="<?php echo $use_releases_locked ? 'true' : 'false'; ?>"<?php echo $use_releases_locked ? ' aria-describedby="' . esc_attr( $describedby_id ) . '"' : ''; ?><?php echo $has_switch_preflight ? ' hx-post="' . esc_url( $switch_preflight_url ) . '" hx-include="#' . esc_attr( $track_form_id ) . '" hx-target="#ran-booster-package-mutation-error" hx-select="unset" hx-swap="none" hx-sync="this:drop" data-ran-booster-switch-preflight-action="' . esc_attr( $preflight_action ) . '" data-ran-booster-switch-preflight-nonces="' . esc_attr( (string) wp_json_encode( $preflight_nonces ) ) . '"' : ''; ?>><?php esc_html_e( 'Use releases', 'ran-booster' ); ?></button>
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
		<?php
		if ( $is_htmx_fragment ) {
			echo '<small id="ran-booster-switch-to-releases-status" class="ran-booster-advanced-source-summary ran-booster-switch-releases-meta" data-ran-booster-ui-disclosure-meta data-ran-booster-switch-releases-meta hx-swap-oob="outerHTML"' . ( '' === $summary_text ? ' hidden' : '' ) . '>' . esc_html( $summary_text ) . '</small>';
			return;
		}
		\RAN\Admin\Component\AdminDisclosure::print(
			'package-switch-to-releases',
			__( 'Switch to releases', 'ran-booster' ),
			(string) ob_get_clean(),
			array(
				'open'                 => $panel_open,
				'heading_tag'          => 'h4',
				'heading_id'           => 'ran-booster-switch-to-releases-heading',
				'icon'                 => 'arrow-switch',
				'details_id'           => 'ran-booster-switch-to-releases',
				'details_attributes'   => array( 'data-ran-booster-package-disclosure' => true ),
				'meta_html'            => esc_html( $summary_text ),
				'meta_tag'             => 'small',
				'meta_id'              => 'ran-booster-switch-to-releases-status',
				'meta_classes'         => array( 'ran-booster-advanced-source-summary', 'ran-booster-switch-releases-meta' ),
				'meta_attributes'      => array(
					'data-ran-booster-switch-releases-meta' => true,
					'hidden' => '' === $summary_text,
				),
				'disabled'             => $repository_changed_blocked,
				'disabled_describedby' => $resolved_changed_notice_id,
			)
		);
	}

	/**
	 * Render the Switch to releases Release picker directly in PHP when candidates or an error message are present.
	 *
	 * @param list<Candidate> $candidates
	 */
	public function render_switch_release_picker( string $channel, array $candidates, string $picker_message, string $selected_release_id = '' ): void {
		$options = array();
		foreach ( $candidates as $candidate ) {
			$candidate_digest = (string) ( $candidate['artifact_sha256'] ?? '' );
			if ( ( 'stable' === $channel && true === $candidate['prerelease'] ) || '' === $candidate['release_id'] || '' === $candidate['tag'] || '' === $candidate['version']
				|| ! in_array( $candidate['version_relationship'], array( 'newer', 'same', 'older' ), true ) || 1 !== ( $candidate['zip_count'] ?? 0 )
				|| '' === ( $candidate['artifact_identity'] ?? '' ) || ( '' !== $candidate_digest && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $candidate_digest ) ) ) {
				continue;
			}
			$choice_name = true === ( $candidate['latest_eligible'] ?? false )
				? ( $candidate['prerelease'] ? __( 'Latest pre-release', 'ran-booster' ) : __( 'Latest stable', 'ran-booster' ) )
				: ( $candidate['prerelease'] ? __( 'Pre-release', 'ran-booster' ) : '' );
			$marker      = match ( $candidate['version_relationship'] ) {
				'same'  => __( 'Installed', 'ran-booster' ),
				'older' => __( 'Older than installed', 'ran-booster' ),
				default => __( 'Newer than installed', 'ran-booster' ),
			};
			$tag       = preg_replace( '/^v/i', '', $candidate['tag'] ) === $candidate['version'] ? '' : $candidate['tag'];
			$options[] = array(
				'release_id'      => $candidate['release_id'],
				'tag'             => $candidate['tag'],
				'relationship'    => $candidate['version_relationship'],
				'latest_eligible' => true === ( $candidate['latest_eligible'] ?? false ),
				'label'           => implode( ' · ', array_filter( array( $candidate['version'], $tag, $choice_name, $marker ), static fn ( string $part ): bool => '' !== $part ) ),
			);
		}
		if ( array() === $options && '' === $picker_message ) {
			return;
		}
		$preferred_id = '';
		if ( array() !== $options ) {
			$preferred_id = $options[0]['release_id'];
			foreach ( array(
				static fn ( array $item ): bool => '' !== $selected_release_id && $item['release_id'] === $selected_release_id,
				static fn ( array $item ): bool => 'same' === $item['relationship'],
				static fn ( array $item ): bool => $item['latest_eligible'],
			) as $matcher ) {
				foreach ( $options as $option ) {
					if ( $matcher( $option ) ) {
						$preferred_id = $option['release_id'];
						break 2;
					}
				}
			}
		}
		?>
		<div id="ran-booster-switch-release-picker" class="ran-booster-release-picker-field ran-booster-switch-release-field hide-if-no-js" data-ran-booster-switch-release-field>
			<label for="ran-booster-switch-release-select"><?php esc_html_e( 'Release', 'ran-booster' ); ?></label>
			<div class="ran-booster-release-picker-field__row">
				<select id="ran-booster-switch-release-select"<?php echo '' !== $picker_message ? ' aria-describedby="ran-booster-switch-release-message"' : ''; ?> data-ran-booster-switch-release-select<?php disabled( array() === $options ); ?>>
					<?php foreach ( $options as $option ) { ?>
						<option value="<?php echo esc_attr( $option['release_id'] ); ?>" data-ran-booster-release-tag="<?php echo esc_attr( $option['tag'] ); ?>"<?php echo $option['latest_eligible'] ? ' data-ran-booster-release-latest="1"' : ''; ?><?php selected( $option['release_id'], $preferred_id ); ?>><?php echo esc_html( $option['label'] ); ?></option>
					<?php } ?>
				</select>
			</div>
			<?php if ( '' !== $picker_message ) { ?>
				<p id="ran-booster-switch-release-message" class="description" data-ran-booster-switch-release-message><?php echo esc_html( $picker_message ); ?></p>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Format the closed Switch to releases disclosure heading summary using WordPress's site date format.
	 *
	 * @param StoredSwitchCheckRecord $record
	 */
	public static function format_closed_summary( array $record ): string {
		$timestamp   = $record['checked_at'];
		$date_format = get_option( 'date_format', 'M j, Y' );
		$format      = is_string( $date_format ) && '' !== trim( $date_format ) ? $date_format : 'M j, Y';
		$date_text   = (string) wp_date( $format, $timestamp );

		return sprintf(
			/* translators: 1: number of passing release readiness gates, 2: total number of gates (8), 3: site-formatted check date. */
			__( '%1$d of %2$d ready · checked %3$s', 'ran-booster' ),
			$record['passed_count'],
			$record['total_count'],
			$date_text
		);
	}

	/**
	 * Format the checked release tag or version label for a Switch to releases check record.
	 *
	 * @param StoredSwitchCheckRecord $record
	 */
	public static function format_release_line( array $record ): string {
		$release_ref = '' !== $record['release_tag'] ? $record['release_tag'] : $record['release_version'];

		return '' !== $release_ref
			/* translators: %s: release tag or version checked, for example v1.2.0. */
			? sprintf( __( 'Checked release %s', 'ran-booster' ), $release_ref )
			: '';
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
	private function render_gate_notice( string $gate_notice, bool $repository_conflict_code, array $repository_conflict, bool $repository_source_blocked = false ): void {
		if ( '' === $gate_notice && ! $repository_source_blocked ) {
			return;
		}
		$gate_notice_html = $repository_source_blocked
			? WebhookDisplayModel::link_sentence(
				/* translators: 1: opening link tag to Troubleshooting Installation, 2: closing link tag. */
				__( 'Booster could not safely read this package\'s repository storage. Check %1$spackage storage%2$s and retry.', 'ran-booster' ),
				current_user_can( 'manage_options' )
					? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=installation' )
					: null,
				true,
				false
			)
			: esc_html( $gate_notice );
		$has_conflicts = $repository_conflict_code && array() !== $repository_conflict;
		?>
		<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-release-gate-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">
		<?php if ( $has_conflicts ) { ?>
			<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php esc_html_e( 'Conflicting packages', 'ran-booster' ); ?></div>
		<?php } ?>
		<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo wp_kses( $gate_notice_html, array( 'a' => array( 'href' => true ) ) ); ?></p>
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
	 * Render Switch to releases preflight confirmation as a Dialog HTMX fragment (#1605).
	 *
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',commit?:string,installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}} $confirmation
	 */
	public function render_switch_confirmation_dialog(
		PackageDisplayProjection $package,
		array $confirmation,
		string $nonce_action,
		bool $is_latest = true
	): void {
		$this->render_switch_confirmation( $package, null, $confirmation, $nonce_action, '', true, $is_latest );
	}

	/**
	 * Render a Switch to releases preflight failure HTMX notice fragment (#1605, #2891).
	 *
	 * @param array<string, mixed> $data
	 */
	public function render_switch_preflight_error_fragment( array $data, string $fallback_message ): void {
		$message_html = $this->preflight_error_html( $data, $fallback_message );
		$markup       = \RAN\Admin\Component\NonceField::scoped_error_notice_markup(
			'ran-booster-package-mutation-error',
			$fallback_message,
			message_html: $message_html
		);
		echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- scoped_error_notice_markup() sanitizes $message_html and escapes all notice attributes.
	}

	/**
	 * Format escaped HTML for a preflight/lookup error payload with optional rate-limit time and credential link.
	 *
	 * @param array<string, mixed> $data
	 */
	private function preflight_error_html( array $data, string $fallback_message ): string {
		$rate_limit = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
		if ( null !== $rate_limit ) {
			$html   = ProviderFailure::rate_limit_html( $rate_limit );
			$suffix = is_string( $data['message_suffix'] ?? null ) ? trim( $data['message_suffix'] ) : '';
			if ( '' !== $suffix ) {
				$html .= ' ' . esc_html( $suffix );
			}
		} else {
			$raw  = is_string( $data['message'] ?? null ) && '' !== trim( $data['message'] )
				? trim( $data['message'] )
				: $fallback_message;
			$html = esc_html( $raw );
		}
		$credential_link = is_array( $data['credential_link'] ?? null ) ? $data['credential_link'] : null;
		if ( null !== $credential_link && is_string( $credential_link['url'] ?? null ) && '' !== $credential_link['url'] && is_string( $credential_link['label'] ?? null ) && '' !== $credential_link['label'] ) {
			$html .= ' <a href="' . esc_url( $credential_link['url'] ) . '">' . esc_html( $credential_link['label'] ) . '</a>';
		}

		return $html;
	}

	/**
	 * Render Switch to releases confirmation inline (no-JS fallback) or as a Dialog HTMX fragment.
	 *
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',commit?:string,installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}} $confirmation
	 */
	private function render_switch_confirmation(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status,
		array $confirmation,
		string $nonce_action,
		string $cancel_url,
		bool $dialog_mode = false,
		bool $is_latest = true
	): void {
		$installed    = ReleaseDiagnosticPresenter::bounded_string( $confirmation['installed_version'], 64 );
		$release      = ReleaseDiagnosticPresenter::bounded_string( $confirmation['release_version'], 64 );
		$relationship = $confirmation['relationship'];
		$branch       = trim( $package->branch() );
		$commit       = is_callable( array( $package, 'deployed_commit' ) ) && is_string( $package->deployed_commit() )
			? trim( $package->deployed_commit() )
			: trim( (string) ( $confirmation['commit'] ?? '' ) );
		if ( '' !== $installed && '' !== $release && ! $is_latest ) {
			/* translators: 1: currently installed version, 2: release version chosen in the Release select. */
			$version_line = sprintf( __( 'Installed: %1$s. Selected release: %2$s.', 'ran-booster' ), $installed, $release );
		} elseif ( '' !== $installed && '' !== $release ) {
			/* translators: 1: currently installed version, 2: published release version to install. */
			$version_line = sprintf( __( 'Installed: %1$s. Latest eligible release: %2$s.', 'ran-booster' ), $installed, $release );
		} elseif ( '' !== $release ) {
			/* translators: %s: published release version to install. */
			$version_line = sprintf( __( 'Latest eligible release: %s.', 'ran-booster' ), $release );
		} else {
			$version_line = '';
		}
		$what_changes = array(
			__( 'Replaces installed files with the selected release ZIP.', 'ran-booster' ),
			'' !== $branch
				? sprintf(
					/* translators: %s: tracked branch name. */
					__( 'Pushes to %s are ignored; updates will be set to Manual.', 'ran-booster' ),
					$branch
				)
				: __( 'Pushes to the tracked branch are ignored; updates will be set to Manual.', 'ran-booster' ),
		);
		$choices      = array( $confirmation );
		if ( $is_latest && ! empty( $confirmation['matching_release'] ) && is_array( $confirmation['matching_release'] ) ) {
			$choices[] = $confirmation['matching_release'];
		}
		$fallback_message = trim( $confirmation['fallback_message'] );
		$forms            = array();
		foreach ( $choices as $index => $choice ) {
			$choice_relationship = $choice['relationship'];
			$choice_version      = ReleaseDiagnosticPresenter::bounded_string( $choice['release_version'], 64 );
			$choice_bare         = ltrim( $choice_version, 'vV' );
			if ( 'same' === $choice_relationship ) {
				/* translators: %s: release version to install. */
				$label = __( 'Install the %s release', 'ran-booster' );
			} elseif ( 'newer' === $choice_relationship ) {
				/* translators: %s: release version to install. */
				$label = $is_latest ? __( 'Upgrade to %s (latest)', 'ran-booster' ) : __( 'Upgrade to %s', 'ran-booster' );
			} elseif ( 0 === $index && $is_latest ) {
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
					: ( ( 0 !== $index || ! $is_latest ) && 'older' === $choice_relationship ? 'older' : 'latest' ),
			);
			if ( ! empty( $choice['confirmed_installed_version'] ) ) {
				$hidden['confirmed_installed_version'] = $choice['confirmed_installed_version'];
			}
			$choice_older_field  = 'older' === $choice_relationship ? 'confirm_older_release' : '';
			$choice_notice_parts = array_filter(
				array(
					$fallback_message,
					$this->switch_relationship_note( $choice_relationship, false ),
				)
			);
			$choice_meta         = match ( true ) {
				0 === $index && $is_latest       => __( 'Latest eligible release', 'ran-booster' ),
				'same' === $choice_relationship  => __( 'Matches installed version', 'ran-booster' ),
				'older' === $choice_relationship => __( 'Older release', 'ran-booster' ),
				default                          => __( 'Selected release', 'ran-booster' ),
			};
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
				'older_checkbox' => $choice_older_field,
				'target_note'    => $target_note,
				'label'          => sprintf( $label, $choice_version ),
				'version'        => '' !== $choice_bare ? 'v' . $choice_bare : $choice_version,
				'choice_meta'    => $choice_meta,
				'relationship'   => $choice_relationship,
				'notice'         => implode( ' ', $choice_notice_parts ),
				'notice_intent'  => 'older' === $choice_relationship ? 'error' : 'warning',
				'consent_label'  => $this->switch_consent_label( $choice_older_field ),
			);
		}
		$notice_parts  = array_filter(
			array(
				$fallback_message,
				$this->switch_relationship_note( $relationship, false ),
			)
		);
		$notice_intent = 'older' === $relationship ? 'error' : 'warning';
		$current_value = '' !== $branch
			? ( '' !== $commit ? sprintf( '%1$s @ %2$s', $branch, $commit ) : $branch )
			: ( '' !== $commit
				/* translators: %s: short deployed commit hash. */
				? sprintf( __( 'Tracked branch @ %s', 'ran-booster' ), $commit )
				: __( 'Tracked branch', 'ran-booster' ) );
		$current_meta = '' !== $installed
			/* translators: %s: currently installed package version. */
			? sprintf( __( 'Installed: %s', 'ran-booster' ), $installed )
			: __( 'Branch updates', 'ran-booster' );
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
				'current_value' => $current_value,
				'current_meta'  => $current_meta,
				'notice'        => implode( ' ', $notice_parts ),
				'notice_intent' => $notice_intent,
				'busy_message'  => __( 'Switching to published releases. This can take a few seconds.', 'ran-booster' ),
			),
			$forms,
			$dialog_mode
		);
	}

	/**
	 * Renders the equal-height Current -> After transition card shared by Tier 1 switch and connect dialogs.
	 *
	 * @internal
	 * @param array{
	 *   tone: 'mist'|'sage'|'amber'|'danger',
	 *   current_icon: string,
	 *   current_label?: string,
	 *   current_value: string,
	 *   current_meta?: string,
	 *   connector?: 'arrow'|'lock',
	 *   target_icon: string,
	 *   target_label?: string,
	 *   target_value?: string,
	 *   target_meta?: string,
	 *   target_body_html?: string,
	 * } $spec
	 */
	public static function render_transition_card( array $spec ): void {
		$tone             = in_array( $spec['tone'], array( 'mist', 'sage', 'amber', 'danger' ), true ) ? $spec['tone'] : 'mist';
		$connector        = 'lock' === ( $spec['connector'] ?? 'arrow' ) ? 'lock' : 'arrow';
		$current_label    = $spec['current_label'] ?? __( 'Current', 'ran-booster' );
		$target_label     = $spec['target_label'] ?? __( 'After', 'ran-booster' );
		$current_meta     = $spec['current_meta'] ?? '';
		$target_value     = $spec['target_value'] ?? '';
		$target_meta      = $spec['target_meta'] ?? '';
		$target_body_html = $spec['target_body_html'] ?? '';
		$current_svg      = \RAN\Admin\Component\AdminIcon::markup( $spec['current_icon'], 'ran-booster-icon', 18 );
		$target_svg       = \RAN\Admin\Component\AdminIcon::markup( $spec['target_icon'], 'ran-booster-icon', 18 );
		$connector_svg    = 'lock' === $connector
			? \RAN\Admin\Component\AdminIcon::markup( 'lock', 'ran-booster-icon', 16 )
			: '<svg class="ran-booster-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false"><path d="M8.22 2.97a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042l2.97-2.97H3.75a.75.75 0 0 1 0-1.5h7.44L8.22 4.03a.75.75 0 0 1 0-1.06Z"></path></svg>';
		?>
		<div class="ran-booster-transition-card is-tone-<?php echo esc_attr( $tone ); ?>" data-ran-booster-transition-card data-ran-booster-transition-tone="<?php echo esc_attr( $tone ); ?>">
			<div class="ran-booster-transition-card__side ran-booster-transition-card__side--current">
				<div class="ran-booster-transition-card__side-head">
					<div class="ran-booster-transition-card__icon" aria-hidden="true"><?php echo $current_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from AdminIcon::markup(). ?></div>
					<div class="ran-booster-transition-card__label"><?php echo esc_html( $current_label ); ?></div>
				</div>
				<div class="ran-booster-transition-card__value"><?php echo esc_html( $spec['current_value'] ); ?></div>
				<?php if ( '' !== $current_meta ) { ?>
					<div class="ran-booster-transition-card__meta"><?php echo esc_html( $current_meta ); ?></div>
				<?php } ?>
			</div>
			<div class="ran-booster-transition-card__connector ran-booster-transition-card__connector--<?php echo esc_attr( $connector ); ?>" aria-hidden="true"><?php echo $connector_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from AdminIcon::markup() or fixed arrow path. ?></div>
			<div class="ran-booster-transition-card__side ran-booster-transition-card__side--after">
				<div class="ran-booster-transition-card__side-head">
					<div class="ran-booster-transition-card__icon ran-booster-transition-card__icon--target" aria-hidden="true"><?php echo $target_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from AdminIcon::markup(). ?></div>
					<div class="ran-booster-transition-card__label"><?php echo esc_html( $target_label ); ?></div>
				</div>
				<?php if ( '' !== $target_body_html ) { ?>
					<?php echo $target_body_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped target radio group built by caller. ?>
				<?php } else { ?>
					<?php if ( '' !== $target_value ) { ?>
						<div class="ran-booster-transition-card__value"><?php echo esc_html( $target_value ); ?></div>
					<?php } ?>
					<?php if ( '' !== $target_meta ) { ?>
						<div class="ran-booster-transition-card__meta"><?php echo esc_html( $target_meta ); ?></div>
					<?php } ?>
				<?php } ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Inline fallback or Dialog-fragment confirmation region for a Branch->Releases switch.
	 *
	 * @param array{heading_id:string,heading:string,version_line:string,what_changes:list<string>,current_value:string,current_meta:string,notice:string,notice_intent:'error'|'warning',busy_message:string} $copy
	 * @param list<array{nonce:string,primary:bool,hidden:array<string,string>,older_checkbox:string,target_note?:string,label:string,version:string,choice_meta:string,relationship:'newer'|'same'|'older',notice:string,notice_intent:'error'|'warning',consent_label:string}> $forms
	 */
	private function render_source_switch_confirmation( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status, string $operation, string $cancel_url, array $copy, array $forms, bool $dialog_mode = false ): void {
		$outline_link_class   = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$outline_button_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' );
		$caution_button_class = \RAN\Admin\Component\ButtonClasses::primary() . ' ran-booster-button--caution';
		$danger_button_class  = \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' );
		$footer_forms         = array();
		$target_forms         = array();
		foreach ( $forms as $form ) {
			if ( $form['primary'] ) {
				$footer_forms[] = $form;
			} else {
				$target_forms[] = $form;
			}
		}
		if ( $dialog_mode ) {
			$primary_form    = $forms[0] ?? null;
			$primary_form_id = 'ran-booster-switch-dialog-form';
			$has_matching    = count( $forms ) > 1;
			$initial_older   = null !== $primary_form && '' !== $primary_form['older_checkbox'];
			$initial_tone    = $initial_older ? 'danger' : 'amber';
			$confirm_classes = $initial_older ? $danger_button_class : $caution_button_class;
			$target_body     = '';
			if ( $has_matching ) {
				ob_start();
				?>
				<fieldset class="ran-booster-transition-card__choices" data-ran-booster-switch-target-radios>
					<legend class="screen-reader-text"><?php esc_html_e( 'Choose release to install', 'ran-booster' ); ?></legend>
					<?php foreach ( $forms as $choice_index => $choice_form ) { ?>
						<?php $choice_tone = '' !== $choice_form['older_checkbox'] ? 'danger' : 'amber'; ?>
						<label class="ran-booster-choice-card ran-booster-transition-card__choice">
							<input
								type="radio"
								form="<?php echo esc_attr( $primary_form_id ); ?>"
								name="ran_booster_switch_dialog_target"
								value="<?php echo esc_attr( (string) $choice_index ); ?>"
								<?php checked( 0 === $choice_index ); ?>
								data-ran-booster-switch-target-radio="<?php echo esc_attr( (string) $choice_index ); ?>"
								data-choice-label="<?php echo esc_attr( $choice_form['label'] ); ?>"
								data-choice-tone="<?php echo esc_attr( $choice_tone ); ?>"
								data-choice-older-field="<?php echo esc_attr( $choice_form['older_checkbox'] ); ?>"
								data-choice-consent-label="<?php echo esc_attr( $choice_form['consent_label'] ); ?>"
								data-choice-fields="<?php echo esc_attr( (string) wp_json_encode( $choice_form['hidden'], JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT ) ); ?>"
							>
							<span class="ran-booster-choice-card__body">
								<strong class="ran-booster-choice-card__title"><?php echo esc_html( $choice_form['version'] ); ?></strong>
								<?php if ( '' !== $choice_form['choice_meta'] ) { ?>
									<span class="ran-booster-choice-card__description"><?php echo esc_html( $choice_form['choice_meta'] ); ?></span>
								<?php } ?>
							</span>
						</label>
					<?php } ?>
				</fieldset>
				<?php
				$target_body = (string) ob_get_clean();
			}
			$post_url = admin_url( 'admin-post.php' );
			?>
			<div data-ran-booster-switch-dialog-fragment data-ran-booster-dialog-title="<?php echo esc_attr( $copy['heading'] ); ?>" data-ran-booster-dialog-tone="<?php echo esc_attr( $initial_tone ); ?>" data-ran-booster-dialog-class="ran-booster-switch-dialog">
				<div class="ran-booster-switch-confirmation" data-ran-booster-switch-confirmation data-ran-booster-dialog-body>
					<?php
					self::render_transition_card(
						array(
							'tone'             => $initial_tone,
							'current_icon'     => 'git-branch',
							'current_value'    => $copy['current_value'],
							'current_meta'     => $copy['current_meta'],
							'connector'        => 'arrow',
							'target_icon'      => 'tag',
							'target_value'     => null !== $primary_form ? $primary_form['version'] : '',
							'target_meta'      => __( 'Built ZIP', 'ran-booster' ),
							'target_body_html' => $target_body,
						)
					);
					?>
					<?php if ( array() !== $copy['what_changes'] ) { ?>
						<div class="ran-booster-switch-confirmation__changes">
							<h3><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h3>
							<ul>
								<?php foreach ( $copy['what_changes'] as $change_line ) { ?>
									<li><?php echo esc_html( $change_line ); ?></li>
								<?php } ?>
							</ul>
						</div>
					<?php } ?>
					<?php
					echo '<div class="ran-booster-switch-confirmation__notice-slot" data-ran-booster-switch-notice-slot' . ( $has_matching ? ' aria-live="polite"' : '' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup and fixed attribute string; keeps container strictly :empty when no notice renders.
					if ( null !== $primary_form ) {
						$this->render_switch_notice( $primary_form['notice'], $primary_form['notice_intent'] );
					}
					echo '</div>';
					?>
					<?php
					\RAN\Admin\Component\AdminNotice::print(
						'error',
						'<p data-ran-booster-ui-notice-primary></p>',
						array(
							'id'         => 'ran-booster-switch-dialog-error',
							'attributes' => array(
								'hidden'   => true,
								'tabindex' => '-1',
								'data-ran-booster-admin-mutation-error' => true,
							),
						)
					);
					?>
					<?php if ( null !== $primary_form ) { ?>
						<form id="<?php echo esc_attr( $primary_form_id ); ?>" action="<?php echo esc_url( $post_url ); ?>" method="post" class="ran-booster-switch-confirmation__form" hx-post="<?php echo esc_url( wp_make_link_relative( $post_url ) ); ?>" hx-target="#ran-booster-switch-dialog-error" hx-swap="none" hx-sync="this:drop" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-switch-dialog-error" data-ran-booster-source-transition data-ran-booster-package-mutation>
							<?php $this->admin_post_fields( $operation, $package, $primary_form['nonce'] ); ?>
							<div data-ran-booster-switch-choice-hidden>
								<?php $this->render_double_encoded_hidden_inputs( $primary_form['hidden'] ); ?>
							</div>
							<?php $this->render_switch_consent( $primary_form['older_checkbox'] ); ?>
							<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
						</form>
					<?php } ?>
					<?php if ( $has_matching ) { ?>
						<div hidden data-ran-booster-switch-choice-notices>
							<?php foreach ( $forms as $choice_index => $choice_form ) { ?>
								<div data-ran-booster-switch-choice-notice="<?php echo esc_attr( (string) $choice_index ); ?>">
									<?php if ( 0 !== $choice_index ) { ?>
										<?php $this->render_switch_notice( $choice_form['notice'], $choice_form['notice_intent'] ); ?>
									<?php } ?>
								</div>
							<?php } ?>
						</div>
					<?php } ?>
				</div>
				<div class="ran-booster-switch-dialog__actions" data-ran-booster-dialog-footer>
					<button type="button" class="<?php echo esc_attr( $outline_button_class ); ?>" data-ran-booster-switch-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
					<?php if ( null !== $primary_form ) { ?>
						<button type="submit" form="<?php echo esc_attr( $primary_form_id ); ?>" class="<?php echo esc_attr( $confirm_classes ); ?>" data-ran-booster-switch-confirm data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( $copy['busy_message'] ); ?>" disabled><?php echo esc_html( $primary_form['label'] ); ?></button>
					<?php } ?>
				</div>
			</div>
			<?php
			return;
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
				<?php $this->render_switch_consent( $form['older_checkbox'], 'ran-booster-switch-confirmation-form-' . $index ); ?>
			<?php } ?>
			<div class="ran-booster-switch-panel__footer">
				<?php foreach ( $footer_forms as $index => $form ) { ?>
					<?php $footer_button_class = '' !== $form['older_checkbox'] ? $danger_button_class : $caution_button_class; ?>
					<?php $this->render_switch_confirmation_form( $package, $operation, $form, $footer_button_class, $copy['busy_message'], 'ran-booster-switch-confirmation-form-' . $index ); ?>
				<?php } ?>
				<a href="<?php echo esc_url( $cancel_url . '#ran-booster-advanced-source-settings' ); ?>" class="<?php echo esc_attr( $outline_link_class ); ?>" data-ran-booster-switch-releases-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
				<span class="ran-booster-switch-panel__footer-end">
					<?php TagReleaseWorkflowSnippet::render_trigger_button( $package, $status, 'switch_panel' ); ?>
				</span>
			</div>
			<?php foreach ( $target_forms as $form ) { ?>
				<?php $target_button_class = '' !== $form['older_checkbox'] ? $danger_button_class : $outline_button_class; ?>
				<div class="ran-booster-switch-confirmation__older-target" data-ran-booster-switch-older-target>
					<?php $this->render_switch_confirmation_form( $package, $operation, $form, $target_button_class, $copy['busy_message'], '', true ); ?>
				</div>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Renders double-encoded hidden inputs so literal entity-like release identities survive round-trip.
	 *
	 * @param array<string, string> $hidden
	 */
	private function render_double_encoded_hidden_inputs( array $hidden ): void {
		foreach ( $hidden as $name => $value ) {
			$escaped_hidden_value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
			?>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo $escaped_hidden_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like release, tag, or artifact identities survive browser attribute round-trip. ?>">
			<?php
		}
	}

	/**
	 * The single switch notice: error for downgrades, warning for fallback messages.
	 *
	 * @param 'error'|'warning' $intent
	 */
	private function render_switch_notice( string $message, string $intent = 'warning' ): void {
		if ( '' === $message ) {
			return;
		}
		$safe_intent = 'error' === $intent ? 'error' : 'warning';
		?>
		<div class="notice notice-<?php echo esc_attr( $safe_intent ); ?> inline ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $safe_intent ); ?> ran-booster-switch-confirmation__note" data-ran-booster-switch-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $safe_intent ); ?>"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $message ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( $safe_intent ); ?></div>
		<?php
	}

	private function switch_consent_label( string $older_field ): string {
		return '' !== $older_field
			? __( 'I understand this downgrades and replaces the installed files.', 'ran-booster' )
			: __( 'I understand this immediately replaces the installed files.', 'ran-booster' );
	}

	/**
	 * The checkbox every source switch needs before its button installs anything. A downgrade
	 * names the signed older-consent field the server enforces; any other switch is gated here only.
	 */
	private function render_switch_consent( string $older_field, string $form_id = '' ): void {
		$label = $this->switch_consent_label( $older_field );
		?>
		<label class="ran-booster-switch-confirmation__consent">
			<input type="checkbox"<?php echo '' !== $older_field ? ' name="' . esc_attr( $older_field ) . '" value="1"' : ''; ?><?php echo '' !== $form_id ? ' form="' . esc_attr( $form_id ) . '"' : ''; ?> required data-ran-booster-switch-consent>
			<span data-ran-booster-switch-consent-label><?php echo esc_html( $label ); ?></span>
		</label>
		<?php
	}

	/**
	 * The warning an older downgrade target adds to the switch notice; newer and same-version targets add none.
	 */
	private function switch_relationship_note( string $relationship, bool $branch ): string {
		if ( 'older' !== $relationship ) {
			return '';
		}

		return $branch
			? __( 'This branch version is older than what\'s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' )
			: __( 'This release is older than what\'s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' );
	}

	/**
	 * @param array{nonce:string,primary:bool,hidden:array<string,string>,older_checkbox:string,target_note?:string,label:string} $form
	 */
	private function render_switch_confirmation_form( PackageDisplayProjection $package, string $operation, array $form, string $button_class, string $busy_message, string $form_id, bool $inline_secondary = false ): void {
		$target_note = (string) ( $form['target_note'] ?? '' );
		?>
		<form<?php echo '' !== $form_id ? ' id="' . esc_attr( $form_id ) . '"' : ''; ?> action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="ran-booster-switch-confirmation__form" data-ran-booster-source-transition data-ran-booster-package-mutation>
			<?php $this->admin_post_fields( $operation, $package, $form['nonce'] ); ?>
			<?php foreach ( $form['hidden'] as $name => $value ) { ?>
				<?php $escaped_hidden_value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo $escaped_hidden_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like release, tag, or artifact identities survive browser attribute round-trip. ?>">
			<?php } ?>
			<?php if ( $inline_secondary ) { ?>
				<?php if ( '' !== $target_note ) { ?>
					<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php echo esc_html( $form['label'] ); ?></div><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo esc_html( $target_note ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
				<?php } ?>
				<?php $this->render_switch_consent( $form['older_checkbox'] ); ?>
				<div class="ran-booster-switch-confirmation__older-actions">
			<?php } ?>
			<button type="submit" class="<?php echo esc_attr( $button_class ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( $busy_message ); ?>"><?php echo esc_html( $form['label'] ); ?></button>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
			<?php if ( $inline_secondary ) { ?>
				</div>
			<?php } ?>
		</form>
		<?php
	}

	/** @param array<string,string> $nonce_actions */
	private function render_managed_candidate_browser( ?ReleaseTrackingStatus $status, array $nonce_actions, bool $enabled, string $display_name = '', bool $has_noscript_browse = false, string $release_view_url = '', bool $auto_load = false ): void {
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
		$post_url     = admin_url( 'admin-post.php' );
		$list_trigger = $auto_load ? 'load once, ran-booster:load-managed-releases once' : 'ran-booster:load-managed-releases once';
		?>
		<div
			class="ran-booster-managed-release-browser<?php echo $enabled ? '' : ' is-disabled'; ?>"
			data-ran-booster-managed-release-browser
			data-ran-booster-managed-release-browser-disabled="<?php echo $enabled ? 'false' : 'true'; ?>"
			<?php if ( $enabled && null !== $status ) { ?>
			data-ran-booster-managed-release-type="<?php echo esc_attr( $status->type() ); ?>"
			data-ran-booster-managed-release-identifier="<?php echo esc_attr( $status->identifier() ); ?>"
			data-ran-booster-managed-release-revision="<?php echo esc_attr( (string) $status->source_revision() ); ?>"
			data-ran-booster-managed-release-channel="<?php echo esc_attr( $status->channel() ); ?>"
			data-ran-booster-managed-release-post-url="<?php echo esc_url( $post_url ); ?>"
			data-ran-booster-managed-release-older="<?php echo 'manual' === $status->deployment_policy() ? 'true' : 'false'; ?>"
			data-ran-booster-managed-release-wordpress-url="<?php echo esc_url( $screen_url ); ?>"
			<?php } ?>
		>
			<div class="ran-booster-managed-release-browser__header">
				<h4 id="ran-booster-managed-release-browser-heading" tabindex="-1"><?php esc_html_e( 'Releases on the saved track', 'ran-booster' ); ?></h4>
			</div>
			<div id="ran-booster-managed-release-status" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>
			<?php if ( $enabled && null !== $status && '' !== $list_nonce && '' !== $inspect_nonce ) { ?>
				<form
					hidden
					method="post"
					action="<?php echo esc_url( $post_url ); ?>"
					hx-post="<?php echo esc_url( wp_make_link_relative( $post_url ) ); ?>"
					hx-trigger="<?php echo esc_attr( $list_trigger ); ?>"
					hx-target="#ran-booster-managed-release-results"
					hx-swap="innerHTML"
					hx-sync="this:replace"
					data-ran-booster-managed-release-list-form
				>
					<input type="hidden" name="action" value="ran_booster_managed_release_list">
					<input type="hidden" name="expected_type" value="<?php echo esc_attr( $status->type() ); ?>">
					<input type="hidden" name="expected_identifier" value="<?php echo esc_attr( $status->identifier() ); ?>">
					<input type="hidden" name="expected_source_revision" value="<?php echo esc_attr( (string) $status->source_revision() ); ?>">
					<input type="hidden" name="release_channel" value="<?php echo esc_attr( $status->channel() ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $list_nonce ); ?>">
				</form>
				<form
					id="ran-booster-managed-release-inspect-form"
					class="screen-reader-text"
					method="post"
					action="<?php echo esc_url( $post_url ); ?>"
					hx-post="<?php echo esc_url( wp_make_link_relative( $post_url ) ); ?>"
					hx-target="#ran-booster-package-mutation-error"
					hx-swap="none"
					hx-sync="this:drop"
					data-ran-booster-error-target="#ran-booster-package-mutation-error"
					data-ran-booster-managed-release-inspect-form
				>
					<input type="hidden" name="action" value="ran_booster_managed_release_inspect">
					<input type="hidden" name="expected_type" value="<?php echo esc_attr( $status->type() ); ?>">
					<input type="hidden" name="expected_identifier" value="<?php echo esc_attr( $status->identifier() ); ?>">
					<input type="hidden" name="expected_source_revision" value="<?php echo esc_attr( (string) $status->source_revision() ); ?>">
					<input type="hidden" name="release_channel" value="<?php echo esc_attr( $status->channel() ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $inspect_nonce ); ?>">
					<span id="ran-booster-managed-release-inspect-fields">
						<input type="hidden" name="release_id" value="">
						<input type="hidden" name="release_tag" value="">
						<input type="hidden" name="release_version" value="">
					</span>
					<input type="hidden" name="wordpress_screen_url" value="<?php echo esc_attr( $screen_url ); ?>">
					<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				</form>
			<?php } ?>
			<div id="ran-booster-managed-release-results" data-ran-booster-managed-release-results>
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
					<p class="ran-booster-release-candidates__note"><?php echo $enabled ? esc_html__( 'Checking published releases…', 'ran-booster' ) : esc_html__( 'Published release browsing is currently unavailable.', 'ran-booster' ); ?></p>
				</div>
			</div>
			<?php if ( ! $has_noscript_browse ) { ?>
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
		</div>
		<?php
	}

	/**
	 * Render the Update source footer Review button slot, shared by initial render and HTMX OOB swaps.
	 */
	private function render_managed_review_slot(
		bool $enabled,
		string $label,
		bool $primary,
		string $reason,
		bool $repository_changed_blocked = false,
		bool $working_copy_blocked = false,
		string $describedby = 'ran-booster-managed-release-review-reason',
		bool $oob = false
	): void {
		$hard_blocked = $repository_changed_blocked || $working_copy_blocked;
		$can_submit   = $enabled && ! $hard_blocked;
		$button_type  = 'button';
		if ( $can_submit ) {
			$button_type = 'submit';
		}
		$classes = $can_submit && $primary
			? \RAN\Admin\Component\ButtonClasses::primary()
			: \RAN\Admin\Component\ButtonClasses::secondary();
		?>
		<span id="ran-booster-managed-release-review-slot" class="ran-booster-reason-tooltip"<?php echo $can_submit ? '' : ' data-ran-booster-reason-tooltip'; ?><?php echo $oob ? ' hx-swap-oob="outerHTML"' : ''; ?>>
			<button
				id="ran-booster-managed-release-review-button"
				type="<?php echo esc_attr( $button_type ); ?>"
				<?php echo $can_submit ? 'form="ran-booster-managed-release-inspect-form"' : ''; ?>
				class="<?php echo esc_attr( $classes ); ?>"
				<?php echo $hard_blocked ? 'disabled="disabled"' : ''; ?>
				<?php echo $repository_changed_blocked ? 'data-ran-booster-repository-changed="1"' : ''; ?>
				<?php echo $working_copy_blocked ? 'data-ran-booster-working-copy="1"' : ''; ?>
				aria-disabled="<?php echo $can_submit ? 'false' : 'true'; ?>"
				<?php echo $can_submit ? '' : 'aria-describedby="' . esc_attr( $describedby ) . '" title="' . esc_attr( $reason ) . '"'; ?>
				data-ran-booster-managed-release-review
				data-ran-booster-busy-label="<?php esc_attr_e( 'Checking…', 'ran-booster' ); ?>"
				data-ran-booster-busy-message="<?php esc_attr_e( 'Checking the selected release. This can take a few seconds.', 'ran-booster' ); ?>"
			><?php echo esc_html( $label ); ?></button>
			<span id="ran-booster-managed-release-review-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-managed-release-review-reason hidden><?php echo esc_html( $can_submit ? '' : $reason ); ?></span>
		</span>
		<?php
	}

	/**
	 * Render HTMX OOB slots for the managed candidate list: Review button, inspect fields, polite status, and Go-back copy.
	 */
	private function render_managed_candidate_oob_slots(
		bool $review_enabled,
		string $review_label,
		bool $review_primary,
		string $review_reason,
		string $selected_id,
		string $selected_tag,
		string $selected_version,
		string $announce,
		?ReleaseTrackingStatus $status,
		string $go_back_version = ''
	): void {
		$this->render_managed_review_slot( $review_enabled, $review_label, $review_primary, $review_reason, oob: true );
		?>
		<span id="ran-booster-managed-release-inspect-fields" hx-swap-oob="outerHTML">
			<input type="hidden" name="release_id" value="<?php echo esc_attr( $selected_id ); ?>">
			<input type="hidden" name="release_tag" value="<?php echo esc_attr( $selected_tag ); ?>">
			<input type="hidden" name="release_version" value="<?php echo esc_attr( $selected_version ); ?>">
		</span>
		<div id="ran-booster-managed-release-status" hx-swap-oob="innerHTML"><?php echo esc_html( $announce ); ?></div>
		<?php
		if ( null !== $status && 'stable' === $status->channel() && '' !== self::preview_version( $status->installed_version() ) ) {
			if ( '' !== $go_back_version ) {
				?>
				<p id="ran-booster-release-track-go-back" data-ran-booster-release-track-go-back hx-swap-oob="outerHTML"><?php echo esc_html( sprintf( /* translators: %s: available stable release version without leading v. */ __( 'To go back sooner, choose v%s below.', 'ran-booster' ), $go_back_version ) ); ?></p>
				<?php
			} else {
				?>
				<p id="ran-booster-release-track-go-back" data-ran-booster-release-track-go-back hidden hx-swap-oob="outerHTML"></p>
				<?php
			}
		}
	}

	/**
	 * Render the HTMX candidate-list results partial for the Managed Release Browser (#1605).
	 *
	 * @param array{code:string,successful:bool,data:array<string,mixed>} $outcome
	 */
	public function render_managed_candidate_results( array $outcome, ?ReleaseTrackingStatus $status, string $channel ): void {
		$data             = $outcome['data'];
		$policy           = null !== $status ? $status->deployment_policy() : '';
		$older_allowed    = 'manual' === $policy;
		$can_inspect      = static fn ( string $rel ): bool => in_array( $rel, array( 'newer', 'same' ), true ) || ( 'older' === $rel && $older_allowed );
		$is_comparable    = static fn ( string $rel ): bool => 'older' === $rel || $can_inspect( $rel );
		$review_enabled   = false;
		$review_label     = __( 'Review release', 'ran-booster' );
		$review_primary   = false;
		$review_reason    = __( 'Select a release from the list above to review it.', 'ran-booster' );
		$selected_id      = '';
		$selected_tag     = '';
		$selected_version = '';
		$go_back_version  = '';
		$announce         = '';

		if ( ! $outcome['successful'] || ! in_array( $outcome['code'], array( 'release_candidates_available', 'no_releases' ), true ) ) {
			$lookup_hint      = $data['lookup_hint'] ?? null;
			$rate_limit       = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
			$provider_failure = is_string( $data['provider_failure'] ?? null ) ? $data['provider_failure'] : '';
			$failure_html     = match ( true ) {
				null !== $lookup_hint || 'rate_limited' === ( $data['rejection_reason'] ?? '' ) => ProviderFailure::rate_limit_html( $rate_limit ) . ReleaseDiagnosticPresenter::lookup_hint_html( $lookup_hint ),
				'' !== $this->diagnostics->provider_failure_message( $provider_failure ) => esc_html( $this->diagnostics->provider_failure_message( $provider_failure ) ),
				in_array( $outcome['code'], array( 'source_changed', 'invalid_request' ), true ) => esc_html__( 'Refresh the package page and try again.', 'ran-booster' ),
				default => esc_html__( 'Booster could not list releases for this package. Try again.', 'ran-booster' ),
			};
			$announce      = wp_strip_all_tags( $failure_html );
			$review_reason = __( 'Releases could not be loaded. Use Check now and try again.', 'ran-booster' );
			?>
			<div data-ran-booster-managed-release-results-fragment>
				<?php
				\RAN\Admin\Component\AdminNotice::print(
					'warning',
					'<p data-ran-booster-managed-release-error-message>' . $failure_html . '</p>',
					array(
						'classes'    => array( 'ran-booster-managed-release-browser__notice' ),
						'attributes' => array(
							'role' => 'alert',
							'data-ran-booster-managed-release-error' => true,
						),
					)
				);
				?>
			</div>
			<?php
			$this->render_managed_candidate_oob_slots( false, $review_label, false, $review_reason, '', '', '', $announce, $status );
			return;
		}

		$raw_releases = is_array( $data['candidates'] ?? null ) ? array_slice( $data['candidates'], 0, 8 ) : array();
		if ( 'no_releases' === $outcome['code'] || array() === $raw_releases ) {
			$empty_text    = __( 'No eligible releases were found in this search.', 'ran-booster' );
			$review_reason = __( 'No eligible releases are available to review.', 'ran-booster' );
			?>
			<div data-ran-booster-managed-release-results-fragment>
				<fieldset class="ran-booster-release-candidates" data-ran-booster-managed-release-candidates>
					<legend class="screen-reader-text"><?php esc_html_e( 'Available published releases', 'ran-booster' ); ?></legend>
					<div data-ran-booster-managed-release-candidate-list>
						<p class="ran-booster-release-candidate"><?php echo esc_html( $empty_text ); ?></p>
					</div>
				</fieldset>
				<?php $this->render_listing_observations( $data ); ?>
			</div>
			<?php
			$this->render_managed_candidate_oob_slots( false, $review_label, false, $review_reason, '', '', '', $empty_text, $status );
			return;
		}

		$releases          = array_values( array_filter( $raw_releases, 'is_array' ) );
		$inspectable       = array_values( array_filter( $releases, static fn ( array $c ): bool => $can_inspect( (string) ( $c['version_relationship'] ?? '' ) ) ) );
		$newer_candidate   = null;
		$installed_cand    = null;
		$installed_insp    = null;
		$latest_stable     = null;
		$latest_prerelease = null;
		$has_older         = false;
		$has_non_older     = false;

		foreach ( $releases as $index => $candidate ) {
			$rel = (string) ( $candidate['version_relationship'] ?? '' );
			$pre = ! empty( $candidate['prerelease'] );
			if ( 'older' === $rel ) {
				$has_older = true;
			} else {
				$has_non_older = true;
			}
			if ( null === $installed_cand && 'same' === $rel ) {
				$installed_cand = $index;
			}
			if ( null === $latest_stable && ! $pre && $is_comparable( $rel ) ) {
				$latest_stable = $index;
			}
		}

		$preferred_index = null;
		foreach ( $releases as $index => $candidate ) {
			if ( $can_inspect( (string) ( $candidate['version_relationship'] ?? '' ) ) ) {
				$preferred_index = $index;
				break;
			}
		}
		$preferred_index ??= 0;

		if ( ! empty( $releases[ $preferred_index ]['prerelease'] ) && $is_comparable( (string) ( $releases[ $preferred_index ]['version_relationship'] ?? '' ) ) ) {
			$latest_prerelease = $preferred_index;
		}

		$preselected_index = null;
		foreach ( $releases as $index => $candidate ) {
			$rel = (string) ( $candidate['version_relationship'] ?? '' );
			if ( ! $can_inspect( $rel ) ) {
				continue;
			}
			if ( 'same' === $rel && null === $installed_insp ) {
				$installed_insp = $index;
			}
			if ( 'newer' === $rel && null === $newer_candidate ) {
				$newer_candidate = $index;
			}
		}
		$preselected_index = $installed_insp ?? $newer_candidate ?? ( array() !== $inspectable ? $preferred_index : null );

		$visible_indices = array( $preferred_index );
		if ( null !== $installed_cand && ! in_array( $installed_cand, $visible_indices, true ) ) {
			$visible_indices[] = $installed_cand;
		}
		$earlier_indices   = array_values( array_diff( array_keys( $releases ), $visible_indices ) );
		$earlier_has_older = false;
		foreach ( $earlier_indices as $idx ) {
			if ( 'older' === ( $releases[ $idx ]['version_relationship'] ?? '' ) ) {
				$earlier_has_older = true;
				break;
			}
		}

		if ( 'disabled' !== $policy ) {
			foreach ( $releases as $candidate ) {
				if ( empty( $candidate['prerelease'] ) && in_array( (string) ( $candidate['version_relationship'] ?? '' ), array( 'same', 'older' ), true ) ) {
					$go_back_version = ltrim( (string) ( $candidate['version'] ?? '' ), 'vV' );
					break;
				}
			}
		}

		if ( null !== $preselected_index ) {
			$chosen           = $releases[ $preselected_index ];
			$selected_id      = (string) ( $chosen['release_id'] ?? '' );
			$selected_tag     = (string) ( $chosen['tag'] ?? '' );
			$selected_version = (string) ( $chosen['version'] ?? '' );
			$review_enabled   = true;
			/* translators: %s: selected release version. */
			$review_label   = sprintf( __( 'Review %s', 'ran-booster' ), $selected_version );
			$review_primary = 'newer' === ( $chosen['version_relationship'] ?? '' );
			$review_reason  = '';
			$announce       = __( 'Releases loaded', 'ran-booster' );
		} elseif ( $has_non_older ) {
			$review_reason = __( 'Version comparison unavailable.', 'ran-booster' );
			$announce      = __( 'Version comparison unavailable', 'ran-booster' );
		} else {
			$review_reason = __( 'No current or newer release is available to review.', 'ran-booster' );
			$announce      = __( 'No current or newer published release found', 'ran-booster' );
		}

		$render_row = function ( int $index ) use ( $releases, $can_inspect, $is_comparable, $latest_stable, $latest_prerelease, $preselected_index ): void {
			$candidate   = $releases[ $index ];
			$rel         = (string) ( $candidate['version_relationship'] ?? '' );
			$version     = (string) ( $candidate['version'] ?? '' );
			$tag         = (string) ( $candidate['tag'] ?? '' );
			$release_id  = (string) ( $candidate['release_id'] ?? '' );
			$comparable  = $is_comparable( $rel );
			$choice_name = match ( true ) {
				$comparable && $index === $latest_stable     => __( 'Latest stable', 'ran-booster' ),
				$comparable && $index === $latest_prerelease => __( 'Latest pre-release', 'ran-booster' ),
				! empty( $candidate['prerelease'] )          => __( 'Pre-release', 'ran-booster' ),
				default                                      => '',
			};
			$marker = match ( true ) {
				'older' === $rel     => __( 'Older than installed', 'ran-booster' ),
				'same' === $rel      => __( 'Installed', 'ran-booster' ),
				! $can_inspect( $rel ) => __( 'Version comparison unavailable', 'ran-booster' ),
				default              => __( 'Newer than installed', 'ran-booster' ),
			};
			$display_tag = preg_replace( '/^v/i', '', $tag ) === $version ? '' : $tag;
			$label_parts = array_filter( array( $version, $display_tag, $choice_name, $marker ), static fn ( string $part ): bool => '' !== $part );
			$is_disabled = ! $can_inspect( $rel );
			$is_checked  = $index === $preselected_index;
			?>
			<label class="ran-booster-release-candidate">
				<input
					type="radio"
					name="ran_booster_managed_release_candidate"
					value="<?php echo esc_attr( $release_id ); ?>"
					data-release-id="<?php echo esc_attr( $release_id ); ?>"
					data-release-tag="<?php echo esc_attr( $tag ); ?>"
					data-release-version="<?php echo esc_attr( $version ); ?>"
					data-release-relationship="<?php echo esc_attr( $rel ); ?>"
					<?php disabled( $is_disabled ); ?>
					<?php checked( $is_checked ); ?>
				>
				<span><?php echo esc_html( implode( ' · ', $label_parts ) ); ?></span>
			</label>
			<?php
		};
		$installed_version = is_string( $data['installed_version'] ?? null ) ? $data['installed_version'] : '';
		?>
		<div data-ran-booster-managed-release-results-fragment>
			<fieldset class="ran-booster-release-candidates" data-ran-booster-managed-release-candidates>
				<legend class="screen-reader-text"><?php esc_html_e( 'Available published releases', 'ran-booster' ); ?></legend>
				<div data-ran-booster-managed-release-candidate-list>
					<?php foreach ( $visible_indices as $idx ) { ?>
						<?php $render_row( $idx ); ?>
					<?php } ?>
					<?php if ( '' !== $installed_version && null === $installed_cand ) { ?>
						<p class="ran-booster-release-candidate ran-booster-release-installed-version">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: installed package version. */
									__( 'Installed version: %s', 'ran-booster' ),
									$installed_version
								)
							);
							?>
						</p>
					<?php } ?>
					<?php if ( ! $older_allowed && $has_older && ! $earlier_has_older ) { ?>
						<p><?php esc_html_e( 'Older releases need Updates set to Manual.', 'ran-booster' ); ?></p>
					<?php } ?>
					<?php if ( array() !== $earlier_indices ) { ?>
						<?php
						$earlier_summary = sprintf(
							/* translators: %d: number of earlier releases. */
							_n( 'Show %d earlier release', 'Show %d earlier releases', count( $earlier_indices ), 'ran-booster' ),
							count( $earlier_indices )
						);
						ob_start();
						if ( ! $older_allowed && $earlier_has_older ) {
							echo '<p>' . esc_html__( 'Older releases need Updates set to Manual.', 'ran-booster' ) . '</p>';
						}
						foreach ( $earlier_indices as $idx ) {
							$render_row( $idx );
						}
						\RAN\Admin\Component\AdminDisclosure::print(
							'managed-earlier-releases',
							$earlier_summary,
							(string) ob_get_clean(),
							array( 'label_html' => '<span class="ran-booster-disclosure__label">' . esc_html( $earlier_summary ) . '</span>' )
						);
						?>
					<?php } ?>
					<?php if ( null === $preselected_index && ! $has_non_older && 'prerelease' === $channel ) { ?>
						<?php
						\RAN\Admin\Component\AdminNotice::print_text(
							'warning',
							__( 'Preview track currently offers only versions older than installed. WordPress Updates will not downgrade this package.', 'ran-booster' ),
							array(
								'classes' => array( 'ran-booster-release-candidate__warning' ),
								'scope'   => 'global',
							)
						);
						?>
					<?php } ?>
				</div>
			</fieldset>
			<?php $this->render_listing_observations( $data ); ?>
		</div>
		<?php
		$this->render_managed_candidate_oob_slots( $review_enabled, $review_label, $review_primary, $review_reason, $selected_id, $selected_tag, $selected_version, $announce, $status, $go_back_version );
	}

	/**
	 * Render bounded release listing diagnostics (search depth, skipped drafts/prereleases/unqualified).
	 *
	 * @param array<string, mixed> $data
	 */
	private function render_listing_observations( array $data ): void {
		$lines = array();
		if ( true === ( $data['search_exhausted'] ?? null ) ) {
			$lines[] = __( 'The release search stopped at its limit. Older eligible releases may not be shown.', 'ran-booster' );
		}
		$report = is_array( $data['diagnostics'] ?? null ) ? $data['diagnostics'] : null;
		if ( null === $report ) {
			if ( is_array( $data['candidates'] ?? null ) && array() === $data['candidates'] ) {
				$lines[] = __( 'Skipped-release details are unavailable for this search.', 'ran-booster' );
			}
		} else {
			$scanned = is_int( $report['scanned_count'] ?? null ) ? $report['scanned_count'] : 0;
			$dropped = is_int( $report['dropped_count'] ?? null ) ? $report['dropped_count'] : 0;
			if ( $dropped > 0 ) {
				/* translators: 1: number of release records scanned, 2: number rejected by listing rules. */
				$lines[] = sprintf( __( '%1$d release records checked; %2$d skipped by listing rules.', 'ran-booster' ), $scanned, $dropped );
			}
			$reasons = array(
				'release_metadata_invalid'    => __( 'Release metadata is invalid.', 'ran-booster' ),
				'release_immutable_invalid'   => __( 'The release immutable field is missing or invalid.', 'ran-booster' ),
				'release_publication_invalid' => __( 'The release publication time is invalid.', 'ran-booster' ),
				'release_page_invalid'        => __( 'The release page does not match this repository.', 'ran-booster' ),
				'release_draft'               => __( 'Draft releases are excluded.', 'ran-booster' ),
				'tag_not_version'             => __( 'The release tag is not an accepted version.', 'ran-booster' ),
				'prerelease_not_allowed'      => __( 'Pre-releases are excluded from the selected track.', 'ran-booster' ),
			);
			$drops   = is_array( $report['drops'] ?? null ) ? array_slice( $report['drops'], 0, 8 ) : array();
			foreach ( $drops as $drop ) {
				if ( ! is_array( $drop ) || ! is_string( $drop['reason'] ?? null ) || ! array_key_exists( $drop['reason'], $reasons ) ) {
					continue;
				}
				$tag     = is_string( $drop['tag'] ?? null ) ? $drop['tag'] : '';
				$lines[] = '' !== $tag
					/* translators: 1: screened original release tag, 2: fixed reason the release was skipped. */
					? sprintf( __( '%1$s: %2$s', 'ran-booster' ), $tag, $reasons[ $drop['reason'] ] )
					: $reasons[ $drop['reason'] ];
			}
			if ( true === ( $report['truncated'] ?? null ) ) {
				$lines[] = __( 'The skipped-release sample is incomplete. Counts include skips not shown here.', 'ran-booster' );
			}
		}
		if ( array() === $lines ) {
			return;
		}
		?>
		<div class="description" data-ran-booster-release-observations role="status" aria-live="polite">
			<?php foreach ( $lines as $line ) { ?>
				<p><?php echo esc_html( $line ); ?></p>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Render the HTMX Review release dialog fragment for Managed Release Browser inspection (#1605).
	 *
	 * @param array{code:string,successful:bool,data:array<string,mixed>} $outcome
	 */
	public function render_managed_release_review_dialog(
		array $outcome,
		string $type,
		string $identifier,
		int $revision,
		string $channel,
		string $screen_url,
		string $policy,
		string $requested_version
	): void {
		$data                 = $outcome['data'];
		$outline_button_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' );
		$primary_button_class = \RAN\Admin\Component\ButtonClasses::primary();
		$primary_link_class   = \RAN\Admin\Component\ButtonClasses::primary( false, true );
		/* translators: %s: selected release version. */
		$dialog_title = '' !== $requested_version ? sprintf( __( 'Review %s', 'ran-booster' ), $requested_version ) : __( 'Review release', 'ran-booster' );
		$post_url     = admin_url( 'admin-post.php' );
		$screen_label = 'theme' === $type ? __( 'Open WordPress Themes', 'ran-booster' ) : __( 'Open WordPress Plugins', 'ran-booster' );

		$render_chosen_form = static function ( array $fields, string $relationship, string $version, string $label_override = '' ) use ( $type, $identifier, $revision, $channel, $post_url, $primary_button_class ): array {
			$form_id = 'ran-booster-managed-release-form';
			$values  = array(
				'action'                   => 'ran_booster_release_install_chosen',
				'expected_type'            => $type,
				'expected_identifier'      => $identifier,
				'expected_source_revision' => (string) $revision,
				'release_channel'          => $channel,
			) + $fields;
			if ( '' !== $label_override ) {
				$button_label = $label_override;
			} elseif ( 'same' === $relationship ) {
				/* translators: %s: selected release version. */
				$button_label = sprintf( _x( 'Reinstall %s', 'chosen release version', 'ran-booster' ), $version );
			} elseif ( 'older' === $relationship ) {
				/* translators: %s: selected release version. */
				$button_label = sprintf( __( 'Downgrade to %s', 'ran-booster' ), $version );
			} else {
				/* translators: %s: release version to install. */
				$button_label = sprintf( __( 'Upgrade to %s', 'ran-booster' ), $version );
			}
			/* translators: %s: versioned installation action, such as Upgrade to 2.0. */
			$title = sprintf( __( '%s?', 'ran-booster' ), $button_label );
			ob_start();
			\RAN\Admin\Component\AdminNotice::print(
				'error',
				'<p data-ran-booster-ui-notice-primary></p>',
				array(
					'id'         => 'ran-booster-managed-release-dialog-error',
					'attributes' => array(
						'hidden'   => true,
						'tabindex' => '-1',
						'data-ran-booster-admin-mutation-error' => true,
					),
				)
			);
			?>
			<form
				id="<?php echo esc_attr( $form_id ); ?>"
				class="ran-booster-switch-confirmation__form"
				method="post"
				action="<?php echo esc_url( $post_url ); ?>"
				hx-post="<?php echo esc_url( wp_make_link_relative( $post_url ) ); ?>"
				hx-target="#ran-booster-managed-release-dialog-error"
				hx-swap="none"
				hx-sync="this:drop"
				data-ran-booster-enhanced-mutation
				data-ran-booster-package-mutation
				data-ran-booster-error-target="#ran-booster-managed-release-dialog-error"
			>
				<?php foreach ( $values as $name => $value ) { ?>
					<?php $escaped_value = htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $name ); ?>" value="<?php echo $escaped_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded for exact browser round-trip. ?>">
				<?php } ?>
				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				<?php if ( 'older' === $relationship ) { ?>
					<p class="ran-booster-switch-dialog__database"><?php esc_html_e( 'Installing the older release replaces the package files. Database changes will remain. Have a recent database backup ready.', 'ran-booster' ); ?></p>
					<label class="ran-booster-switch-dialog__consent">
						<input type="checkbox" name="confirm_older" value="1" required data-ran-booster-switch-consent>
						<span><?php esc_html_e( "I understand the database won't be rolled back.", 'ran-booster' ); ?></span>
					</label>
				<?php } ?>
			</form>
			<?php
			$form_html = (string) ob_get_clean();
			ob_start();
			?>
			<button
				type="submit"
				form="<?php echo esc_attr( $form_id ); ?>"
				class="<?php echo esc_attr( $primary_button_class ); ?>"
				<?php disabled( 'older' === $relationship ); ?>
				data-ran-booster-busy-label="<?php esc_attr_e( 'Installing…', 'ran-booster' ); ?>"
				data-ran-booster-busy-message="<?php esc_attr_e( 'Installing the selected release. This can take a few seconds.', 'ran-booster' ); ?>"
			><?php echo esc_html( $button_label ); ?></button>
			<?php
			$button_html = (string) ob_get_clean();

			return array(
				'title'  => $title,
				'form'   => $form_html,
				'button' => $button_html,
			);
		};

		$footer_action_html = '';
		$body_html          = '';

		if ( ! $outcome['successful'] || 'release_ready' !== $outcome['code'] ) {
			$reason = is_string( $data['rejection_reason'] ?? null ) ? $data['rejection_reason'] : '';
			if ( 'unable_to_check' === $outcome['code'] && 'rate_limited' === $reason ) {
				$rate_limit = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
				ob_start();
				\RAN\Admin\Component\AdminNotice::print(
					'warning',
					'<p>' . ProviderFailure::rate_limit_html( $rate_limit ) . ReleaseDiagnosticPresenter::lookup_hint_html( $data['lookup_hint'] ?? null ) . '</p>',
					array(
						'attributes' => array( 'role' => 'alert' ),
					)
				);
				$body_html = (string) ob_get_clean();
			} else {
				$reasons          = is_array( $data['rejection_reasons'] ?? null ) ? array_values( array_filter( $data['rejection_reasons'], 'is_string' ) ) : array();
				$rejection        = $this->diagnostics->managed_inspection_rejection_message( $reason, $outcome['code'], is_string( $data['requires_php'] ?? null ) ? $data['requires_php'] : '', is_string( $data['requires_wordpress'] ?? null ) ? $data['requires_wordpress'] : '', $reasons );
				$provider_failure = 'unable_to_check' === $outcome['code'] && is_string( $data['provider_failure'] ?? null )
					? $this->diagnostics->provider_failure_message( $data['provider_failure'] )
					: '';
				$message          = '' !== $rejection
					? $rejection
					: ( '' !== $provider_failure
						? $provider_failure
						: __( 'Booster could not check the selected release. Use Check now and try again.', 'ran-booster' ) );
				$body_html        = '<p role="status">' . esc_html( $message ) . '</p>';
			}
		} else {
			$version           = is_string( $data['version'] ?? null ) ? $data['version'] : '';
			$relationship      = is_string( $data['version_relationship'] ?? null ) ? $data['version_relationship'] : '';
			$installed_version = is_string( $data['installed_version'] ?? null ) ? $data['installed_version'] : '';
			$can_inspect       = in_array( $relationship, array( 'newer', 'same' ), true ) || ( 'older' === $relationship && 'manual' === $policy );
			if ( ! $can_inspect || '' === $version ) {
				$blocked_reason = 'older' === $relationship
					? __( 'Older releases need Updates set to Manual.', 'ran-booster' )
					: __( 'Version comparison unavailable', 'ran-booster' );
				$body_html      = '<p role="status">' . esc_html( $blocked_reason ) . '</p>';
			} else {
				$body_html = '<p role="status">' . esc_html(
					sprintf(
						/* translators: 1: installed package version, 2: selected release version. */
						__( 'Installed: %1$s → Selected: %2$s', 'ran-booster' ),
						$installed_version,
						$version
					)
				) . '</p>';
				$chosen = is_array( $data['chosen_install'] ?? null ) ? $data['chosen_install'] : array();
				if ( '' !== (string) ( $chosen['_wpnonce'] ?? '' ) && '' !== (string) ( $chosen['artifact_identity'] ?? '' ) && '' !== (string) ( $chosen['artifact_sha256'] ?? '' ) ) {
					$built              = $render_chosen_form( $chosen, $relationship, $version );
					$dialog_title       = $built['title'];
					$body_html         .= $built['form'];
					$footer_action_html = $built['button'];
				} else {
					$refusal     = is_string( $data['chosen_refusal'] ?? null ) ? $data['chosen_refusal'] : '';
					$screen_link = '' !== $screen_url ? '<p><a href="' . esc_url( $screen_url ) . '">' . esc_html( $screen_label ) . '</a></p>' : '';
					$native_url  = is_string( $data['native_update_url'] ?? null ) ? $data['native_update_url'] : '';
					if ( 'native_offer' === $refusal ) {
						if ( '' !== $native_url ) {
							/* translators: %s: release version. */
							$update_label       = sprintf( __( 'Update to %s', 'ran-booster' ), $version );
							$footer_action_html = '<a class="' . esc_attr( $primary_link_class ) . '" href="' . esc_url( $native_url ) . '" data-ran-booster-review-native-update>' . esc_html( $update_label ) . '</a>';
						} else {
							$body_html .= $screen_link;
						}
					} elseif ( 'manual_required' === $refusal ) {
						if ( 'older' === $relationship ) {
							$body_html .= '<p>' . esc_html__( 'Older releases need Updates set to Manual.', 'ran-booster' ) . '</p>';
						} else {
							$effective_policy = is_string( $data['deployment_policy'] ?? null ) && '' !== $data['deployment_policy'] ? $data['deployment_policy'] : $policy;
							$body_html       .= '<p>' . esc_html(
								'automatic' === $effective_policy
									? __( "This release passed inspection. Choosing a release needs Updates set to Manual, so WordPress doesn't replace it with the newest release.", 'ran-booster' )
									: __( 'This release passed inspection. Choosing a release needs Updates set to Manual.', 'ran-booster' )
							) . '</p>';
							$manual           = is_array( $data['manual_install'] ?? null ) ? $data['manual_install'] : array();
							if ( '1' === ( $manual['switch_to_manual'] ?? '' ) && '' !== (string) ( $manual['_wpnonce'] ?? '' ) ) {
								$manual_label = 'same' === $relationship
									/* translators: %s: selected release version. */
									? sprintf( __( 'Set to Manual and reinstall %s', 'ran-booster' ), $version )
									/* translators: %s: selected release version. */
									: sprintf( __( 'Set to Manual and install %s', 'ran-booster' ), $version );
								$built              = $render_chosen_form( $manual, $relationship, $version, $manual_label );
								$body_html         .= $built['form'];
								$footer_action_html = $built['button'];
							}
						}
					} else {
						$refusal_messages = array(
							'forced_off'     => __( "Updates are turned off by this site's configuration.", 'ran-booster' ),
							'blocked'        => __( 'Resolve the repository notice above before reviewing a release.', 'ran-booster' ),
							'ineligible'     => __( 'The installed plugin or theme identity is not eligible for published release tracking.', 'ran-booster' ),
							'source_changed' => __( 'Package settings changed after this browser page was opened. Refresh the page, review the current settings, then try again.', 'ran-booster' ),
							'self_target'    => __( 'Booster itself cannot be installed from this picker. Use WordPress Updates instead.', 'ran-booster' ),
						);
						if ( array_key_exists( $refusal, $refusal_messages ) ) {
							$body_html .= '<p>' . esc_html( $refusal_messages[ $refusal ] ) . '</p>';
							if ( 'self_target' === $refusal ) {
								$body_html .= $screen_link;
							}
						} else {
							$body_html .= '<p>' . esc_html(
								'same' === $relationship
									? __( 'This release matches the installed version. Reinstallation is unavailable.', 'ran-booster' )
									: __( 'This release passed inspection. Installation from this picker is unavailable.', 'ran-booster' )
							) . '</p>';
							if ( 'newer' === $relationship ) {
								$body_html .= $screen_link;
							}
						}
					}
				}
			}
		}
		?>
		<div data-ran-booster-managed-review-fragment data-ran-booster-dialog-title="<?php echo esc_attr( $dialog_title ); ?>" data-ran-booster-dialog-class="ran-booster-switch-dialog">
			<div class="ran-booster-switch-dialog" data-ran-booster-dialog-body>
				<?php echo $body_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every text, attribute, and URL inside $body_html is escaped above. ?>
			</div>
			<div class="ran-booster-switch-dialog__actions" data-ran-booster-dialog-footer>
				<button type="button" class="<?php echo esc_attr( $outline_button_class ); ?>" data-ran-booster-switch-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<?php echo $footer_action_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped submit button or update link built above. ?>
			</div>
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
			<?php
			$this->render_managed_review_slot(
				false,
				__( 'Review release', 'ran-booster' ),
				false,
				$review_reason,
				$repository_changed_blocked,
				$working_copy_blocked,
				$review_describedby
			);
			?>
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
	 * Route package create/edit advanced source rendering to prospective setup or release settings.
	 *
	 * @param array<string,string> $nonce_actions
	 * @param array{providers?:list<string>,list_candidates?:string,inspect?:string,install?:string} $prospective
	 * @param list<array{name:string,url:string,type:string,view_all?:bool}> $repository_conflict
	 * @param array{relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version?:string,matching_release?:array{relationship:'same'|'older',release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,confirmed_installed_version:string}}|null $switch_confirmation
	 * @param list<array{version:string,tag:string,prerelease:bool,version_relationship?:string}> $browse_candidates
	 * @param array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null $last_check The stored release check; false when it cannot be read.
	 * @param ReturnConfirmation|null $return_confirmation
	 * @param ReturnLookup|null $return_lookup
	 * @param RepositoryState|null $repository_state
	 * @param StoredSwitchCheckRecord|null $kept_switch_check
	 * @param array<string, mixed>|null $return_branch_list
	 * @param array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>}|null $last_update_outcome
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $prospective is retained in the signature for positional caller compatibility; prospective nonces live in localized config.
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
		string $operation_notice_html = '',
		array $repository_conflict = array(),
		bool $updates_forced_off = false,
		?array $switch_confirmation = null,
		string $browse_message = '',
		array $browse_candidates = array(),
		array|false|null $last_check = null,
		bool $return_provider_available = true,
		?array $return_confirmation = null,
		?string $manage_credentials_url = null,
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
		string $working_copy_notice_id = '',
		?array $last_update_outcome = null
	): void {
		if ( ! in_array( $mode, array( 'create', 'edit' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}
		if ( 'create' === $mode ) {
			$this->render_prospective_setup( $type );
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
			$this->render_settings( $package, $status, $page_url, $selected_channel, $nonce_actions, $operation_notice_html, $repository_conflict, $updates_forced_off, $switch_confirmation, $browse_message, $browse_candidates, $last_check, $return_provider_available, $return_confirmation, $manage_credentials_url, $release_immutable, $return_notice_html, $return_lookup, $return_branch_input, $repository_state, $kept_switch_check, $switch_releases_open, $return_branch_list_available, $return_branch_list, $working_copy_blocked, $working_copy_notice_id, $last_update_outcome );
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
		$retained_branch       = trim( $package->branch() );
		$retained_subdirectory = trim( $package->subdirectory() );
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
			/* translators: 1: opening link tag to the branch sources site setting, 2: closing link tag. */
			$source_paused_sentence = __( 'Updates are paused by a %1$ssite setting%2$s, so this package can\'t switch to Branch.', 'ran-booster' );
			$tooltip_text           = WebhookDisplayModel::link_sentence( $source_paused_sentence, null, false );
			$blocked_notice_html    = WebhookDisplayModel::link_sentence(
				$source_paused_sentence,
				current_user_can( 'manage_options' )
					? AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-general-branch_sources'
					: null,
				true,
				false
			);
		} elseif ( $provider_unavailable ) {
			/* translators: 1: opening link tag to Booster Extensions, 2: closing link tag. */
			$provider_unavailable_sentence = __( 'The %1$sGit provider%2$s or its branch archive support is unavailable, so this package can\'t switch to Branch.', 'ran-booster' );
			$tooltip_text                  = WebhookDisplayModel::link_sentence( $provider_unavailable_sentence, null, false );
			$blocked_notice_html           = WebhookDisplayModel::link_sentence(
				$provider_unavailable_sentence,
				current_user_can( 'manage_options' )
					? AdminRoutes::admin_url( 'admin.php?page=ran-booster-extensions' )
					: null,
				true,
				false
			);
		}
		$reason_id           = 'ran-booster-release-return-reason';
		$return_describedby  = $repository_changed_blocked && '' !== $repository_changed_notice_id ? $repository_changed_notice_id : $reason_id;
		$return_form_id      = 'ran-booster-return-branch-form';
		$resolved_cancel_url = '' !== $cancel_url ? $cancel_url : $package->settings_url();
		$cancel_href         = $resolved_cancel_url . '#ran-booster-advanced-source-settings';
		$cancel_class        = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$showing_confirm     = null !== $return_confirmation && $ready && null !== $nonce_action;
		$lookup_message      = null !== $return_lookup ? $return_lookup['message'] : '';
		$branch_field_error  = $ready ? $this->diagnostics->extract_return_branch_field_error( $operation_notice_html ) : '';
		if ( '' !== $branch_field_error ) {
			$operation_notice_html = '';
		}
		$branch_error_id    = 'ran-booster-return-target-branch-error';
		$branch_describedby = '' !== $branch_field_error
			? $branch_error_id . ' ran-booster-release-return-branch-hint'
			: 'ran-booster-release-return-branch-hint';
		$branch_autofocus   = '' !== $branch_field_error && ! AdminHttpTransport::is_htmx_request();
		?>
		<div class="ran-booster-release-return" data-ran-booster-switch-to-branch-panel<?php echo '' !== $retained_subdirectory ? ' data-ran-booster-return-subdirectory="' . esc_attr( $retained_subdirectory ) . '"' : ''; ?>>
			<?php if ( $has_preflight && ! $showing_confirm ) { ?>
				<ul hidden data-ran-booster-return-webhook-readiness><!-- ran-booster:return-branch-webhook-readiness --></ul>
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
				<?php
				$return_post_url          = admin_url( 'admin-post.php' );
				$return_post_relative_url = wp_make_link_relative( $return_post_url );
				$return_lookup_vals       = (string) wp_json_encode(
					array(
						'action'   => 'ran_booster_branch_return_lookup',
						'_wpnonce' => $return_preflight_nonce,
					)
				);
				$return_list_vals         = (string) wp_json_encode(
					array(
						'action'   => 'ran_booster_branch_return_list',
						'_wpnonce' => $return_preflight_nonce,
					)
				);
				?>
				<form id="<?php echo esc_attr( $return_form_id ); ?>" action="<?php echo esc_url( $return_post_url ); ?>" method="post" class="ran-booster-release-return-form ran-booster-source-transition" data-ran-booster-source-transition data-ran-booster-return-form<?php echo $has_preflight ? ' hx-post="' . esc_url( $return_post_relative_url ) . '" hx-target="#ran-booster-return-step-confirm" hx-select="unset" hx-swap="innerHTML" hx-sync="this:drop" data-ran-booster-return-preflight-nonce="' . esc_attr( $return_preflight_nonce ) . '"' . ( $return_branch_list_available ? ' data-ran-booster-return-list-action="ran_booster_branch_return_list"' : '' ) : ''; ?><?php echo $ready && ! $has_preflight ? ' data-ran-booster-package-mutation' : ''; ?>>
					<?php if ( $ready ) { ?>
						<?php $this->admin_post_fields( 'return_to_branch', $package, $nonce_action ); ?>
					<?php } ?>
					<div class="ran-booster-release-return__branch-field">
						<label for="ran-booster-return-target-branch" class="ran-booster-release-return__branch-label"><?php esc_html_e( 'Target branch', 'ran-booster' ); ?></label>
						<div class="ran-booster-release-return__branch-row">
							<input id="ran-booster-return-target-branch" type="text" name="target_branch" value="<?php echo esc_attr( $branch_value ); ?>" placeholder="<?php echo esc_attr( __( 'Repository default branch', 'ran-booster' ) ); ?>" maxlength="255" autocomplete="off" aria-describedby="<?php echo esc_attr( $branch_describedby ); ?>" data-error-target="<?php echo esc_attr( $branch_error_id ); ?>"<?php echo '' !== $branch_field_error ? ( $branch_autofocus ? ' aria-invalid="true" autofocus' : ' aria-invalid="true"' ) : ''; ?><?php echo $ready ? '' : ' disabled="disabled"'; ?>>
							<button type="submit" name="return_branch_action" value="lookup" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-return-lookup data-ran-booster-busy-label="<?php echo esc_attr( __( 'Looking up…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Looking up the branch on the Git provider.', 'ran-booster' ) ); ?>"<?php echo $has_preflight ? ' hx-post="' . esc_url( $return_post_relative_url ) . '" hx-include="#ran-booster-return-branch-form input[name^=\'expected_\'], #ran-booster-return-target-branch" hx-vals="' . esc_attr( $return_lookup_vals ) . '" hx-target="#ran-booster-return-lookup-stage" hx-select="unset" hx-swap="innerHTML" hx-sync="#ran-booster-return-branch-form:drop"' : ''; ?><?php echo $ready ? '' : ' disabled="disabled"'; ?> aria-disabled="<?php echo $ready ? 'false' : 'true'; ?>"><?php esc_html_e( 'Look up', 'ran-booster' ); ?></button>
							<?php if ( $return_branch_list_available ) { ?>
								<button type="submit" name="return_branch_action" value="list_branches" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-return-branch-list data-ran-booster-busy-label="<?php echo esc_attr( __( 'Listing…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Listing branches on the Git provider.', 'ran-booster' ) ); ?>"<?php echo $has_preflight ? ' hx-post="' . esc_url( $return_post_relative_url ) . '" hx-include="#ran-booster-return-branch-form input[name^=\'expected_\']" hx-vals="' . esc_attr( $return_list_vals ) . '" hx-target="#ran-booster-return-branch-picker-results" hx-select="unset" hx-swap="innerHTML" hx-sync="#ran-booster-return-branch-form:drop"' : ''; ?><?php echo $ready ? '' : ' disabled="disabled"'; ?> aria-disabled="<?php echo $ready ? 'false' : 'true'; ?>"><?php esc_html_e( 'List branches', 'ran-booster' ); ?></button>
							<?php } ?>
						</div>
						<p id="<?php echo esc_attr( $branch_error_id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-return-branch-error<?php echo '' === $branch_field_error ? ' hidden' : ''; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span data-ran-booster-return-branch-error-text><?php echo esc_html( $branch_field_error ); ?></span></p>
						<span id="ran-booster-release-return-branch-hint" class="description"><?php esc_html_e( 'Leave empty to use the repository’s default branch.', 'ran-booster' ); ?></span>
						<p class="ran-booster-release-return__lookup-status<?php echo '' !== $lookup_message ? ' is-ok' : ''; ?>" data-ran-booster-return-lookup-status<?php echo '' === $lookup_message ? ' hidden' : ''; ?>><?php echo esc_html( $lookup_message ); ?></p>
						<div id="ran-booster-return-lookup-stage" hidden data-ran-booster-return-lookup-stage></div>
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
								<div id="ran-booster-return-branch-picker-results" data-ran-booster-return-branch-picker-results>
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
							</div>
						<?php } ?>
					</div>
					<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				</form>
				<div class="ran-booster-switch-panel__footer">
					<span class="ran-booster-reason-tooltip"<?php echo $blocked ? ' data-ran-booster-reason-tooltip' : ''; ?>>
						<button type="submit" form="<?php echo esc_attr( $return_form_id ); ?>" data-ran-booster-use-branch data-ran-booster-use-branch-ready="false" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Checking…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Checking the target branch. This can take a few seconds.', 'ran-booster' ) ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"<?php echo $repository_changed_blocked ? ' disabled="disabled" data-ran-booster-repository-changed="1"' : ''; ?> aria-disabled="<?php echo $ready ? 'false' : 'true'; ?>"<?php echo $blocked ? ' aria-describedby="' . esc_attr( $return_describedby ) . '"' : ''; ?>><?php esc_html_e( 'Check branch', 'ran-booster' ); ?></button>
						<span id="<?php echo esc_attr( $reason_id ); ?>" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden><?php echo esc_html( $tooltip_text ); ?></span>
					</span>
					<a href="<?php echo esc_url( $cancel_href ); ?>" class="<?php echo esc_attr( $cancel_class ); ?>" data-ran-booster-return-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
				</div>
			</div>
			<div id="ran-booster-return-step-confirm" class="ran-booster-return-step ran-booster-return-step--confirm" data-ran-booster-return-step="confirm"<?php echo $showing_confirm ? '' : ' hidden'; ?>>
				<?php if ( $showing_confirm && null !== $return_confirmation && null !== $nonce_action ) { ?>
					<?php $this->render_return_confirmation( $package, $return_confirmation, $nonce_action, $resolved_cancel_url, $retained_subdirectory ); ?>
				<?php } ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render an HTMX lookup or error fragment for Switch to branch (#1605).
	 *
	 * @param array{successful:bool,code:string,data:array<string,mixed>} $result
	 */
	public function render_return_lookup_fragment( array $result, string $fallback_message ): void {
		$data = $result['data'];
		if ( true === $result['successful'] ) {
			$branch       = is_string( $data['branch'] ?? null ) ? trim( $data['branch'] ) : '';
			$commit       = is_string( $data['commit'] ?? null ) ? $data['commit'] : '';
			$short_commit = is_string( $data['short_commit'] ?? null ) && '' !== $data['short_commit']
				? $data['short_commit']
				: substr( $commit, 0, 7 );
			if ( '' !== $branch && '' !== $short_commit ) {
				$message = is_string( $data['message'] ?? null ) && '' !== $data['message']
					? $data['message']
					/* translators: 1: branch name, 2: short commit hash. */
					: sprintf( __( 'Branch %1$s found @ %2$s.', 'ran-booster' ), $branch, $short_commit );
				?>
				<div data-ran-booster-return-lookup-fragment data-ran-booster-return-lookup-state="ok" data-ran-booster-return-resolved-branch="<?php echo esc_attr( $branch ); ?>"><?php echo esc_html( $message ); ?></div>
				<?php
				return;
			}
		}

		$is_field_error = ! is_array( $data['rate_limit'] ?? null ) && ReleaseDiagnosticPresenter::is_return_branch_field_error_code( $result['code'] );
		$error_html     = $this->preflight_error_html( $data, $fallback_message );
		?>
		<div data-ran-booster-return-lookup-fragment data-ran-booster-return-lookup-state="<?php echo $is_field_error ? 'field_error' : 'error'; ?>"><?php echo $error_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- preflight_error_html() escapes every text fragment and closed http(s) URL. ?></div>
		<?php
	}

	/**
	 * Render an HTMX branch picker contents fragment for Switch to branch List branches (#1605).
	 *
	 * @param array{successful:bool,code:string,data:array<string,mixed>} $result
	 */
	public function render_return_branch_picker_fragment( array $result ): void {
		$data           = $result['data'];
		$ok             = true === $result['successful'];
		$default_branch = $ok && is_string( $data['default_branch'] ?? null ) ? trim( $data['default_branch'] ) : '';
		$raw_branches   = $ok && is_array( $data['branches'] ?? null ) ? $data['branches'] : array();
		$branches       = array_values( array_filter( $raw_branches, static fn ( mixed $b ): bool => is_string( $b ) && '' !== $b ) );
		if ( $ok ) {
			$status_message = is_string( $data['message'] ?? null ) ? trim( $data['message'] ) : '';
			if ( '' === $status_message && array() === $branches ) {
				$status_message = __( 'No branches were returned for this repository. Type a branch name directly if needed.', 'ran-booster' );
			}
			$status_html = esc_html( $status_message );
		} else {
			$status_html = $this->preflight_error_html(
				$data,
				__( 'Booster could not list branches. Type a branch name directly or try again later.', 'ran-booster' )
			);
		}
		?>
		<div data-ran-booster-return-branch-picker-fragment data-ran-booster-return-branch-list-ok="<?php echo $ok ? '1' : '0'; ?>">
			<div class="ran-booster-repository-picker__status ran-booster-branch-picker__status<?php echo ! $ok ? ' is-error' : ''; ?>" data-ran-booster-branch-picker-status<?php echo '' === $status_html ? ' hidden' : ''; ?>><?php echo $status_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></div>
			<ul class="ran-booster-repository-picker__list ran-booster-branch-picker__list" data-ran-booster-branch-picker-list<?php echo array() === $branches ? ' hidden' : ''; ?>>
				<?php foreach ( $branches as $branch_name ) { ?>
					<?php $is_default = '' !== $default_branch && hash_equals( $default_branch, $branch_name ); ?>
					<li class="ran-booster-repository-picker__item-row ran-booster-branch-picker__row" data-ran-booster-branch-row="<?php echo esc_attr( strtolower( $branch_name ) ); ?>">
						<button type="button" class="ran-booster-repository-picker__item ran-booster-branch-picker__item" data-ran-booster-branch-option="<?php echo esc_attr( $branch_name ); ?>">
							<span class="ran-booster-repository-picker__repo ran-booster-branch-picker__name">
								<code class="ran-booster-branch-picker__branch"><?php echo esc_html( $branch_name ); ?></code>
								<?php if ( $is_default ) { ?>
									<?php echo \RAN\Admin\Component\StatusBadge::for_intent( __( 'Default', 'ran-booster' ), 'none', array( 'class' => 'ran-booster-branch-picker__default' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
								<?php } ?>
							</span>
						</button>
					</li>
				<?php } ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Render Step 2 readiness + Dialog confirmation template as an HTMX fragment for Switch to branch (#1605).
	 *
	 * @param ReturnConfirmation $confirmation
	 */
	public function render_return_readiness_step_fragment(
		PackageDisplayProjection $package,
		array $confirmation,
		string $nonce_action,
		string $cancel_url,
		string $subdirectory = ''
	): void {
		$this->render_return_confirmation( $package, $confirmation, $nonce_action, $cancel_url, $subdirectory, true );
	}

	/**
	 * Inline Step 2 confirmation (no-JS) or HTMX Step 2 + Dialog template inside Switch to branch.
	 *
	 * @param ReturnConfirmation $confirmation
	 */
	private function render_return_confirmation(
		PackageDisplayProjection $package,
		array $confirmation,
		string $nonce_action,
		string $cancel_url,
		string $subdirectory = '',
		bool $dialog_mode = false
	): void {
		$installed    = ReleaseDiagnosticPresenter::bounded_string( $confirmation['installed_version'], 64 );
		$branch       = ReleaseDiagnosticPresenter::bounded_string( $confirmation['branch'], 255 );
		$short_commit = ReleaseDiagnosticPresenter::bounded_string( $confirmation['short_commit'], 16 );
		$branch_ver   = ReleaseDiagnosticPresenter::bounded_string( $confirmation['branch_version'], 64 );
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
		$notice               = $this->switch_relationship_note( $relationship, true );
		$notice_intent        = 'error';
		$primary_class        = \RAN\Admin\Component\ButtonClasses::primary();
		$confirm_classes      = $is_older
			? \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' )
			: $primary_class . ' ran-booster-button--caution';
		$outline_class        = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true );
		$outline_button_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' );
		$cancel_href          = $cancel_url . '#ran-booster-advanced-source-settings';
		$target_val           = '' !== $short_commit ? sprintf( '%1$s @ %2$s', $branch, $short_commit ) : $branch;
		$return_changes       = array(
			sprintf(
				/* translators: %s: target branch name with optional short commit SHA (e.g. main @ abc1234). */
				__( 'Replaces installed files with %s.', 'ran-booster' ),
				$target_val
			),
			__( 'New releases are no longer offered; updates will be set to Manual. Existing Push-to-Deploy webhooks stay unchanged.', 'ran-booster' ),
		);
		$hidden               = array(
			'confirm_return'              => '1',
			'confirmed_branch'            => $confirmation['branch'],
			'confirmed_commit'            => $confirmation['commit'],
			'confirmed_branch_version'    => $confirmation['branch_version'],
			'confirmed_installed_version' => $confirmation['installed_version'],
			'confirmed_branch_older'      => $is_older ? '1' : '0',
			'confirmed_return_nonce'      => $confirmation['confirmed_return_nonce'],
		);
		$return_nonce_value   = $confirmation['return_nonce'] ?? '';
		if ( $dialog_mode ) {
			$dialog_form_id    = 'ran-booster-return-dialog-form';
			$dialog_tone       = $is_older ? 'danger' : 'amber';
			$bare_installed    = ltrim( $installed, 'vV' );
			$current_val       = '' !== $bare_installed ? 'v' . $bare_installed : __( 'Published release', 'ran-booster' );
			$target_meta_label = '' !== $branch_ver
				/* translators: %s: branch package version. */
				? sprintf( __( 'Version %s', 'ran-booster' ), $branch_ver )
				: __( 'Branch build', 'ran-booster' );
			?>
			<div data-ran-booster-return-step-fragment>
				<div class="ran-booster-return-readiness">
					<h4 class="ran-booster-return-readiness__heading" tabindex="-1"><?php esc_html_e( 'Branch readiness', 'ran-booster' ); ?></h4>
					<?php
					\RAN\Admin\Component\ReadinessList::print(
						$this->return_readiness_items( $branch, $short_commit, $branch_ver, $subdirectory ),
						array(
							'aria_label' => __( 'Branch readiness checks', 'ran-booster' ),
							'attributes' => array( 'data-ran-booster-return-readiness-list' => true ),
						)
					);
					?>
				</div>
				<div class="ran-booster-switch-panel__footer">
					<button type="button" class="<?php echo esc_attr( $primary_class ); ?>" data-ran-booster-return-review data-ran-booster-use-branch-ready="true"><?php esc_html_e( 'Use branch', 'ran-booster' ); ?></button>
					<button type="button" class="<?php echo esc_attr( $outline_button_class ); ?>" data-ran-booster-return-change-branch><?php esc_html_e( 'Choose another branch', 'ran-booster' ); ?></button>
					<button type="button" class="<?php echo esc_attr( $outline_button_class ); ?>" data-ran-booster-return-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				</div>
				<div hidden data-ran-booster-return-dialog-source data-ran-booster-dialog-title="<?php esc_attr_e( 'Switch to branch?', 'ran-booster' ); ?>" data-ran-booster-dialog-tone="<?php echo esc_attr( $dialog_tone ); ?>" data-ran-booster-dialog-class="ran-booster-switch-dialog">
					<div class="ran-booster-switch-confirmation" data-ran-booster-return-confirmation data-ran-booster-dialog-body>
						<?php
						self::render_transition_card(
							array(
								'tone'          => $dialog_tone,
								'current_icon'  => 'tag',
								'current_value' => $current_val,
								'current_meta'  => __( 'Published release', 'ran-booster' ),
								'connector'     => 'arrow',
								'target_icon'   => 'git-branch',
								'target_value'  => $target_val,
								'target_meta'   => $target_meta_label,
							)
						);
						?>
						<div class="ran-booster-switch-confirmation__changes">
							<h3><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h3>
							<ul>
								<?php foreach ( $return_changes as $change_line ) { ?>
									<li><?php echo esc_html( $change_line ); ?></li>
								<?php } ?>
							</ul>
						</div>
						<?php
						echo '<div class="ran-booster-switch-confirmation__notice-slot" data-ran-booster-switch-notice-slot>';
						$this->render_switch_notice( $notice, $notice_intent );
						echo '</div>';
						\RAN\Admin\Component\AdminNotice::print(
							'error',
							'<p data-ran-booster-ui-notice-primary></p>',
							array(
								'id'         => 'ran-booster-return-dialog-error',
								'attributes' => array(
									'hidden'   => true,
									'tabindex' => '-1',
									'data-ran-booster-admin-mutation-error' => true,
								),
							)
						);
						$return_dialog_post_url = admin_url( 'admin-post.php' );
						?>
						<form id="<?php echo esc_attr( $dialog_form_id ); ?>" action="<?php echo esc_url( $return_dialog_post_url ); ?>" method="post" class="ran-booster-switch-confirmation__form" hx-post="<?php echo esc_url( wp_make_link_relative( $return_dialog_post_url ) ); ?>" hx-target="#ran-booster-return-dialog-error" hx-swap="none" hx-sync="this:drop" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-return-dialog-error" data-ran-booster-source-transition data-ran-booster-package-mutation>
							<input type="hidden" name="action" value="ran_booster_release_return_to_branch">
							<input type="hidden" name="expected_type" value="<?php echo esc_attr( $package->type() ); ?>">
							<input type="hidden" name="expected_identifier" value="<?php echo esc_attr( $package->identifier() ); ?>">
							<input type="hidden" name="expected_source_revision" value="<?php echo esc_attr( (string) $package->source_revision() ); ?>">
							<?php if ( '' !== $return_nonce_value ) { ?>
								<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $return_nonce_value ); ?>">
							<?php } else { ?>
								<?php wp_nonce_field( $nonce_action ); ?>
							<?php } ?>
							<?php foreach ( $hidden as $name => $value ) { ?>
								<?php $escaped_hidden_value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo $escaped_hidden_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded for exact browser round-trip. ?>">
							<?php } ?>
							<?php $this->render_switch_consent( $is_older ? 'confirm_older_branch' : '' ); ?>
							<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
						</form>
					</div>
					<div class="ran-booster-switch-dialog__actions" data-ran-booster-dialog-footer>
						<button type="button" class="<?php echo esc_attr( $outline_button_class ); ?>" data-ran-booster-switch-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
						<button type="submit" form="<?php echo esc_attr( $dialog_form_id ); ?>" class="<?php echo esc_attr( $confirm_classes ); ?>" data-ran-booster-return-confirm-submit data-ran-booster-busy-label="<?php esc_attr_e( 'Switching…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Switching to Branch. This can take a few seconds.', 'ran-booster' ); ?>" disabled><?php echo esc_html( $confirm_label ); ?></button>
					</div>
				</div>
			</div>
			<?php
			return;
		}
		?>
		<div class="ran-booster-switch-confirmation" data-ran-booster-return-confirmation role="region" aria-labelledby="ran-booster-return-confirmation-heading">
			<div class="ran-booster-return-readiness">
				<h4 class="ran-booster-return-readiness__heading"><?php esc_html_e( 'Branch readiness', 'ran-booster' ); ?></h4>
				<?php
				\RAN\Admin\Component\ReadinessList::print(
					$this->return_readiness_items( $branch, $short_commit, $branch_ver, $subdirectory ),
					array(
						'aria_label'    => __( 'Branch readiness checks', 'ran-booster' ),
						'trailing_html' => '<!-- ran-booster:return-branch-webhook-readiness -->',
					)
				);
				?>
			</div>
			<div class="ran-booster-switch-confirmation__summary">
				<div class="ran-booster-switch-confirmation__overview">
					<h4 id="ran-booster-return-confirmation-heading" class="ran-booster-switch-confirmation__title" tabindex="-1"><?php esc_html_e( 'Switch to branch?', 'ran-booster' ); ?></h4>
					<p class="ran-booster-switch-confirmation__versions"><?php echo esc_html( $version_line ); ?></p>
				</div>
				<div class="ran-booster-switch-confirmation__changes">
					<h5><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h5>
					<ul>
						<?php foreach ( $return_changes as $change_line ) { ?>
							<li><?php echo esc_html( $change_line ); ?></li>
						<?php } ?>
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
				<?php $this->render_switch_consent( $is_older ? 'confirm_older_branch' : '' ); ?>
				<div class="ran-booster-switch-panel__footer">
					<button type="submit" class="<?php echo esc_attr( $confirm_classes ); ?>" data-ran-booster-return-confirm-submit data-ran-booster-busy-label="<?php echo esc_attr( __( 'Switching…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Switching to Branch. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php echo esc_html( $confirm_label ); ?></button>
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
			$subdirectory = $package instanceof PackageDisplayProjection
				? trim( $package->subdirectory() )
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
	 * Render the HTMX ask-first channel change confirmation dialog fragment for the shared fail-closed dialog host.
	 *
	 * @param array{heading:string,confirm_label:string,descriptions:list<string>} $copy
	 * @param array<string,string>                                                 $hidden_fields
	 */
	public function render_channel_change_confirm_dialog( array $copy, array $hidden_fields ): void {
		$post_url             = admin_url( 'admin-post.php' );
		$form_id              = 'ran-booster-channel-confirm-form';
		$outline_button_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' );
		$primary_button_class = \RAN\Admin\Component\ButtonClasses::primary();
		?>
		<div
			data-ran-booster-channel-confirm-dialog
			data-ran-booster-dialog-title="<?php echo esc_attr( $copy['heading'] ); ?>"
			data-ran-booster-dialog-size="small"
			data-ran-booster-dialog-class="ran-booster-confirm-dialog"
		>
			<div data-ran-booster-dialog-body>
				<?php
				\RAN\Admin\Component\AdminNotice::print(
					'error',
					'<p data-ran-booster-ui-notice-primary></p>',
					array(
						'id'         => 'ran-booster-channel-confirm-dialog-error',
						'attributes' => array(
							'hidden'   => true,
							'tabindex' => '-1',
							'data-ran-booster-admin-mutation-error' => true,
						),
					)
				);
				?>
				<form
					id="<?php echo esc_attr( $form_id ); ?>"
					method="post"
					action="<?php echo esc_url( $post_url ); ?>"
					hx-post="<?php echo esc_url( wp_make_link_relative( $post_url ) ); ?>"
					hx-target="#ran-booster-channel-confirm-dialog-error"
					hx-swap="none"
					hx-sync="this:drop"
					data-ran-booster-enhanced-mutation
					data-ran-booster-package-mutation
					data-ran-booster-error-target="#ran-booster-channel-confirm-dialog-error"
				>
					<?php $this->render_double_encoded_hidden_inputs( $hidden_fields ); ?>
					<div id="ran-booster-channel-confirm-description">
						<?php foreach ( $copy['descriptions'] as $description ) { ?>
							<p class="ran-booster-confirm-dialog__detail"><?php echo esc_html( $description ); ?></p>
						<?php } ?>
					</div>
					<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				</form>
			</div>
			<div class="ran-booster-ui-dialog__actions" data-ran-booster-dialog-footer>
				<button type="button" class="<?php echo esc_attr( $outline_button_class ); ?>" data-ran-booster-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<button
					type="submit"
					form="<?php echo esc_attr( $form_id ); ?>"
					class="<?php echo esc_attr( $primary_button_class ); ?>"
					data-ran-booster-busy-label="<?php esc_attr_e( 'Saving…', 'ran-booster' ); ?>"
					data-ran-booster-busy-message="<?php esc_attr_e( 'Saving the release track. This can take a few seconds.', 'ran-booster' ); ?>"
				><?php echo esc_html( $copy['confirm_label'] ); ?></button>
			</div>
		</div>
		<?php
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
		$go_back_inline    = $managed ? self::go_back_stable_version( $status, $browse_candidates ) : '';
		$post_url          = admin_url( 'admin-post.php' );
		?>
		<form id="<?php echo esc_attr( $form_id ); ?>" action="<?php echo esc_url( $post_url ); ?>" method="post" class="<?php echo esc_attr( 'branch' === $mode ? 'ran-booster-release-switch-form' : 'ran-booster-release-channel-form' ); ?>"<?php echo 'branch' === $mode ? ' data-ran-booster-source-transition' : ''; ?><?php echo $has_mutation && ! $has_preflight ? ' data-ran-booster-package-mutation' : ''; ?><?php echo $managed ? ' data-ran-booster-release-channel-current="' . esc_attr( (string) ( $selected_channel ?? '' ) ) . '"' : ''; ?><?php echo $managed && $has_mutation ? ' data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-package-mutation-error" hx-post="' . esc_url( wp_make_link_relative( $post_url ) ) . '" hx-target="#ran-booster-package-mutation-error" hx-swap="none" hx-sync="this:drop"' : ''; ?>>
			<?php if ( $has_mutation ) { ?>
				<?php $this->admin_post_fields( 'branch' === $mode ? 'enable' : 'change_channel', $package, $nonce_action ); ?>
				<?php if ( $managed ) { ?>
					<input type="hidden" name="release_channel_switch" value="1">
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
					<p id="ran-booster-release-track-go-back" data-ran-booster-release-track-go-back><?php echo esc_html( sprintf( /* translators: %s: available stable release version without leading v. */ __( 'To go back sooner, choose v%s below.', 'ran-booster' ), $go_back_inline ) ); ?></p>
				<?php } else { ?>
					<p id="ran-booster-release-track-go-back" data-ran-booster-release-track-go-back hidden></p>
				<?php } ?>
			</div>
			<?php
		}

		if ( 'branch' === $mode ) {
			echo '<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>';
		}

		echo '</form>';
	}

	/** @return list<array{state: string, label: string, message_html: string}> */
	private function return_readiness_items( string $branch, string $short_commit, string $branch_ver, string $subdirectory ): array {
		/* translators: 1: target branch name, 2: short commit hash. */
		$branch_html = wp_kses_post( sprintf( __( 'Branch <code>%1$s</code> found @ <code>%2$s</code>.', 'ran-booster' ), esc_html( $branch ), esc_html( $short_commit ) ) );
		$build_html  = wp_kses_post(
			'' !== $subdirectory
				/* translators: 1: branch package version, 2: configured subdirectory. */
				? sprintf( __( 'Version <code>%1$s</code> found in subdirectory <code>%2$s</code>.', 'ran-booster' ), esc_html( $branch_ver ), esc_html( $subdirectory ) )
				/* translators: %s: branch package version. */
				: sprintf( __( 'Version <code>%s</code> found at repository root.', 'ran-booster' ), esc_html( $branch_ver ) )
		);
		return array(
			array(
				'state'        => 'is-ok',
				'label'        => __( 'Branch', 'ran-booster' ),
				'message_html' => $branch_html,
			),
			array(
				'state'        => 'is-ok',
				'label'        => __( 'Package build', 'ran-booster' ),
				'message_html' => $build_html,
			),
		);
	}

	private function render_release_track( ?string $selected_channel, string $mode = 'branch', bool $disabled = false, string $description_id = 'ran-booster-release-track-description', ?string $custom_description = null, string $form_id = '', string $input_id = 'ran-booster-release-channel' ): void {
		$managed     = 'managed' === $mode;
		$preview     = 'prerelease' === $selected_channel;
		$description = $custom_description ?? __( 'Saves when changed. Nothing installs until you choose a release.', 'ran-booster' );
		?>
		<fieldset class="ran-booster-release-track-control<?php echo $disabled ? ' is-disabled' : ''; ?>"<?php disabled( $disabled ); ?><?php echo 'branch' === $mode ? ' data-ran-booster-release-channel-control' : ''; ?>>
			<legend class="screen-reader-text"><?php esc_html_e( 'Release track', 'ran-booster' ); ?></legend>
			<?php
			\RAN\Admin\Component\SwitchRow::print(
				'release-channel',
				$input_id,
				'release_channel',
				__( 'Include preview releases', 'ran-booster' ),
				array(
					'value'            => 'prerelease',
					'checked'          => $preview,
					'disabled'         => $disabled,
					'describedby'      => $description_id,
					'form_id'          => $form_id,
					'input_attributes' => array(
						'branch' === $mode ? 'data-ran-booster-release-channel' : 'data-ran-booster-managed-release-channel' => true,
					),
				)
			);
			?>
			<?php if ( ! $managed ) { ?>
				<p id="<?php echo esc_attr( $description_id ); ?>" class="description"><?php echo esc_html( $description ); ?></p>
			<?php } ?>
		</fieldset>
		<?php if ( $managed ) { ?>
			<div class="ran-booster-popover-anchor">
				<p id="<?php echo esc_attr( $description_id ); ?>" class="description"><?php echo esc_html( $description ); ?></p>
				<?php \RAN\Admin\Component\Popover::print( __( 'About preview releases', 'ran-booster' ), '<p>' . esc_html__( 'Includes alpha, beta and release-candidate builds in the releases below and in update offers. Drafts remain excluded.', 'ran-booster' ) . '</p>' ); ?>
			</div>
			<?php if ( ! $disabled ) { ?>
				<div class="ran-booster-release-track-actions">
					<button id="ran-booster-save-release-channel" type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-toggle-save data-ran-booster-busy-label="<?php echo esc_attr( __( 'Saving…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Saving the release track. This can take a few seconds.', 'ran-booster' ) ); ?>"><?php esc_html_e( 'Save setting', 'ran-booster' ); ?></button>
				</div>
			<?php } ?>
			<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
		<?php } ?>
		<?php
	}


	/**
	 * Render the inner prospective status banner markup shared by initial setup, OOB updates, and failure fallback.
	 */
	private function render_prospective_status_inner(
		string $heading,
		string $message_html,
		bool $hidden = true,
		bool $screen_reader_only = false,
		bool $show_retry = false,
		bool $show_switch_branch = false
	): void {
		$classes = 'ran-booster-release-status' . ( $screen_reader_only ? ' screen-reader-text' : '' );
		?>
		<div class="<?php echo esc_attr( $classes ); ?>" data-ran-booster-release-status-inner<?php echo $hidden ? ' hidden' : ''; ?>>
			<div>
				<h4 data-ran-booster-release-status-heading><?php echo esc_html( $heading ); ?></h4>
				<p>
					<span data-ran-booster-release-status-message><?php echo $message_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Callers escape every text, time tag, and URL fragment before passing message HTML. ?></span>
					<button id="ran-booster-prospective-switch-branch" type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'brand', 'minimal', true ) ); ?>" data-ran-booster-release-switch-branch<?php echo $show_switch_branch ? '' : ' hidden'; ?>><?php esc_html_e( 'Use branch', 'ran-booster' ); ?></button>
				</p>
			</div>
			<button id="ran-booster-prospective-retry" type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-release-retry<?php echo $show_retry ? '' : ' hidden'; ?>><?php esc_html_e( 'Retry release check', 'ran-booster' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Render the persistent polite live region or an innerHTML OOB update for prospective status messages (WCAG 4.1.3).
	 */
	private function render_prospective_status_block(
		string $heading,
		string $message_html,
		bool $hidden = true,
		bool $screen_reader_only = false,
		bool $show_retry = false,
		bool $show_switch_branch = false,
		bool $oob = false
	): void {
		if ( $oob ) {
			?>
			<div id="ran-booster-prospective-status" hx-swap-oob="innerHTML">
				<?php $this->render_prospective_status_inner( $heading, $message_html, $hidden, $screen_reader_only, $show_retry, $show_switch_branch ); ?>
			</div>
			<?php
			return;
		}
		?>
		<div id="ran-booster-prospective-status" role="status" aria-live="polite" aria-atomic="true" data-ran-booster-release-status>
			<?php $this->render_prospective_status_inner( $heading, $message_html, $hidden, $screen_reader_only, $show_retry, $show_switch_branch ); ?>
		</div>
		<?php
	}

	/**
	 * Render the prospective release candidate picker shared by initial setup and HTMX list swaps.
	 *
	 * @param list<array<string, mixed>> $releases
	 */
	private function render_prospective_candidates_block(
		string $type,
		array $releases = array(),
		int $selected_index = 0,
		?int $latest_stable = null,
		?int $latest_prerelease = null,
		?string $fragment_state = null,
		string $channel = 'stable'
	): void {
		$select_id       = 'ran-booster-release-select-' . $type;
		$select_error_id = 'ran-booster-release-select-error-' . $type;
		$select_help_id  = 'ran-booster-release-select-help-' . $type;
		$is_hidden       = array() === $releases;
		$track_label     = 'prerelease' === $channel ? __( 'Preview track', 'ran-booster' ) : __( 'Stable track', 'ran-booster' );
		?>
		<div
			id="ran-booster-prospective-candidates"
			class="ran-booster-release-picker-field"
			data-ran-booster-release-candidates
			<?php if ( null !== $fragment_state ) { ?>
				data-ran-booster-prospective-list-fragment
				data-state="<?php echo esc_attr( $fragment_state ); ?>"
			<?php } ?>
			<?php echo $is_hidden ? ' hidden' : ''; ?>
		>
			<label for="<?php echo esc_attr( $select_id ); ?>"><?php esc_html_e( 'Release', 'ran-booster' ); ?></label>
			<div class="ran-booster-release-picker-field__row">
				<select id="<?php echo esc_attr( $select_id ); ?>" name="ran_booster_release_candidate" aria-describedby="<?php echo esc_attr( $select_help_id ); ?>" data-ran-booster-release-select>
					<?php foreach ( $releases as $index => $candidate ) { ?>
						<?php
						$release_id  = (string) ( $candidate['release_id'] ?? '' );
						$tag         = (string) ( $candidate['tag'] ?? '' );
						$version     = (string) ( $candidate['version'] ?? '' );
						$clean_ver   = ltrim( trim( $version ), 'vV' );
						$is_pre      = ! empty( $candidate['prerelease'] );
						$choice_name = match ( true ) {
							$index === $latest_stable     => __( 'Latest stable', 'ran-booster' ),
							$index === $latest_prerelease => __( 'Latest pre-release', 'ran-booster' ),
							$is_pre                       => __( 'Pre-release', 'ran-booster' ),
							default                       => '',
						};
						$display_tag = preg_replace( '/^v/i', '', $tag ) === $version ? '' : $tag;
						$label       = implode( ' · ', array_filter( array( $version, $display_tag, $choice_name ), static fn ( string $p ): bool => '' !== $p ) );
						$immutable   = is_bool( $candidate['publication_immutable'] ?? null ) ? ( $candidate['publication_immutable'] ? '1' : '0' ) : '';
						$attested    = is_bool( $candidate['provenance_verified'] ?? null ) ? ( $candidate['provenance_verified'] ? '1' : '0' ) : '';
						$card_desc   = '' !== $clean_ver
							/* translators: 1: release version without leading v; 2: track label (Stable track or Preview track). */
							? sprintf( __( 'v%1$s · %2$s', 'ran-booster' ), $clean_ver, $track_label )
							: __( 'Install published release ZIPs.', 'ran-booster' );
	?>
						<option
							value="<?php echo esc_attr( $release_id ); ?>"
							data-release-tag="<?php echo esc_attr( $tag ); ?>"
							data-release-version="<?php echo esc_attr( $version ); ?>"
							data-card-description="<?php echo esc_attr( $card_desc ); ?>"
							data-artifact-identity="<?php echo esc_attr( is_string( $candidate['artifact_identity'] ?? null ) ? $candidate['artifact_identity'] : '' ); ?>"
							data-artifact-sha256="<?php echo esc_attr( is_string( $candidate['artifact_sha256'] ?? null ) ? $candidate['artifact_sha256'] : '' ); ?>"
							data-listing-proof="<?php echo esc_attr( is_string( $candidate['listing_proof'] ?? null ) ? $candidate['listing_proof'] : '' ); ?>"
							data-publication-immutable="<?php echo esc_attr( $immutable ); ?>"
							data-provenance-verified="<?php echo esc_attr( $attested ); ?>"
							<?php selected( $index, $selected_index ); ?>
						><?php echo esc_html( $label ); ?></option>
					<?php } ?>
				</select>
			</div>
			<p id="<?php echo esc_attr( $select_error_id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-release-field-error hidden><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span data-ran-booster-release-field-error-text></span></p>
			<div class="ran-booster-release-check-failure__actions" data-ran-booster-release-field-actions hidden>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'brand', 'minimal', true ) ); ?>" data-ran-booster-release-field-switch-branch><?php esc_html_e( 'Use branch', 'ran-booster' ); ?></button>
			</div>
			<p id="<?php echo esc_attr( $select_help_id ); ?>" class="description"><?php esc_html_e( 'Checked when you install. Earlier releases remain available if the latest fails validation.', 'ran-booster' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render surgical HTMX OOB updates targeting only leaf Releases choice-card spans (#2875, #2887).
	 */
	private function render_prospective_card_oob( string $description, string $badge_label = '', string $badge_intent = 'informational' ): void {
		$badge_html = '' !== $badge_label ? \RAN\Admin\Component\StatusBadge::for_intent( $badge_label, $badge_intent ) : '';
		?>
		<span id="ran-booster-source-tab-release_asset-badge" class="ran-booster-source-choice__badge" data-ran-booster-source-badge<?php echo '' === $badge_html ? ' hidden' : ''; ?> hx-swap-oob="outerHTML"><?php echo $badge_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge::for_intent() escapes every value. ?></span>
		<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML"><?php echo esc_html( $description ); ?></small>
		<span id="ran-booster-source-tab-release_asset-meta" class="ran-booster-source-choice__meta" data-ran-booster-source-meta hidden hx-swap-oob="outerHTML"></span>
		<?php
	}

	/**
	 * Render the Create/Connect prospective Releases pane with declarative HTMX discovery attributes (#2887).
	 */
	private function render_prospective_setup( string $type ): void {
		?>
		<div
			id="ran-booster-source-pane-release_asset"
			class="ran-booster-package-source-pane ran-booster-release-pane ran-booster-release-pane--create"
			aria-labelledby="ran-booster-source-tab-release_asset-heading"
			data-ran-booster-source-pane="release_asset"
			data-ran-booster-release-setup
			hx-post="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			hx-target="#ran-booster-prospective-candidates"
			hx-swap="outerHTML"
			hx-sync="this:replace"
			hx-params="none"
			hx-trigger="ran-booster:prospective-discover"
			hidden
		>
			<?php
			$this->render_prospective_status_block(
				__( 'Published releases', 'ran-booster' ),
				esc_html__( 'Choose a repository, then select Releases.', 'ran-booster' )
			);
			?>
			<template
				id="ran-booster-prospective-unavailable-template"
				data-card-description="<?php echo esc_attr( __( 'Published releases could not be checked right now.', 'ran-booster' ) ); ?>"
			>
				<?php
				$this->render_prospective_status_inner(
					__( 'Published releases could not be checked', 'ran-booster' ),
					esc_html__( 'Repository access or the Git provider may be temporarily unavailable.', 'ran-booster' ),
					hidden: false,
					show_retry: true,
					show_switch_branch: true
				);
				?>
				<span data-ran-booster-unavailable-badge><?php echo \RAN\Admin\Component\StatusBadge::for_intent( __( 'Unavailable', 'ran-booster' ), 'none' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge::for_intent() escapes every value. ?></span>
			</template>
			<?php
			ob_start();
			$this->render_prospective_candidates_block( $type );
			$this->render_release_track(
				'stable',
				'branch',
				false,
				'ran-booster-release-channel-description-' . $type,
				__( 'Preview also includes alpha, beta and release-candidate builds. Drafts remain excluded.', 'ran-booster' ),
				'',
				'ran-booster-release-channel-' . $type
			);
			\RAN\Admin\Component\AdminDisclosure::print(
				'package-release-advanced',
				__( 'Advanced: release track', 'ran-booster' ),
				(string) ob_get_clean(),
				array(
					'heading_tag'        => 'h4',
					'heading_id'         => 'ran-booster-release-advanced-heading',
					'icon'               => 'sliders',
					'classes'            => array( 'ran-booster-release-advanced-disclosure' ),
					'details_id'         => 'ran-booster-release-advanced-disclosure',
					'details_attributes' => array( 'data-ran-booster-package-disclosure' => true ),
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render the HTMX candidate-list fragment and surgical leaf card OOB updates for Create/Connect prospective Releases (#1605, #2887).
	 *
	 * @param array{type:string,identifier:string,code:string,successful:bool,data:array<string,mixed>} $outcome
	 */
	public function render_prospective_list_fragment(
		array $outcome,
		string $type,
		string $channel,
		bool $connecting,
		bool $release_selected = false,
		string $selected_release_id = ''
	): void {
		$data       = $outcome['data'];
		$is_preview = 'prerelease' === $channel;
		$code       = $outcome['code'];
		$releases   = $outcome['successful'] && 'release_candidates_available' === $code && is_array( $data['candidates'] ?? null )
			? array_values( array_filter( array_slice( $data['candidates'], 0, 8 ), 'is_array' ) )
			: array();

		if ( 'unsupported_provider' === $code ) {
			$this->render_prospective_candidates_block( $type, array(), 0, null, null, 'unsupported_provider' );
			$this->render_prospective_card_oob( __( 'Not available for this Git provider.', 'ran-booster' ) );
			$this->render_prospective_status_block(
				__( 'Published releases are unavailable', 'ran-booster' ),
				esc_html__( 'This Git provider does not expose the complete published-release capability. Use Branch tracking for this repository.', 'ran-booster' ),
				hidden: true,
				oob: true
			);
			return;
		}

		if ( array() !== $releases ) {
			$latest_stable     = null;
			$latest_prerelease = null;
			$selected_index    = 0;
			foreach ( $releases as $index => $candidate ) {
				$is_pre = ! empty( $candidate['prerelease'] );
				if ( null === $latest_stable && ! $is_pre ) {
					$latest_stable = $index;
				}
				if ( null === $latest_prerelease && $is_pre ) {
					$latest_prerelease = $index;
				}
				if ( '' !== $selected_release_id && (string) ( $candidate['release_id'] ?? '' ) === $selected_release_id ) {
					$selected_index = $index;
				}
			}
			$clean_version    = ltrim( trim( (string) ( $releases[ $selected_index ]['version'] ?? '' ) ), 'vV' );
			$card_description = '' !== $clean_version
				? sprintf(
					/* translators: 1: release version without leading v; 2: track label (Stable track or Preview track). */
					__( 'v%1$s · %2$s', 'ran-booster' ),
					$clean_version,
					$is_preview ? __( 'Preview track', 'ran-booster' ) : __( 'Stable track', 'ran-booster' )
				)
				: __( 'Install published release ZIPs.', 'ran-booster' );
			$count_message = sprintf(
				/* translators: %d: number of eligible releases. */
				_n( '%d eligible release available.', '%d eligible releases available.', count( $releases ), 'ran-booster' ),
				count( $releases )
			);
			$this->render_prospective_candidates_block( $type, $releases, $selected_index, $latest_stable, $latest_prerelease, 'available', $channel );
			$this->render_prospective_card_oob( $card_description, __( 'Available', 'ran-booster' ), 'stable' );
			$this->render_prospective_status_block(
				__( 'Releases loaded', 'ran-booster' ),
				esc_html( $count_message ),
				hidden: false,
				screen_reader_only: true,
				oob: true
			);
			return;
		}

		$no_release = in_array( $code, array( 'no_releases', 'release_invalid' ), true ) || ( $outcome['successful'] && 'release_candidates_available' === $code );
		if ( $no_release ) {
			$type_word = 'theme' === $type ? __( 'theme', 'ran-booster' ) : __( 'plugin', 'ran-booster' );
			$card_desc = $connecting
				/* translators: %s: plugin or theme. */
				? sprintf( __( "No releases published yet. Connect on Branch; this %s's settings will show how to set up releases.", 'ran-booster' ), $type_word )
				/* translators: %s: plugin or theme. */
				: sprintf( __( "No releases published yet. Install on Branch; this %s's settings will show how to set up releases.", 'ran-booster' ), $type_word );
			$heading = $is_preview
				? __( 'No eligible stable release or pre-release found', 'ran-booster' )
				: __( 'No eligible stable published release found', 'ran-booster' );
			$this->render_prospective_candidates_block( $type, array(), 0, null, null, 'no_releases' );
			$this->render_prospective_card_oob( $card_desc, __( 'No releases', 'ran-booster' ), 'none' );
			$this->render_prospective_status_block(
				$heading,
				esc_html__( 'No eligible releases were found in this search.', 'ran-booster' ),
				hidden: ! $release_selected,
				show_switch_branch: true,
				oob: true
			);
			return;
		}

		$rate_limit       = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
		$failure_code     = is_string( $data['provider_failure'] ?? null ) ? $data['provider_failure'] : '';
		$provider_failure = '' !== $failure_code ? $this->diagnostics->provider_failure_message( $failure_code ) : '';
		$card_desc        = 'plan_feature_unavailable' === $failure_code
			? __( "This repository's provider plan does not include published release downloads.", 'ran-booster' )
			: __( 'Published releases could not be checked right now.', 'ran-booster' );
		$status_html      = match ( true ) {
			null !== $rate_limit     => ProviderFailure::rate_limit_html( $rate_limit ),
			'' !== $provider_failure => esc_html( $provider_failure ),
			default                  => esc_html__( 'Repository access or the Git provider may be temporarily unavailable.', 'ran-booster' ),
		};
		$status_html .= ReleaseDiagnosticPresenter::lookup_hint_html( $data['lookup_hint'] ?? null );
		$this->render_prospective_candidates_block( $type, array(), 0, null, null, 'unavailable' );
		$this->render_prospective_card_oob( $card_desc, __( 'Unavailable', 'ran-booster' ), 'none' );
		$this->render_prospective_status_block(
			__( 'Published releases could not be checked', 'ran-booster' ),
			$status_html,
			hidden: ! $release_selected,
			show_retry: true,
			show_switch_branch: true,
			oob: true
		);
	}

	/**
	 * Render the HTMX inspection fragment (ready/Connect HTMX dialog form or field/notice error) for Create/Connect Releases (#1605, #2887).
	 *
	 * @param array{type:string,identifier:string,code:string,successful:bool,data:array<string,mixed>} $outcome
	 * @param array<string, string>                                                                     $connect_form_fields Non-secret Create form fields echoed into the server-rendered Connect dialog form.
	 */
	public function render_prospective_inspect_fragment(
		array $outcome,
		string $type,
		string $version_label,
		bool $branch_paused,
		bool $connecting,
		string $package_name,
		string $provider_label,
		string $working_copy_marker,
		string $connect_docs_url,
		string $other_install_url,
		array $connect_form_fields = array(),
		string $channel = 'stable'
	): void {
		$data = $outcome['data'];
		$code = $outcome['code'];
		if ( $outcome['successful'] && 'release_ready' === $code ) {
			$release_id        = is_string( $data['release_id'] ?? null ) ? $data['release_id'] : '';
			$tag               = is_string( $data['tag'] ?? null ) ? $data['tag'] : '';
			$fingerprint       = is_string( $data['fingerprint'] ?? null ) ? $data['fingerprint'] : '';
			$install_nonce     = is_string( $data['install_nonce'] ?? null ) ? $data['install_nonce'] : '';
			$working_copy      = true === ( $data['working_copy'] ?? false );
			$is_older          = ! $working_copy && true === ( $data['is_older'] ?? false );
			$installed_version = is_string( $data['installed_version'] ?? null ) ? $data['installed_version'] : '';
			$is_theme          = 'theme' === $type;
			$type_word         = $is_theme ? __( 'theme', 'ran-booster' ) : __( 'plugin', 'ran-booster' );
			$safe_provider     = '' !== $provider_label ? $provider_label : __( 'the Git provider', 'ran-booster' );
			$safe_marker       = '' !== $working_copy_marker ? $working_copy_marker : '.git';
			$title             = '';
			$description       = '';
			$dialog_tone       = '';
			if ( $connecting ) {
				$title = $working_copy
					/* translators: %s: plugin or theme name. */
					? sprintf( __( 'Connect %s without changing files?', 'ran-booster' ), $package_name )
					: ( $is_theme ? __( 'Connect installed theme', 'ran-booster' ) : __( 'Connect installed plugin', 'ran-booster' ) );
				$description = $working_copy
					? ''
					/* translators: %s: plugin or theme name. */
					: sprintf( __( 'Replace the files of %s?', 'ran-booster' ), $package_name );
				$dialog_tone = $working_copy ? 'sage' : ( $is_older ? 'amber' : 'mist' );
			}
			?>
			<div
				data-ran-booster-prospective-inspect-fragment
				data-state="ready"
				data-release-id="<?php echo esc_attr( $release_id ); ?>"
				data-release-tag="<?php echo esc_attr( $tag ); ?>"
				data-fingerprint="<?php echo esc_attr( $fingerprint ); ?>"
				data-install-nonce="<?php echo esc_attr( $install_nonce ); ?>"
				data-working-copy="<?php echo $working_copy ? '1' : '0'; ?>"
				data-is-older="<?php echo $is_older ? '1' : '0'; ?>"
				data-installed-version="<?php echo esc_attr( $installed_version ); ?>"
				<?php if ( $connecting ) { ?>
					data-ran-booster-dialog-title="<?php echo esc_attr( $title ); ?>"
					data-ran-booster-dialog-description="<?php echo esc_attr( $description ); ?>"
					data-ran-booster-dialog-tone="<?php echo esc_attr( $dialog_tone ); ?>"
				<?php } ?>
			>
				<?php if ( $connecting ) { ?>
					<?php
					$summary = $working_copy
						/* translators: 1: plugin or theme, 2: version-control marker such as .git, 3: release version such as v1.2.3. */
						? sprintf( __( 'This %1$s is a working copy (%2$s). Booster will connect it to release %3$s with Updates set to Disabled. No files will be changed.', 'ran-booster' ), $type_word, $safe_marker, $version_label )
						: ( $is_theme
							/* translators: 1: Git provider label, 2: release version such as v1.2.3. */
							? sprintf( __( 'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (release %2$s). Any file changes you have made locally will be lost.', 'ran-booster' ), $safe_provider, $version_label )
							/* translators: 1: Git provider label, 2: release version such as v1.2.3. */
							: sprintf( __( 'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (release %2$s). Any file changes you have made locally will be lost.', 'ran-booster' ), $safe_provider, $version_label ) );
					$confirm_label = $working_copy
						? ( $is_theme ? __( 'Connect theme', 'ran-booster' ) : __( 'Connect plugin', 'ran-booster' ) )
						: __( 'Replace files and connect', 'ran-booster' );
					$primary_class = \RAN\Admin\Component\ButtonClasses::primary() . ( $is_older ? ' ran-booster-button--caution' : '' );
					$outline_class = \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' );
					if ( $working_copy ) {
						/* translators: %s: version-control folder such as .git. */
						$current_meta = sprintf( __( 'Working copy (%s)', 'ran-booster' ), $safe_marker );
					} elseif ( '' !== $installed_version ) {
						$current_meta = sprintf(
							$is_theme
								/* translators: %s: currently installed version. */
								? __( 'Installed theme · %s', 'ran-booster' )
								/* translators: %s: currently installed version. */
								: __( 'Installed plugin · %s', 'ran-booster' ),
							$installed_version
						);
					} else {
						$current_meta = $is_theme ? __( 'Installed theme', 'ran-booster' ) : __( 'Installed plugin', 'ran-booster' );
					}
					/* translators: %s: release version such as v1.2.3. */
					$target_value = sprintf( __( 'Release %s', 'ran-booster' ), $version_label );
					$target_meta  = $working_copy
						/* translators: %s: Git provider label. */
						? sprintf( __( '%s · Updates: Disabled', 'ran-booster' ), $safe_provider )
						: $safe_provider;
					$post_url    = admin_url( 'admin-post.php' );
					$form_fields = $connect_form_fields;
					?>
					<div class="ran-booster-switch-confirmation" data-ran-booster-dialog-body>
						<form
							id="ran-booster-connect-release-form"
							method="post"
							action="<?php echo esc_url( $post_url ); ?>"
							hx-post="<?php echo esc_url( $post_url ); ?>"
							hx-swap="none"
							data-ran-booster-suppresses-leave-guard
							data-ran-booster-connect-release-form
						>
							<input type="hidden" name="action" value="ran_booster_release_install">
							<input type="hidden" name="expected_type" value="<?php echo esc_attr( $type ); ?>">
							<input type="hidden" name="release_id" value="<?php echo esc_attr( $release_id ); ?>">
							<input type="hidden" name="release_tag" value="<?php echo esc_attr( $tag ); ?>">
							<input type="hidden" name="release_fingerprint" value="<?php echo esc_attr( $fingerprint ); ?>">
							<input type="hidden" name="release_channel" value="<?php echo esc_attr( 'prerelease' === $channel ? 'prerelease' : 'stable' ); ?>">
							<input type="hidden" name="ran_booster_release_install_nonce" value="<?php echo esc_attr( $install_nonce ); ?>">
							<?php foreach ( array( 'provider', 'repository', 'credential_id', 'provider_repository_id', 'provider_repository_identity_source', 'deployment_policy', 'connect' ) as $field_key ) { ?>
								<?php if ( isset( $form_fields[ $field_key ] ) && '' !== $form_fields[ $field_key ] ) { ?>
									<?php $encoded_value = htmlspecialchars( $form_fields[ $field_key ], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); ?>
									<input type="hidden" name="<?php echo esc_attr( 'ran_booster[' . $field_key . ']' ); ?>" value="<?php echo $encoded_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like identifiers survive round-trip. ?>">
								<?php } ?>
							<?php } ?>
							<?php
							self::render_transition_card(
								array(
									'tone'          => $dialog_tone,
									'current_icon'  => $is_theme ? 'site-frame' : 'blocks',
									'current_value' => $package_name,
									'current_meta'  => $current_meta,
									'connector'     => $working_copy ? 'lock' : 'arrow',
									'target_icon'   => 'repo',
									'target_value'  => $target_value,
									'target_meta'   => $target_meta,
								)
							);
							?>
							<p><?php echo esc_html( $summary ); ?></p>
							<?php if ( $working_copy && '' !== $connect_docs_url ) { ?>
								<p><a href="<?php echo esc_url( $connect_docs_url ); ?>"><?php esc_html_e( 'Learn about connecting working copies', 'ran-booster' ); ?></a></p>
							<?php } ?>
							<?php if ( $is_older ) { ?>
								<?php
								\RAN\Admin\Component\AdminNotice::print_text(
									'warning',
									__( "This release is older than what's installed. Connecting replaces the code but cannot roll back database changes. Have a recent database backup ready.", 'ran-booster' )
								);
								?>
							<?php } ?>
							<?php if ( ! $working_copy ) { ?>
								<label class="ran-booster-switch-confirmation__consent">
									<input type="checkbox" name="ran_booster[confirm_replace]" value="1" required data-ran-booster-connect-release-consent="replace">
									<span><?php esc_html_e( 'I understand this will replace the installed files.', 'ran-booster' ); ?></span>
								</label>
								<?php if ( $is_older ) { ?>
									<label class="ran-booster-switch-confirmation__consent">
										<input type="checkbox" name="ran_booster[confirm_older]" value="1" required data-ran-booster-connect-release-consent="older">
										<span><?php esc_html_e( 'I have a database backup. Install the older release.', 'ran-booster' ); ?></span>
									</label>
								<?php } ?>
							<?php } ?>
						</form>
					</div>
					<div class="ran-booster-switch-dialog__actions" data-ran-booster-dialog-footer>
						<button type="button" class="<?php echo esc_attr( $outline_class ); ?>" data-ran-booster-switch-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
						<button type="submit" form="ran-booster-connect-release-form" class="<?php echo esc_attr( $primary_class ); ?>" data-ran-booster-connect-release-confirm<?php echo $working_copy ? '' : ' disabled'; ?>><?php echo esc_html( $confirm_label ); ?></button>
					</div>
				<?php } ?>
			</div>
			<?php
			return;
		}

		$reason = is_string( $data['rejection_reason'] ?? null ) ? $data['rejection_reason'] : '';
		if ( 'release_invalid' === $code ) {
			$type_mismatch = 'package_type_mismatch' === $reason;
			$error_html    = esc_html( $this->diagnostics->prospective_field_error_message( $reason, $type, $version_label, $branch_paused, is_string( $data['requires_php'] ?? null ) ? $data['requires_php'] : '', is_string( $data['requires_wordpress'] ?? null ) ? $data['requires_wordpress'] : '' ) );
			if ( $type_mismatch && '' !== $other_install_url ) {
				$other_label = 'theme' === $type ? __( 'Install a plugin', 'ran-booster' ) : __( 'Install a theme', 'ran-booster' );
				$other_link  = '<a href="' . esc_url( $other_install_url ) . '">' . esc_html( $other_label ) . '</a>';
				/* translators: %s: link to the Install a plugin or Install a theme form. */
				$error_html .= ' ' . sprintf( esc_html__( 'Install it from %s.', 'ran-booster' ), $other_link );
			}
			?>
			<div
				data-ran-booster-prospective-inspect-fragment
				data-state="field_error"
				data-show-switch-branch="<?php echo ( ! $branch_paused && ! $type_mismatch ) ? '1' : '0'; ?>"
			>
				<span data-ran-booster-prospective-error-html><?php echo $error_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every text and URL fragment is escaped above. ?></span>
			</div>
			<?php
			return;
		}

		$rate_limit       = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
		$provider_failure = is_string( $data['provider_failure'] ?? null ) ? $this->diagnostics->provider_failure_message( $data['provider_failure'] ) : '';
		$notice_html      = match ( true ) {
			null !== $rate_limit    => ProviderFailure::rate_limit_html( $rate_limit ),
			'' !== $provider_failure => esc_html( $provider_failure ),
			'connect_ineligible' === $code => 'theme' === $type
				? esc_html__( "This theme can't be connected to this release. No files were changed. Refresh the page and try again.", 'ran-booster' )
				: esc_html__( "This plugin can't be connected to this release. No files were changed. Refresh the page and try again.", 'ran-booster' ),
			'package_already_exists' === $code => esc_html__( 'This package is already managed by Booster. No files were changed.', 'ran-booster' ),
			'working_copy_policy_required' === $code => esc_html__( 'A working copy connects with Updates set to Disabled. No files were changed.', 'ran-booster' ),
			default => esc_html__( 'The selected release could not be checked. Try again or choose another release.', 'ran-booster' ),
		};
		$notice_html .= ReleaseDiagnosticPresenter::lookup_hint_html( $data['lookup_hint'] ?? null );
		?>
		<div data-ran-booster-prospective-inspect-fragment data-state="notice_error">
			<span data-ran-booster-prospective-error-html><?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every text, time tag, and URL is escaped above. ?></span>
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
						$rows[ $identifier ]['status'] = $this->diagnostics->eligibility_explains_failure( $status )
							? $this->diagnostics->eligibility_message( $status->eligibility(), $status->source() )
							: $this->diagnostics->diagnostic_message( $status->failure_code(), null === $status->preflight() ? '' : $status->preflight()->reason_code() );
					} else {
						$rows[ $identifier ]['status'] = $this->diagnostics->release_status_message( $status, $status->update_available() ? $status->latest_version() : '' );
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
					'screen_reader' => ReleaseDiagnosticPresenter::bounded_string( $package->display_name(), 96 ),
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
					'screen_reader' => ReleaseDiagnosticPresenter::bounded_string( $package->display_name(), 96 ),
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
				'screen_reader' => ReleaseDiagnosticPresenter::bounded_string( $package->display_name(), 96 ),
			);
		}

		return $actions;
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

	/** Render a closed-code release operation notice with capability-gated remediation links strictly from Core routes. */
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

		$message = $this->diagnostics->result_message( $code, $successful, $type, $channel, $status, $reason, $detail );
		if ( $successful && in_array( $code, array( 'release_enabled', 'installed', 'connected', 'connected_unchanged', 'chosen_installed', 'chosen_installed_manual_set' ), true ) ) {
			echo FeedbackFlash::container( FeedbackFlash::item( $code, 'success', $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FeedbackFlash escapes the settled message for its static fallback.
			return;
		}
		$message_html = $this->diagnostics->linked_switch_result_html( $code, $successful, $type, $identifier, $reload_url, $provider_code, $credential_id, $links, $reason, $detail );
		if ( null === $message_html
			&& ! $successful
			&& ( ( in_array( $code, array( 'unable_to_check', 'preflight_unavailable' ), true )
					&& in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) )
				|| 'rate_limited' === $code ) ) {
			$message_html = ProviderFailure::rate_limit_html( $this->diagnostics->rate_limit_from_detail( $detail ) );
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
		$intent            = $successful
			? 'success'
			: ( null !== $check ? $check[0] : ( in_array( $code, array( 'installed_but_unmanaged', 'management_state_uncertain', 'installation_cleanup_failed', 'wordpress_uncertain', 'release_repository_conflict', 'repository_release_owner_exists', 'refresh_unchecked', 'refresh_rejected', 'switch_not_confirmed', 'switch_superseded' ), true )
				? 'warning'
				: 'error' ) );
		$review_guidance   = ! $review
			? ''
			: ( 'installed_but_unmanaged' === $code || null === $status
				? ( 'theme' === $type
					? __( 'Inspect the installed version, activation state and Booster management before using Connect an installed theme or retrying.', 'ran-booster' )
					: ( 'plugin' === $type
						? __( 'Inspect the installed version, activation state and Booster management before using Connect an installed plugin or retrying.', 'ran-booster' )
						: __( 'Inspect the installed version, activation state and Booster management before using Connect an installed plugin or Connect an installed theme, or retrying.', 'ran-booster' ) ) )
				: __( 'Inspect the installed version, activation state and Booster management before retrying.', 'ran-booster' ) );
		$feedback_attr     = ! $successful
			? ' data-feedback-key="' . esc_attr( $code ) . '" role="' . ( 'error' === $intent ? 'alert' : 'status' ) . '"'
			: '';
		?>
		<div<?php echo $feedback_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped static attribute string built above. ?><?php echo ! $successful && ReleaseDiagnosticPresenter::is_return_branch_field_error_code( $code ) ? ' data-ran-booster-return-branch-error-code="' . esc_attr( $code ) . '"' : ''; ?> class="notice notice-<?php echo esc_attr( $intent ); ?><?php echo \RAN\Admin\BoosterNoticeScope::is_booster_screen() ? ' inline' : ''; ?> ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $intent ); ?>"<?php echo $successful ? ' data-ran-booster-package-success' : ''; ?> data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $intent ); ?>" data-ran-booster-ui-notice-scope="global">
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
				<p><?php echo esc_html( $review_guidance ); ?></p>
			<?php } ?>
		</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( $intent ); ?>
			<?php if ( ! $successful && $this->diagnostics->is_diagnostic_code( $code ) ) { ?>
				<?php $this->diagnostics->render_failure_help( $code, $message, $reason, $detail ); ?>
			<?php } ?>
		</div>
		<?php
	}

	/** Format the notice explaining why a newer candidate release was skipped in favor of a fallback release. */
	public function switch_fallback_message( string $reason, string $skipped_version ): string {
		return $this->diagnostics->switch_fallback_message( $reason, $skipped_version );
	}

	/** Format a closed preflight failure code into operator-facing copy. */
	public function preflight_failure_message( string $code, string $reason = '', string $detail = '' ): string {
		return $this->diagnostics->preflight_failure_message( $code, $reason, $detail );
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
}
