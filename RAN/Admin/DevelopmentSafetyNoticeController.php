<?php
/**
 * AJAX dismissal handler for per-administrator development safety, source-checkout, and provider trust notices.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

/** Validates capability, nonce, and exact active state tokens before persisting notice dismissals. */
final class DevelopmentSafetyNoticeController {

	public const AJAX_ACTION             = 'ran_booster_dismiss_development_safety_notice';
	public const NONCE_ACTION            = 'ran-booster-development-safety-notice';
	public const USER_META_KEY           = '_ran_booster_development_safety_notice_dismissed';
	public const SURFACE_ONBOARDING      = 'onboarding';
	public const SURFACE_INSTALL         = 'install';
	public const ONBOARDING_NOTICE_STATE = 'local-development-onboarding-v1';
	public const INSTALL_NOTICE_STATE    = 'local-development-install-v1';

	/** Independent per-user local-development dismissal states stored under USER_META_KEY. */
	private const LOCAL_DEVELOPMENT_SURFACES = array(
		self::SURFACE_ONBOARDING => self::ONBOARDING_NOTICE_STATE,
		self::SURFACE_INSTALL    => self::INSTALL_NOTICE_STATE,
	);

	public function __construct(
		private NoticePreference $preferences = new NoticePreference(),
		private ?ProviderSettingsPresenter $provider_settings = null
	) {
	}

	public static function is_surface_dismissed( int $user_id, string $surface, ?NoticePreference $preferences = null ): bool {
		$state = self::LOCAL_DEVELOPMENT_SURFACES[ $surface ] ?? null;
		if ( $user_id < 1 || null === $state ) {
			return false;
		}

		return in_array(
			$surface,
			( $preferences ?? new NoticePreference() )->suppressed_events(
				$user_id,
				self::USER_META_KEY,
				array( $surface => $state )
			),
			true
		);
	}

	public function handle(): mixed {
		if ( ! current_user_can( 'manage_options' ) ) {
			return wp_send_json_error( array( 'message' => __( 'You are not allowed to dismiss this notice.', 'ran-booster' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			return wp_send_json_error( array( 'message' => __( 'The notice dismissal request expired. Reload the page and try again.', 'ran-booster' ) ), 403 );
		}
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return wp_send_json_error( array( 'message' => __( 'Booster could not identify the current administrator.', 'ran-booster' ) ), 403 );
		}

		$mode  = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? wp_unslash( $_POST['mode'] ) : NoticePreference::MODE_ACKNOWLEDGE;
		$state = isset( $_POST['state'] ) && is_string( $_POST['state'] ) ? wp_unslash( $_POST['state'] ) : '';
		if ( CoreSelfUpdateDevelopmentNotice::NOTICE_STATE === $state ) {
			return NoticePreference::MODE_ACKNOWLEDGE === $mode && $this->preferences->save( $user_id, CoreSelfUpdateDevelopmentNotice::USER_META_KEY, $state, $mode )
				? wp_send_json_success( array( 'dismissed' => true ) )
				: wp_send_json_error( array( 'message' => __( 'Booster could not remember the notice dismissal.', 'ran-booster' ) ), 500 );
		}

		if ( 1 === preg_match( ProviderSettingsPresenter::TRUST_NOTICE_STATE_PATTERN, $state ) ) {
			if ( NoticePreference::MODE_DISMISS !== $mode ) {
				return wp_send_json_error( array( 'message' => __( 'The notice preference is invalid. Reload the page and try again.', 'ran-booster' ) ), 400 );
			}
			$known         = $this->provider_settings?->provider_trust_notice_states() ?? array();
			$provider_code = null;
			foreach ( $known as $code => $known_state ) {
				if ( hash_equals( $known_state, $state ) ) {
					$provider_code = $code;
					break;
				}
			}
			if ( null === $provider_code ) {
				return wp_send_json_error( array( 'message' => __( 'The notice dismissal request expired. Reload the page and try again.', 'ran-booster' ) ), 403 );
			}
			return $this->preferences->save_events( $user_id, ProviderSettingsPresenter::TRUST_NOTICE_USER_META_KEY, array( $provider_code => $state ), NoticePreference::MODE_DISMISS, $known )
				? wp_send_json_success( array( 'dismissed' => true ) )
				: wp_send_json_error( array( 'message' => __( 'Booster could not remember the notice dismissal.', 'ran-booster' ) ), 500 );
		}

		$surface = array_search( $state, self::LOCAL_DEVELOPMENT_SURFACES, true );
		if ( false === $surface ) {
			return wp_send_json_error( array( 'message' => __( 'The notice dismissal request expired. Reload the page and try again.', 'ran-booster' ) ), 403 );
		}
		return NoticePreference::MODE_ACKNOWLEDGE === $mode && $this->preferences->save_events( $user_id, self::USER_META_KEY, array( $surface => $state ), NoticePreference::MODE_DISMISS, self::LOCAL_DEVELOPMENT_SURFACES )
			? wp_send_json_success( array( 'dismissed' => true ) )
			: wp_send_json_error( array( 'message' => __( 'Booster could not remember the notice dismissal.', 'ran-booster' ) ), 500 );
	}
}
