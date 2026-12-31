<?php
/**
 * Closed-code per-user feedback flash and multisite-safe Activity link formatter.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Feedback;

use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;

/**
 * Per-user one-shot feedback flash for the next Booster screen render.
 *
 * The flash holds closed codes only. Display copy is resolved from the code at
 * render time, so no text, URL or data from any caller can enter storage or
 * markup. Unknown codes are dropped.
 *
 * @internal
 */
final class FeedbackFlash {

	public const USER_META_KEY = '_ran_booster_feedback_flash';

	private const TTL       = 60;
	private const MAX_ITEMS = 3;

	/** Store the codes for this user's next Booster screen. A later call replaces an unread flash. */
	public static function enqueue( string ...$codes ): void {
		$user_id = get_current_user_id();
		$codes   = array_slice(
			array_values( array_unique( array_filter( $codes, static fn ( string $code ): bool => null !== self::definition( $code ) ) ) ),
			0,
			self::MAX_ITEMS
		);
		if ( $user_id < 1 || array() === $codes ) {
			return;
		}

		update_user_meta(
			$user_id,
			self::USER_META_KEY,
			array(
				'site'  => get_current_blog_id(),
				'at'    => time(),
				'codes' => $codes,
			)
		);
	}

	/** Print the static fallback for this user's flash once, then delete it. */
	public static function render(): void {
		$user_id = get_current_user_id();
		$flash   = $user_id < 1 || ! current_user_can( 'manage_options' ) ? null : get_user_meta( $user_id, self::USER_META_KEY, true );
		if ( ! is_array( $flash ) ) {
			return;
		}

		$at = $flash['at'] ?? null;
		if ( ! is_int( $at ) || time() - $at > self::TTL || ! is_array( $flash['codes'] ?? null ) ) {
			delete_user_meta( $user_id, self::USER_META_KEY );
			return;
		}
		// Another site's screen leaves the flash for its own site, and it expires.
		if ( ( $flash['site'] ?? null ) !== get_current_blog_id() ) {
			return;
		}
		// Deleting the exact value is the claim: the tab that loses the race prints nothing.
		if ( ! delete_user_meta( $user_id, self::USER_META_KEY, $flash ) ) {
			return;
		}

		$items = '';
		foreach ( $flash['codes'] as $code ) {
			$definition = is_string( $code ) ? self::definition( $code ) : null;
			if ( null === $definition ) {
				continue;
			}
			if ( 'deployment_runner_spawn_failed' === $code ) {
				$diagnostics_url = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
					. '?page=ran-booster&tab=troubleshooting&panel=diagnostics';
				$body_html       = '<span>' . sprintf(
					esc_html( $definition[1] ),
					'<a class="ran-booster-feedback__activity" href="' . esc_url( $diagnostics_url ) . '">',
					'</a>'
				) . '</span>';
				$items          .= self::render_item( $code, $definition[0], $body_html, true );
				continue;
			}
			$activity_url = ( $definition[2] ?? false ) ? self::activity_url() : null;
			$items       .= self::item( $code, $definition[0], $definition[1], $activity_url, null, 'warning' === $definition[0] );
		}
		echo self::container( $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- container() escapes every dynamic value; the code is a closed vocabulary member.
	}

	/** One static feedback item: a closed key and fixed Core copy, which the client host turns into a snackbar. */
	public static function item(
		string $key,
		string $intent,
		string $text,
		?string $activity_url = null,
		?string $action_label = null,
		bool $standalone = false
	): string {
		$link_label = null !== $action_label && '' !== trim( $action_label )
			? trim( $action_label )
			: __( 'View activity', 'ran-booster' );
		$activity   = null !== $activity_url && '' !== $activity_url
			? ' <a class="ran-booster-feedback__activity" href="' . esc_url( $activity_url ) . '">' . esc_html( $link_label ) . '</a>'
			: '';

		return self::render_item( $key, $intent, esc_html( $text ) . $activity, $standalone );
	}

	/** The one item wrapper; $body_html must already be escaped. */
	private static function render_item( string $key, string $intent, string $body_html, bool $standalone = false ): string {
		$standalone_attr = $standalone ? ' data-feedback-standalone="1"' : '';

		return '<div class="ran-booster-feedback__item" data-feedback-key="' . esc_attr( $key ) . '" data-intent="' . esc_attr( $intent ) . '"' . $standalone_attr . ' role="' . ( 'error' === $intent ? 'alert' : 'status' ) . '">' . $body_html . '</div>';
	}

	/** The container the client host consumes, or nothing when there are no items. */
	public static function container( string $items ): string {
		return '' === $items ? '' : '<div class="ran-booster-feedback" data-ran-booster-feedback>' . $items . '</div>';
	}

	/** The whole sentence shared by the Check releases update-available fallback and the notice. */
	public static function release_checked(): string {
		return __( 'Release check complete.', 'ran-booster' );
	}

	/** The one copy source for a ready Switch to releases readiness check, shared by HTMX and no-JS flash. */
	public static function release_switch_check_ready(): string {
		return __( 'Release readiness check complete. Ready to switch to releases.', 'ran-booster' );
	}

	/**
	 * The one copy source for a Check releases result that is not a success:
	 * the inline notice shows the summary and the detail, and the host reads the summary from the notice for the snackbar.
	 *
	 * @return array{0: 'info'|'error'|'warning', 1: string, 2: string}|null Intent, summary and detail for a closed result code.
	 */
	public static function check_result( string $code, string $version = '' ): ?array {
		return match ( $code ) {
			'refresh_newer_while_off'    => array(
				'info',
				self::valid_version( $version )
					/* translators: %s: release version. */
					? sprintf( __( 'Newer release %s available. Updates are off for this package.', 'ran-booster' ), $version )
					: __( 'Newer release available. Updates are off for this package.', 'ran-booster' ),
				'',
			),
			'refresh_recent'             => array( 'info', __( 'Checked a moment ago.', 'ran-booster' ), '' ),
			'refresh_current_while_off'  => array( 'info', __( 'Checked: no newer release. Updates are off for this package.', 'ran-booster' ), '' ),
			'refresh_skipped_disabled'   => array( 'info', __( 'Check not run. Updates are off for this package.', 'ran-booster' ), __( 'Nothing is wrong. Turn updates on in the package settings to check for releases.', 'ran-booster' ) ),
			'refresh_skipped_forced_off' => array( 'info', __( 'Check not run. Site configuration turns updates off.', 'ran-booster' ), __( 'Nothing is wrong. Site configuration blocks updates for every package; change it there to allow checks.', 'ran-booster' ) ),
			'refresh_unchecked'          => array( 'warning', __( 'Releases were not checked. Use Check releases to retry.', 'ran-booster' ), '' ),
			'refresh_rejected'           => array( 'warning', __( 'The newest release cannot be used.', 'ran-booster' ), __( 'It did not pass Booster\'s eligibility checks. Activity records the reason.', 'ran-booster' ) ),
			'refresh_rate_limited'       => array( 'warning', __( 'The Git provider rate-limited this lookup. Try again later.', 'ran-booster' ), '' ),
			'refresh_check_failed'       => array( 'error', __( 'The release check failed.', 'ran-booster' ), __( 'Booster could not finish the check. Try again; if it repeats, see Activity.', 'ran-booster' ) ),
			'refresh_failed'             => array( 'error', __( 'The release check could not start. Review this package’s published release settings, then retry.', 'ran-booster' ), '' ),
			default                      => null,
		};
	}

	/** Build a multisite-safe Booster Activity URL, filtered to a validated managed package when known. */
	public static function activity_url( string $provider_code = '', string $package_type = '', string $package_identifier = '' ): string {
		$base = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
			. '?page=ran-booster&tab=troubleshooting&panel=activity';
		if ( '' === $provider_code || '' === $package_identifier || ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			return $base;
		}
		if ( strlen( $package_identifier ) > 255 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $package_identifier ) ) {
			return $base;
		}
		try {
			$normalized_provider = ProviderCode::parse( $provider_code )->value;
		} catch ( InvalidProviderCode ) {
			return $base;
		}
		$encoded = wp_json_encode( array( $normalized_provider, $package_type, $package_identifier ) );

		return is_string( $encoded )
			? $base . '&activity_package=' . rawurlencode( $encoded )
			: $base;
	}

