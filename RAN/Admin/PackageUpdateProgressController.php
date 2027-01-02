<?php
/**
 * Read-only HTMX progress polling controller for managed package updates.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\Component\StatusBadge;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\PackageSource;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use Throwable;

/** Returns safe, read-only HTMX HTML progress fragments for attempts already visible on a managed-package page. */
final readonly class PackageUpdateProgressController {

	public const AJAX_ACTION   = 'ran_booster_package_update_progress';
	public const NONCE_ACTION  = 'ran-booster-package-update-progress';
	private const MAX_ATTEMPTS = 20;
	private const NO_STORE     = 'no-store, no-cache, must-revalidate, max-age=0';

	public function __construct(
		private DeploymentAttemptRepository $attempts,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ProviderSettingsPresenter $provider_settings
	) {
	}

	public function handle(): never {
		$response = $this->response();
		AdminHttpTransport::send_htmx_ajax_html(
			$response['status'],
			$response['html'],
			$response['headers']
		);
	}

	/**
	 * Build the read-only HTMX polling response (`200` while in progress, `286` when settled or unmatched).
	 *
	 * @return array{status: int, html: string, headers: array<string, string>}
	 */
	public function response(): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->error( __( 'You are not allowed to view package update progress.', 'ran-booster' ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			return $this->error( __( 'The progress request expired. Reload the page and try again.', 'ran-booster' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$package_type = isset( $_POST['package_type'] ) && is_string( $_POST['package_type'] ) ? wp_unslash( $_POST['package_type'] ) : '';
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			return $this->error( __( 'The package type is invalid.', 'ran-booster' ), 400 );
		}
		if ( ! current_user_can( 'plugin' === $package_type ? 'update_plugins' : 'update_themes' ) ) {
			return $this->error( __( 'You are not allowed to update these packages.', 'ran-booster' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$input = $_POST['attempts'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$raw_row    = isset( $_POST['row_number'] ) && ( is_string( $_POST['row_number'] ) || is_int( $_POST['row_number'] ) ) ? (string) wp_unslash( (string) $_POST['row_number'] ) : '';
		$row_number = ctype_digit( $raw_row ) ? filter_var( $raw_row, FILTER_VALIDATE_INT ) : false;
		if ( ! is_array( $input ) || array() === $input || count( $input ) > self::MAX_ATTEMPTS || false === $row_number || $row_number < 1 ) {
			return $this->error( __( 'The progress request is invalid.', 'ran-booster' ), 400 );
		}

		$references = array();
		foreach ( $input as $attempt_id => $reference ) {
			$canonical = is_int( $attempt_id ) ? (string) $attempt_id : $attempt_id;
			$id        = ctype_digit( $canonical ) ? filter_var( $canonical, FILTER_VALIDATE_INT ) : false;
			if ( false === $id || $id < 1 || ! is_string( $reference ) ) {
				return $this->error( __( 'The progress request is invalid.', 'ran-booster' ), 400 );
			}
			$reference = wp_unslash( $reference );
			if ( preg_match( '/^[a-f0-9]{32}$/D', $reference ) !== 1 || isset( $references[ $id ] ) ) {
				return $this->error( __( 'The progress request is invalid.', 'ran-booster' ), 400 );
			}
			$references[ $id ] = $reference;
		}

		try {
			$found = $this->attempts->find_exact_batch( array_keys( $references ) );
		} catch ( Throwable ) {
			return $this->error( __( 'Package update progress is temporarily unavailable.', 'ran-booster' ), 503 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$submitted = isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] ) ? wp_unslash( $_POST['ran_booster'] ) : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$previous_state = isset( $_POST['previous_state'] ) && is_string( $_POST['previous_state'] ) ? wp_unslash( $_POST['previous_state'] ) : '';
		$matched        = null;
		$providers      = null;
		foreach ( $found as $id => $attempt ) {
			if ( ! hash_equals( $references[ $id ], $attempt->get_correlation_id() ) || $attempt->safe_data()['package_type'] !== $package_type ) {
				continue;
			}
			$state   = DeploymentOutcome::display_state( $attempt->get_state()->value, $attempt->get_outcome()?->get_code() );
			$matched = array(
				'attempt_id' => $id,
				'state'      => $state,
			);
			// A settled row needs today's eligibility, which may have changed since the page loaded.
			if ( ! in_array( $state, array( 'queued', 'running' ), true ) ) {
				try {
					$matched += $this->row_eligibility( $attempt, $package_type, $providers, $submitted );
				} catch ( Throwable $failure ) {
					$matched += array(
						'can_run'        => false,
						'settled_reason' => __( 'Could not confirm package status. Reload the page before reinstalling.', 'ran-booster' ),
					);
					BoosterLogger::log_exception(
						'package reinstall eligibility unavailable',
						$failure,
						array(
							'source' => 'admin',
							'step'   => 'package_update_progress',
						)
					);
				}
			}
			break;
		}

		$headers = array( 'Cache-Control' => self::NO_STORE );
		if ( null === $matched ) {
			return array(
				'status'  => 286,
				'html'    => '',
				'headers' => $headers,
			);
		}

		$state       = $matched['state'];
		$in_progress = in_array( $state, array( 'queued', 'running' ), true );
		$unchanged   = $in_progress && '' !== $previous_state && $previous_state === $state;
		$detail      = array(
			'attemptId' => (string) $matched['attempt_id'],
			'state'     => $state,
			'settled'   => ! $in_progress,
		);
		if ( $unchanged ) {
			$detail['unchanged'] = true;
		}
		if ( ! $in_progress && array_key_exists( 'can_run', $matched ) ) {
			$detail += array(
				'hasEligibility' => true,
				'canRun'         => (bool) $matched['can_run'],
				'settledReason'  => (string) ( $matched['settled_reason'] ?? '' ),
			);
		}
		$trigger = wp_json_encode( array( 'ran-booster:package-progress' => $detail ) );
		if ( is_string( $trigger ) ) {
			$headers['HX-Trigger-After-Swap'] = $trigger;
		}

		return array(
			'status'  => $in_progress ? 200 : 286,
			'html'    => $unchanged ? '' : $this->render_row_fragments( $row_number, $matched, ! $in_progress ),
			'headers' => $headers,
		);
	}

	/**
	 * Render OOB HTML fragments for one tracked branch row's badges, state-transitioned button control, and settled live message.
	 *
	 * @param array{attempt_id: int, state: string, can_run?: bool, settled_reason?: string, confirm_title?: string, confirm_context?: string} $item
	 */
	private function render_row_fragments( int $row_number, array $item, bool $settled ): string {
		$state = $item['state'];
		$meta  = match ( $state ) {
			'queued'          => array( __( 'Queued', 'ran-booster' ), 'informational', __( 'Reinstall queued', 'ran-booster' ), null ),
			'running'         => array( __( 'Running', 'ran-booster' ), 'informational', __( 'Reinstall in progress…', 'ran-booster' ), null ),
			'succeeded'       => array( __( 'Succeeded', 'ran-booster' ), 'stable', __( 'Reinstall', 'ran-booster' ), __( 'Package reinstalled.', 'ran-booster' ) ),
			'failed'          => array( __( 'Failed', 'ran-booster' ), 'high', __( 'Reinstall', 'ran-booster' ), __( 'Package reinstall failed. Review deployment activity.', 'ran-booster' ) ),
			'skipped'         => array( __( 'Skipped', 'ran-booster' ), 'none', __( 'Reinstall', 'ran-booster' ), null ),
			'needs_attention' => array( __( 'Needs attention', 'ran-booster' ), 'high', true === ( $item['can_run'] ?? false ) ? __( 'Reinstall', 'ran-booster' ) : __( 'Needs attention', 'ran-booster' ), __( 'Package reinstall needs attention. Review deployment activity before retrying.', 'ran-booster' ) ),
			default           => null,
		};
		if ( null === $meta ) {
			return '';
		}
		[$state_label, $intent, $button_label, $live_message] = $meta;
		/* translators: %s: deployment state label. */
		$badge_label = sprintf( __( 'Deployment: %s', 'ran-booster' ), $state_label );
		$badge_attrs = array(
			'data-ran-booster-activity-badge' => '',
			'data-ran-booster-progress-slot'  => 'badge-' . $row_number,
			'data-hx-swap-oob'                => 'outerHTML:[data-ran-booster-progress-slot="badge-' . $row_number . '"]',
		) + ( 'skipped' === $state ? array( 'hidden' => '1' ) : array() );

		// Only replace the button control on terminal settlement so unchanged/in-progress ticks keep button focus and tooltips intact.
		$control_html = $settled
			? $this->render_update_control_oob( $row_number, $button_label, $item )
			: '<span id="ran-booster-update-label-' . $row_number . '" data-ran-booster-update-label hx-swap-oob="outerHTML">' . esc_html( $button_label ) . '</span>';

		return StatusBadge::for_intent( $badge_label, $intent, $badge_attrs )
			. StatusBadge::for_intent(
				$state_label,
				$intent,
				array(
					'data-ran-booster-activity-state' => '',
					'data-ran-booster-progress-slot'  => 'state-' . $row_number,
					'class'                           => 'ran-booster-deployment-state ran-booster-deployment-state--' . $state,
					'data-hx-swap-oob'                => 'outerHTML:[data-ran-booster-progress-slot="state-' . $row_number . '"]',
				)
			)
			. $control_html
			. ( null !== $live_message ? '<span id="ran-booster-update-message-' . $row_number . '" hx-swap-oob="innerHTML">' . esc_html( $live_message ) . '</span>' : '' );
	}

	/**
	 * Render the settled Reinstall button and reason-tooltip wrapper as an OOB swap target.
	 *
	 * @param array{attempt_id: int, state: string, can_run?: bool, settled_reason?: string, confirm_title?: string, confirm_context?: string} $item
	 */
	private function render_update_control_oob( int $row_number, string $button_label, array $item ): string {
		$can_run        = true === ( $item['can_run'] ?? false );
		$settled_reason = (string) ( $item['settled_reason'] ?? '' );
		$reason         = $can_run
			? ''
			: ( '' !== $settled_reason
				? $settled_reason
				: ( 'needs_attention' === $item['state']
					? __( 'Review the prior deployment in Activity before reinstalling.', 'ran-booster' )
					: __( 'Could not confirm package status. Reload the page before reinstalling.', 'ran-booster' ) ) );

		$disabled  = ! $can_run;
		$reason_id = 'ran-booster-reinstall-reason-' . $row_number;

		return '<span id="ran-booster-update-control-' . $row_number . '" class="ran-booster-reason-tooltip"'
			. ( $disabled && '' !== $reason ? ' data-ran-booster-reason-tooltip' : '' )
			. ' hx-swap-oob="outerHTML">'
			. '<button id="ran-booster-update-button-' . $row_number . '" type="submit" class="' . esc_attr( ButtonClasses::primary() . ' button-update-package' ) . '"'
			. ( $disabled ? ' disabled="disabled"' : '' )
			. ' aria-disabled="' . ( $disabled ? 'true' : 'false' ) . '"'
			. ( $disabled && '' !== $reason ? ' title="' . esc_attr( $reason ) . '" aria-describedby="' . esc_attr( $reason_id ) . '"' : '' )
			. ' data-ran-booster-update-button'
			. ' data-idle-label="' . esc_attr( __( 'Reinstall', 'ran-booster' ) ) . '"'
			. ' data-update-can-run="' . ( $can_run ? '1' : '0' ) . '"'
			. ' data-reinstall-confirm-title="' . esc_attr( (string) ( $item['confirm_title'] ?? '' ) ) . '"'
			. ' data-reinstall-confirm-context="' . esc_attr( (string) ( $item['confirm_context'] ?? '' ) ) . '"'
			. ' data-reinstall-confirm-action="' . esc_attr( __( 'Reinstall', 'ran-booster' ) ) . '"'
			. ' data-reinstall-confirm-message="' . esc_attr( __( 'Reinstalling replaces the files with the latest commit and overwrites local changes.', 'ran-booster' ) ) . '">'
			. '<span id="ran-booster-update-label-' . $row_number . '" data-ran-booster-update-label>' . esc_html( $button_label ) . '</span>'
			. '</button>'
			. '<span id="' . esc_attr( $reason_id ) . '" class="ran-booster-reason-tooltip__bubble" role="tooltip" hidden>' . esc_html( $reason ) . '</span>'
			. '</span>';
	}

	/**
	 * What the list would now offer on the row this attempt ran against, judged on the newest attempt.
	 *
	 * @param array<array-key, array<string, mixed>>|null $providers          The provider list, read once per request when first needed.
	 * @param array<array-key, mixed>                     $submitted_expected The row's loaded `expected_*` inputs, used to detect stale row forms.
	 * @return array{can_run?: bool, settled_reason?: string, confirm_title?: string, confirm_context?: string} Empty when the attempt names no row.
	 * @throws Throwable When the package, its activity or the providers cannot be read.
	 */
	private function row_eligibility(
		DeploymentAttempt $attempt,
		string $package_type,
		?array &$providers,
		array $submitted_expected
	): array {
		$request = $attempt->get_request();
		if ( null === $request->installed_identifier || $attempt->safe_data()['package_type'] !== $package_type ) {
			return array();
		}
		$reload  = __( 'This package changed. Reload the page before reinstalling.', 'ran-booster' );
		$changed = array(
			'can_run'        => false,
			'settled_reason' => $reload,
		);
		try {
			$package = 'plugin' === $package_type
				? $this->plugins->booster_plugin_from_file( $request->installed_identifier )
				: $this->themes->booster_theme_from_stylesheet( $request->installed_identifier );
		} catch ( PluginNotFound | ThemeNotFound ) {
			return $changed;
		}
		// Switching to Releases keeps the adoption token, but that row has no branch Reinstall.
		if ( AdoptionIdentity::of( $package ) !== $request->adoption_token || PackageSource::BRANCH !== $package->get_source() ) {
			return $changed;
		}
		$providers ??= array_column( $this->provider_settings->build_package_list(), null, 'code' );
		$summary     = $this->attempts->package_activity_summary( $package_type, (string) $package->get_slug(), $request->adoption_token );
		$current     = PackagePagePresenter::reinstall_eligibility(
			$package,
			$providers[ (string) $package->get_provider_code() ] ?? null,
			$summary['latest'],
			PackageMutationGuard::is_working_copy_identifier( $package_type, (string) $package->get_identifier() )
		);

		$can_run        = '' === $current['disabled_reason'];
		$settled_reason = $current['disabled_reason'];
		if ( $can_run && array() !== $submitted_expected ) {
			foreach ( PackagePagePresenter::expected_package_fields( $package ) as $field => $expected_value ) {
				if ( ! isset( $submitted_expected[ $field ] ) || ! is_string( $submitted_expected[ $field ] ) || ! hash_equals( $expected_value, $submitted_expected[ $field ] ) ) {
					$can_run        = false;
					$settled_reason = $reload;
					break;
				}
			}
		}

		return array(
			'can_run'         => $can_run,
			'settled_reason'  => $settled_reason,
			'confirm_title'   => sprintf(
				/* translators: %s: package name. */
				__( 'Reinstall %s?', 'ran-booster' ),
				$package->get_display_name()
			),
			'confirm_context' => PackagePagePresenter::reinstall_confirm_context(
				(string) $package->get_branch(),
				PackagePagePresenter::deployed_commit_from_attempt( $package, $summary['last_successful'] )
			),
		);
	}

	/** @return array{status: int, html: string, headers: array<string, string>} */
	private function error( string $message, int $status ): array {
		return array(
			'status'  => $status,
			'html'    => esc_html( $message ),
			'headers' => array(
				'Cache-Control' => self::NO_STORE,
				'HX-Reswap'     => 'none',
			),
		);
	}
}
