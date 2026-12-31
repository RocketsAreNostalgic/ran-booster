<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Core admin notice and feedback-flash view rendered from Dashboard messages.
 *
 * @var list<array<string, mixed>> $messages
 * @var array<string, mixed>|null  $updater_lock_owner
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$notice_messages = isset( $messages ) && is_array( $messages ) ? $messages : array();

// A warning or error in the same response qualifies a success (#755 R12): it stays a static notice.
$notice_qualified = false;
$notice_has_error = false;
foreach ( $notice_messages as $message ) {
	$notice_qualified = $notice_qualified || ( is_array( $message ) && in_array( $message['type'] ?? null, array( 'warning', 'error' ), true ) );
	$notice_has_error = $notice_has_error || ( is_array( $message ) && 'error' === ( $message['type'] ?? null ) );
}
$feedback_items = '';

foreach ( $notice_messages as $message ) {
	if ( is_array( $message )
		&& in_array( $message['type'] ?? null, array( 'info', 'warning', 'error', 'success' ), true )
		&& is_string( $message['message'] ?? null )
	) {
		// A producer names its result with a closed `feedback` code. A confirmed success then goes to the snackbar host;
		// any other result stays here as the record.
		$feedback_key = is_string( $message['feedback'] ?? null ) && 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $message['feedback'] ) ? $message['feedback'] : '';
		// The queue summary is also the live progress region (R9), so it stays a notice the host reads, whatever its intent.
		$is_bulk_queue_notice = 'bulk_update_queue' === ( $message['code'] ?? null )
			&& is_int( $message['queued_updates'] ?? null )
			&& is_int( $message['skipped_updates'] ?? null );
		$feedback_key         = $is_bulk_queue_notice ? 'bulk_update_queue' : $feedback_key;
		if ( ! $notice_has_error && 'success' === $message['type'] && ( str_starts_with( $feedback_key, 'package_' ) || ( '' === $feedback_key && 'bulk_update_queue' !== ( $message['code'] ?? null ) ) ) ) {
			echo '<span hidden data-ran-booster-confirmed-package-result></span>';
		}
		if ( '' !== $feedback_key && 'success' === $message['type'] && ! $notice_qualified && ! $is_bulk_queue_notice ) {
			$feedback_items .= \RAN\Admin\Feedback\FeedbackFlash::item( $feedback_key, 'success', wp_strip_all_tags( $message['message'] ) );
			continue;
		}
		if ( '' !== $feedback_key && in_array( $message['type'], array( 'warning', 'info' ), true ) && ! empty( $message['summary_only'] ) && ! $notice_has_error ) {
			echo '<span hidden data-ran-booster-confirmed-package-result></span>';
			$action_url      = is_string( $message['action_url'] ?? null ) && '' !== $message['action_url'] ? $message['action_url'] : null;
			$action_label    = is_string( $message['action_label'] ?? null ) && '' !== $message['action_label'] ? $message['action_label'] : null;
			$feedback_items .= \RAN\Admin\Feedback\FeedbackFlash::item( $feedback_key, $message['type'], wp_strip_all_tags( $message['message'] ), $action_url, $action_label, 'warning' === $message['type'] );
			continue;
		}
		// Any other coded result is its own record: the notice carries the key and role, and the host reads its text from it.
		$notice_coded     = '' !== $feedback_key && ( 'success' !== $message['type'] || $is_bulk_queue_notice );
		$notice_intent    = $message['type'];
		$is_package_saved = 'success' === $message['type'] && ! $is_bulk_queue_notice && ! $notice_qualified
			&& is_string( $message['saved_package'] ?? null )
			&& in_array( $message['saved_type'] ?? null, array( 'plugin', 'theme' ), true );
		$notice_title     = is_string( $message['title'] ?? null ) && '' !== $message['title'] ? $message['title'] : '';
		$attributes       = array();
		if ( $notice_coded ) {
			$attributes['data-feedback-key'] = $feedback_key;
			if ( ! $is_bulk_queue_notice ) {
				$attributes['role'] = 'error' === $message['type'] ? 'alert' : 'status';
			}
		}
		if ( 'success' === $message['type'] && ! $is_bulk_queue_notice ) {
			$attributes['data-ran-booster-package-success'] = true;
		}
		if ( $is_package_saved ) {
			$attributes['data-ran-booster-package-saved'] = true;
			$attributes['data-ran-booster-saved-package'] = $message['saved_package'];
			$attributes['data-ran-booster-saved-type']    = $message['saved_type'];
		}
		if ( $is_bulk_queue_notice ) {
			$attributes['data-ran-booster-update-summary'] = true;
			$attributes['data-queued']                     = (string) $message['queued_updates'];
			$attributes['data-skipped']                    = (string) $message['skipped_updates'];
		}
		$notice_body = 'ran_booster_credentials_error' === ( $message['code'] ?? null ) && 'error' === $message['type']
			? wp_kses( \RAN\Admin\ProviderProfileAdminController::storage_error_html( $message['message'] ), array( 'a' => array( 'href' => true ) ) )
			: wp_kses_post( $message['message'] );
		$description = '<p' . ( $is_bulk_queue_notice ? ' aria-live="polite" data-ran-booster-update-summary-message' : '' ) . '>' . $notice_body . '</p>';
		$actions     = $is_bulk_queue_notice && current_user_can( 'manage_options' )
			? '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link ran-booster-feedback__activity" href="' . esc_url( \RAN\Admin\AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=activity' ) ) . '">' . esc_html__( 'View activity', 'ran-booster' ) . '</a>'
			: '';
		\RAN\Admin\Component\AdminNotice::print(
			$notice_intent,
			$description,
			array(
				'title_html'  => '' !== $notice_title ? wp_kses_post( $notice_title ) : '',
				'actions'     => $actions,
				'dismissible' => $is_bulk_queue_notice,
				'attributes'  => $attributes,
			)
		);
	}
}
echo \RAN\Admin\Feedback\FeedbackFlash::container( $feedback_items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- container() escapes every dynamic value; the key is a closed code.
if ( isset( $updater_lock_owner ) && is_array( $updater_lock_owner ) ) {
	require __DIR__ . '/updater-lock-owner.php';
}