	/**
	 * Escaped HTML for a Check releases detail line, linking Activity from Core's closed route when the user can open it.
	 *
	 * Plain-text callers and snackbar summaries keep check_result() so no markup enters storage or live announcements.
	 */
	public static function check_result_detail_html(
		string $code,
		string $provider_code = '',
		string $package_type = '',
		string $package_identifier = ''
	): string {
		$check = self::check_result( $code );
		if ( null === $check || '' === $check[2] ) {
			return '';
		}
		if ( ! in_array( $code, array( 'refresh_rejected', 'refresh_check_failed' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return esc_html( $check[2] );
		}
		$link = '<a href="' . esc_url( self::activity_url( $provider_code, $package_type, $package_identifier ) ) . '">' . esc_html__( 'Activity', 'ran-booster' ) . '</a>';

		return match ( $code ) {
			'refresh_rejected' => sprintf(
				/* translators: %s: link to Booster Activity. */
				esc_html__( 'It did not pass Booster\'s eligibility checks. %s records the reason.', 'ran-booster' ),
				$link
			),
			'refresh_check_failed' => sprintf(
				/* translators: %s: link to Booster Activity. */
				esc_html__( 'Booster could not finish the check. Try again; if it repeats, see %s.', 'ran-booster' ),
				$link
			),
		};
	}

	private static function valid_version( string $version ): bool {
		return 1 === preg_match( '/\A[0-9A-Za-z][0-9A-Za-z._-]{0,63}\z/', $version );
	}

	/** The one copy source for a release settings operation success, shared by the snackbar and the inline notice. */
	public static function release_operation_success( string $code ): ?string {
		return match ( $code ) {
			'release_enabled'         => __( 'Release tracking enabled.', 'ran-booster' ),
			'release_channel_changed' => __( 'Release track changed. The installed package was not changed and Automatic was reset to Manual.', 'ran-booster' ),
			'branch_restored'         => __( 'Switched to Branch. The chosen branch build was installed and Updates are set to Manual.', 'ran-booster' ),
			default                   => null,
		};
	}

	/** @return array{0: 'success'|'info'|'warning', 1: string, 2?: bool}|null Intent, fixed Core copy, and optional View activity link flag for a closed code. */
	private static function definition( string $code ): ?array {
		$operation = self::release_operation_success( $code );
		if ( null !== $operation ) {
			return array( 'success', $operation );
		}
		return match ( $code ) {
			'release_channel_current'             => array( 'info', __( 'This package is already using the selected release track. No settings were changed.', 'ran-booster' ) ),
			'release_check_current'               => array( 'success', __( 'Release check complete. No newer eligible release was found.', 'ran-booster' ) ),
			'release_check_update'                => array( 'success', self::release_checked() ),
			'release_switch_check_ready'          => array( 'success', self::release_switch_check_ready() ),
			'core_updates_checked'                => array( 'success', __( 'The Core updates check completed.', 'ran-booster' ) ),
			'storage_configured'                  => array( 'success', __( 'Secure credential storage was configured.', 'ran-booster' ) ),
			'storage_adopted'                     => array( 'success', __( 'Existing credential storage was reconnected.', 'ran-booster' ) ),
			'storage_reset'                       => array( 'success', __( 'Credential storage was reset.', 'ran-booster' ) ),
			'storage_site_origin_confirmed'       => array( 'success', __( 'Credential storage confirmed for this site address.', 'ran-booster' ) ),
			'deployment_runner_requested'         => array( 'success', __( 'The deployment runner was requested.', 'ran-booster' ), true ),
			'deployment_runner_already_scheduled' => array( 'info', __( 'The deployment runner is already scheduled.', 'ran-booster' ), true ),
			'deployment_runner_not_required'      => array( 'info', __( 'No queued deployments need the runner right now.', 'ran-booster' ) ),
			/* translators: 1: opening link tag to Diagnostics; 2: closing link tag. */
			'deployment_runner_spawn_failed'      => array( 'warning', __( 'The deployment runner is scheduled, but WordPress could not trigger WP-Cron immediately. Run %1$sDiagnostics%2$s if deployments stay queued.', 'ran-booster' ) ),
			'deployment_worker_reconciled'        => array( 'success', __( 'The protected deployment action was accepted.', 'ran-booster' ), true ),
			'deployment_retry_allowed'            => array( 'success', __( 'Retry is allowed. No package files or settings were changed. Pushes received while this package needed attention were skipped and will not replay automatically; use Reinstall or push again to catch up.', 'ran-booster' ) ),
			'debug_capture_started'               => array( 'success', __( 'Temporary logging capture started.', 'ran-booster' ) ),
			'debug_capture_stopped'               => array( 'success', __( 'Temporary logging capture stopped.', 'ran-booster' ) ),
			'debug_capture_deleted'               => array( 'success', __( 'Temporary logging capture deleted.', 'ran-booster' ) ),
			'credential_validated'                => array( 'success', __( 'Repository credential validated successfully.', 'ran-booster' ) ),
			'public_lookup_profile_saved'         => array( 'success', __( 'Default public repository lookup profile saved.', 'ran-booster' ) ),
			'public_lookup_profile_anonymous'     => array( 'success', __( 'Public repository lookup will use anonymous access.', 'ran-booster' ) ),
			default                               => null,
		};
	}
}
