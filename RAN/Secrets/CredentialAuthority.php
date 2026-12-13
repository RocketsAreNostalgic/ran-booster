<?php
/**
 * Core capability gate for using or choosing saved repository credentials.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

/**
 * Enforces the shared capability invariant required to use saved repository credentials.
 *
 * @internal Core credential authority policy.
 */
final class CredentialAuthority {

	/** Whether the current user may use a saved credential: both capabilities, as for secure storage. */
	public static function held(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'activate_plugins' );
	}
}
