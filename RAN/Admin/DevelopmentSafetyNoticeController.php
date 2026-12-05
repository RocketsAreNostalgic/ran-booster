<?php

declare(strict_types=1);

namespace RAN\Admin;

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

	public function __construct( private NoticePreference $preferences = new NoticePreference() ) {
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
			return wp_send_json_error(
				array( 'message' => __( 'You are not allowed to dismiss this notice.', 'ran-booster' ) ),
				403
			);
		}

		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			return wp_send_json_error(
				array( 'message' => __( 'The notice dismissal request expired. Reload the page and try again.', 'ran-booster' ) ),
				403
			);
		}

		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return wp_send_json_error(
				array( 'message' => __( 'RAN Booster could not identify the current administrator.', 'ran-booster' ) ),
				403
			);
		}

		$mode  = isset( $_POST['mode'] ) && is_string( $_POST['mode'] )
			? wp_unslash( $_POST['mode'] )
			: NoticePreference::MODE_ACKNOWLEDGE;
		$state = isset( $_POST['state'] ) && is_string( $_POST['state'] ) ? wp_unslash( $_POST['state'] ) : '';
		if ( CoreSelfUpdateDevelopmentNotice::NOTICE_STATE === $state ) {
			if ( NoticePreference::MODE_ACKNOWLEDGE !== $mode
				|| ! $this->preferences->save( $user_id, CoreSelfUpdateDevelopmentNotice::USER_META_KEY, $state, $mode ) ) {
				return wp_send_json_error(
					array( 'message' => __( 'RAN Booster could not remember the notice dismissal.', 'ran-booster' ) ),
					500
				);
			}

			return wp_send_json_success( array( 'dismissed' => true ) );
		}

		$surface = array_search( $state, self::LOCAL_DEVELOPMENT_SURFACES, true );
		if ( false === $surface ) {
			return wp_send_json_error(
				array( 'message' => __( 'The notice dismissal request expired. Reload the page and try again.', 'ran-booster' ) ),
				403
			);
		}
		if ( NoticePreference::MODE_ACKNOWLEDGE !== $mode
			|| ! $this->preferences->save_events(
				$user_id,
				self::USER_META_KEY,
				array( $surface => $state ),
				NoticePreference::MODE_DISMISS,
				self::LOCAL_DEVELOPMENT_SURFACES
			) ) {
			return wp_send_json_error(
				array( 'message' => __( 'RAN Booster could not remember the notice dismissal.', 'ran-booster' ) ),
				500
			);
		}

		return wp_send_json_success( array( 'dismissed' => true ) );
	}
}
