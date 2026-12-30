<?php
/**
 * Behavioral, capability, escaping, and panel projection tests for WebhookDisplayModel.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement\Display;

require_once __DIR__ . '/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Package;
use RAN\Storage\Database;
use RAN\Tests\Admin\WebhookManagement\WebhookManagementFixtures;

/** Verifies capability-gated links, notice mapping, listen boundaries, and safe external-URL rendering. */
final class WebhookDisplayModelTest extends TestCase {
	use WebhookManagementFixtures;

	#[Before]
	protected function reset_display_globals(): void {
		$GLOBALS['ran_booster_webhook_display_test_translations'] = array();
		unset( $GLOBALS['ran_booster_webhook_display_test_multisite'], $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_blog_id'], $GLOBALS['ran_booster_webhook_display_test_options'] );
	}

	public function test_receiver_and_site_reason_messages_enforce_capabilities_multisite_priority_and_external_link_marking(): void {
		foreach ( array(
			array( false, array( 'manage_options' => true ), '<a href="https://example.test/wp-admin/options-general.php">public HTTPS URL</a>' ),
			array( false, array( 'manage_options' => false ), null ),
			array( true, array_combine( array( 'manage_sites', 'manage_options' ), array( true, false ) ), '<a href="https://example.test/wp-admin/network/site-info.php?id=7">public HTTPS URL</a>' ),
			array( true, array_combine( array( 'manage_sites', 'manage_options' ), array( false, true ) ), null ),
		) as [$multisite, $caps, $expected_link] ) {
			$GLOBALS['ran_booster_webhook_display_test_multisite']    = $multisite;
			$GLOBALS['ran_booster_webhook_display_test_blog_id']      = 7;
			$GLOBALS['ran_booster_webhook_display_test_capabilities'] = $caps;
			$message = WebhookDisplayModel::receiver_unavailable_message( true );
			if ( null === $expected_link ) {
				self::assertStringNotContainsString( '<a ', $message );
			} else {
				self::assertStringContainsString( $expected_link, $message );
			}
		}

		$GLOBALS['ran_booster_webhook_display_test_multisite'] = false;
		foreach ( array(
			array( 'database_unavailable', array( 'callback_requires_public_https', 'database_unavailable' ), 'admin.php?page=ran-booster&amp;tab=troubleshooting' ),
			array( 'secrets_storage_unavailable', array( 'secrets_storage_not_configured', 'secrets_storage_unavailable' ), 'admin.php?page=ran-booster-settings#ran-booster-storage' ),
			array( 'secrets_storage_not_configured', array( 'callback_requires_public_https', 'secrets_storage_not_configured' ), null ),
		) as [$expected, $reasons, $expected_url] ) {
			self::assertSame( $expected, WebhookDisplayModel::primary_site_reason( $reasons ) );
			if ( null !== $expected_url ) {
				self::assertStringContainsString( $expected_url, (string) WebhookDisplayModel::site_reason_message( $expected, true ) );
			}
		}
		self::assertStringContainsString( 'admin.php?page=ran-booster-plugins', (string) WebhookDisplayModel::site_reason_message( 'managed_packages_unavailable', true ) );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', (string) WebhookDisplayModel::site_reason_message( 'secrets_storage_not_configured', true ) );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', WebhookDisplayModel::storage_setup_available_message( true ) );
		self::assertNull( WebhookDisplayModel::site_reason_message( 'unknown_code', true ) );

		self::with_globals(
			array(
				'ran_booster_webhook_display_test_multisite' => true,
				'ran_booster_package_view_multisite' => true,
			),
			static function (): void {
				$network_storage = 'wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage';
				self::assertStringContainsString( $network_storage, (string) WebhookDisplayModel::site_reason_message( 'secrets_storage_not_configured', true ) );
				self::assertStringContainsString( $network_storage, WebhookDisplayModel::storage_setup_available_message( true ) );
			}
		);

		$off_site = WebhookDisplayModel::link_sentence( 'See <tag> %1$sGitHub%2$s.', 'https://github.com/owner/repo/settings/hooks', true );
		foreach ( array( '&lt;tag&gt;', 'target="_blank" rel="noopener noreferrer"', '(opens in a new tab)' ) as $needle ) {
			self::assertStringContainsString( $needle, $off_site );
		}
		$internal = WebhookDisplayModel::link_sentence( 'Open %1$sSecrets%2$s.', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', true );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=gh', $internal );
		self::assertStringNotContainsString( 'target="_blank"', $internal );
		self::assertSame( 'See GitHub.', WebhookDisplayModel::link_sentence( 'See %1$sGitHub%2$s.', 'https://github.com/owner/repo', false ) );
	}

	/** @return array<string, array{string, string, ?string, string, list<string>, list<string>}> */
	public static function notice_branch_cases(): array {
		return array(
			'classic_scope on remove never appends manual clause' => array( 'classic_scope_insufficient', 'GitHub', 'remove', 'failed', array( 'admin:repo_hook', 'Nothing was changed.' ), array( 'by hand' ) ),
			'fine_grained on upsert has no remove clause'  => array( 'fine_grained_permission_denied', 'GitHub', 'upsert', 'failed', array( 'Webhooks permission' ), array( 'by hand' ) ),
			'fine_grained on remove appends manual clause' => array( 'fine_grained_permission_denied', 'GitHub', 'remove', 'failed', array( 'Webhooks permission', 'by hand on GitHub' ), array() ),
			'permission_denied on remove appends manual clause' => array( 'permission_denied', 'GitHub', 'remove', 'failed', array( 'by hand on GitHub' ), array() ),
			'credential_rejected on remove appends manual clause' => array( 'credential_rejected', 'GitHub', 'remove', 'failed', array( 'by hand on GitHub' ), array() ),
			'repo_not_found on remove appends manual clause' => array( 'repository_not_found_or_no_access', 'GitHub', 'remove', 'failed', array( 'by hand on GitHub' ), array() ),
			'transport_other failed vs ambiguous'          => array( 'transport_other', 'GitHub', 'upsert', 'failed', array( 'Nothing was changed' ), array( 'outcome is unknown' ) ),
			'transport_other ambiguous'                    => array( 'transport_other', 'GitHub', 'upsert', 'ambiguous', array( 'outcome is unknown' ), array( 'Nothing was changed' ) ),
			'rate_limited failed'                          => array( 'rate_limited', 'GitHub', 'upsert', 'failed', array( 'Nothing was changed' ), array( 'outcome was not confirmed' ) ),
			'rate_limited ambiguous'                       => array( 'rate_limited', 'GitHub', 'upsert', 'ambiguous', array( 'outcome was not confirmed' ), array( 'Nothing was changed' ) ),
			'percent sign in provider label'               => array( 'removed', '100% Git', 'remove', 'succeeded', array( 'Webhook removed from 100% Git.' ), array() ),
			'missing webhook secret'                       => array( 'missing_webhook_secret', 'GitHub', 'upsert', 'failed', array( 'Select a webhook secret' ), array() ),
			'webhook_secret_exists avoids remote inspect'  => array( 'webhook_secret_exists', 'GitHub', 'upsert', 'failed', array( 'already exists', 'Nothing was changed' ), array( 'Inspect the Git provider' ) ),
			'webhook_secret_limit_reached avoids remote inspect' => array( 'webhook_secret_limit_reached', 'GitHub', 'upsert', 'failed', array( 'webhook secret limit', 'Nothing was changed' ), array( 'Inspect the Git provider' ) ),
			'secret_preparation_failed avoids remote inspect' => array( 'secret_preparation_failed', 'GitHub', 'upsert', 'failed', array( 'prepare the local webhook secret', 'Nothing was changed' ), array( 'Inspect the Git provider' ) ),
			'secret_rollback_failed'                       => array( 'secret_rollback_failed', 'GitHub', 'upsert', 'failed', array( 'restore the previous webhook secret' ), array( 'Nothing was changed' ) ),
		);
	}

	/**
	 * @param list<string> $contains
	 * @param list<string> $excludes
	 */
	#[DataProvider( 'notice_branch_cases' )]
	public function test_notice_maps_operation_state_and_local_secret_branches( string $code, string $provider_label, ?string $operation, string $state, array $contains, array $excludes ): void {
		$notice = $this->display_model()->notice( $code, $provider_label, null, $operation, $state );
		foreach ( $contains as $expected ) {
			self::assertStringContainsString( $expected, $notice );
		}
		foreach ( $excludes as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $notice );
		}
	}

	public function test_panel_preselects_credential_and_created_secret_enforces_listen_boundary_and_maps_outcomes(): void {
		$secret_id = 'wh_' . str_repeat( 'a', 24 );
		$since     = '2026-09-05T12:00:00Z';
		$url       = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories';
		$pkg       = array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) );
		$creds     = array( 'cred_1' => 'Repo token' );
		$profiles  = array( $secret_id => self::webhook_profile_entry( 'Repository secret' ) );

		$before = $this->display_model( self::state_rows( '2026-09-05T11:59:59Z', null, $secret_id, 1 ), $pkg, $creds, $profiles );
		self::assertNull( $before->panel( 'gh', 'GitHub', '101', $url, null, false ) );
		$listen = $before->panel( 'gh', 'GitHub', '101', $url, 'configuration_confirmed', true, null, null, 'ping_requested', 'validate', 'succeeded', 'succeeded', $since );
		self::assertIsArray( $listen );
		self::assertIsArray( $listen['result'] );
		self::assertSame(
			array( 'cred_1', $secret_id, array( 'upsert', 'validate', 'remove' ), 'Set up', 'Remove webhook', 'notice-warning' ),
			array( $listen['management_credential_id'], $listen['webhook_profile_id'], array_column( $listen['operations'], 'key' ), $listen['operations'][0]['label'], $listen['operations'][2]['confirm_title'], $listen['result']['class'] )
		);
		self::assertArrayHasKey( 'listen', $listen['result'] );

		$multi = $this->display_model( array(), $pkg, array_combine( array( 'cred_1', 'cred_2' ), array( 'Contents', 'Webhooks' ) ) )->panel( 'gh', 'GitHub', '101', $url, null, true );
		self::assertIsArray( $multi );
		self::assertNull( $multi['management_credential_id'] );
		self::assertSame( array( 'cred_1', 'cred_2' ), array_column( $multi['credential_choices'], 'id' ) );

		$after   = $this->display_model( self::state_rows( '2026-09-05T12:00:00Z' ), $pkg, $creds );
		$settled = $after->panel( 'gh', 'GitHub', '101', $url, 'configuration_confirmed', true, null, null, 'ping_requested', 'validate', 'succeeded', 'succeeded', $since );
		self::assertIsArray( $settled );
		self::assertIsArray( $settled['result'] );
		self::assertArrayNotHasKey( 'listen', $settled['result'] );
		self::assertSame( array( 'notice-success', 'Signed delivery received' ), array( $settled['result']['class'], $settled['result']['lines'][1]['text'] ?? null ) );

		foreach ( array(
			array( 'GitHub', 'configuration_drift', 'skipped', 'validate', null, 'key', 'webhook_management_configuration_drift', false ),
			array( 'GitHub', 'configuration_confirmed', 'operation_failed', 'validate', 'failed', 'class', 'notice-error', false ),
			array( 'Bitbucket', 'configuration_confirmed', 'ping_unsupported', 'validate', 'failed', 'class', 'notice-info', true ),
			array( 'Bitbucket', 'configured_pending_delivery', 'ping_unsupported', 'upsert', 'failed', 'class', 'notice-success', false ),
		) as [$label, $result_code, $ping, $op, $ping_state, $field, $expected, $assert_no_listen] ) {
			$panel = $after->panel( 'gh', $label, '101', $url, $result_code, true, null, null, $ping, $op, 'succeeded', $ping_state );
			self::assertSame( $expected, $panel['result'][ $field ] ?? null );
			if ( $assert_no_listen ) {
				self::assertArrayNotHasKey( 'listen', $panel['result'] ?? array() );
			}
		}

		$active_owner = array(
			'label'       => 'Shared org hook',
			'scope'       => 'owner',
			'scope_label' => 'Owner',
		);
		self::assertSame( 'Shared org hook (Owner)', WebhookDisplayModel::webhook_profile_placeholder( $active_owner, true ) );
		self::assertSame( 'Env hook', WebhookDisplayModel::webhook_profile_placeholder( array( 'label' => 'Env hook' ), true ) );
		self::assertSame( 'Choose a webhook secret', WebhookDisplayModel::webhook_profile_placeholder( $active_owner, false ) );
		self::assertSame( 'Choose a webhook secret', WebhookDisplayModel::webhook_profile_placeholder( null, true ) );

		$blocked_with_secret = $after->unavailable_panel( 'gh', 'GitHub', '101', 'owner/repo', $url, 'Site blocked.', null, $active_owner );
		$blocked_empty       = $after->unavailable_panel( 'gh', 'GitHub', '101', 'owner/repo', $url, 'Site blocked.' );
		self::assertSame( 'Shared org hook (Owner)', $blocked_with_secret['webhook_profile_placeholder'] );
		self::assertSame( 'Choose a webhook secret', $blocked_empty['webhook_profile_placeholder'] );
	}

	/** @return iterable<string, array{string, string, ?string, 'secrets'|'webhooks', string, ?string, bool, bool, string}> */
	public static function action_link_result_cases(): iterable {
		yield 'local_profile_release_failed authorized' => array( 'local_profile_release_failed', 'upsert', null, 'secrets', 'Webhook secrets', null, true, false, '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Webhook secrets</a>' );
		yield 'profile_cleanup_failed multisite' => array( 'profile_cleanup_failed', 'upsert', null, 'secrets', 'Webhook secrets', null, true, true, '<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Webhook secrets</a>' );
		yield 'secret_rollback_failed unauthorized' => array( 'secret_rollback_failed', 'upsert', null, 'secrets', 'Webhook secrets', null, false, false, 'Inspect Webhook secrets before retrying.' );
		yield 'webhook_secret_exists authorized' => array( 'webhook_secret_exists', 'upsert', null, 'secrets', 'Webhook secrets', null, true, false, 'delete it in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Webhook secrets</a>' );
		yield 'webhook_secret_limit_reached authorized' => array( 'webhook_secret_limit_reached', 'upsert', null, 'secrets', 'Webhook secrets', null, true, false, 'unused secret in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Webhook secrets</a>' );
		yield 'secret_preparation_failed single destination' => array( 'secret_preparation_failed', 'upsert', null, 'secrets', 'Webhook secrets', null, true, false, 'review <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Webhook secrets</a> and try again.' );
		yield 'operation_failed external https' => array( 'operation_failed', 'upsert', null, 'webhooks', 'Git provider', 'https://github.com/owner/repo/settings/hooks', true, false, 'Check the webhook on the <a href="https://github.com/owner/repo/settings/hooks" target="_blank" rel="noopener noreferrer">Git provider <span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span></a>, then Validate.' );
		yield 'validate ping operation_failed external https' => array( 'configuration_confirmed', 'validate', 'operation_failed', 'webhooks', 'Git provider', 'https://github.com/owner/repo/settings/hooks', true, false, '<strong>Ping:</strong> Webhook management could not confirm the operation outcome. Check the webhook on the <a href="https://github.com/owner/repo/settings/hooks" target="_blank" rel="noopener noreferrer">Git provider <span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span></a>, then Validate.' );
		yield 'setup_compensation_incomplete external https' => array( 'setup_compensation_incomplete', 'upsert', null, 'webhooks', 'Git provider', 'https://github.com/owner/repo/settings/hooks', true, false, '<a href="https://github.com/owner/repo/settings/hooks" target="_blank" rel="noopener noreferrer">Git provider ' );
		yield 'setup_failed_ambiguous invalid scheme fallback' => array( 'setup_failed_ambiguous', 'upsert', null, 'webhooks', 'Git provider', 'http://github.com/owner/repo/settings/hooks', true, false, 'Check the webhook on the Git provider, then Validate.' );
		yield 'setup_outcome_unknown javascript scheme fallback' => array( 'setup_outcome_unknown', 'upsert', null, 'webhooks', 'Git provider', 'javascript:alert(1)', true, false, 'Check the webhook on the Git provider, then Validate.' );
		yield 'reconfigure_failed_ambiguous missing url fallback' => array( 'reconfigure_failed_ambiguous', 'upsert', null, 'webhooks', 'Git provider', null, true, false, 'inspect the hook at the Git provider before retrying.' );
	}

	#[DataProvider( 'action_link_result_cases' )]
	public function test_result_notices_render_gated_internal_and_safe_external_action_links( string $code, string $operation, ?string $ping, string $destination, string $phrase, ?string $webhooks_url, bool $authorized, bool $multisite, string $expected ): void {
		self::with_globals(
			array(
				'ran_booster_package_view_multisite' => $multisite,
				'ran_booster_test_capabilities'      => array_fill_keys( array( 'manage_options', 'activate_plugins' ), $authorized ),
			),
			function () use ( $code, $operation, $ping, $destination, $phrase, $webhooks_url, $authorized, $expected ): void {
				$display = $this->display_model();
				$context = array_combine( array( 'result', 'operation', 'state', 'ping', 'ping_state', 'since', 'remediation', 'ping_remediation' ), array( $code, $operation, null === $ping ? 'failed' : 'succeeded', $ping, null === $ping ? null : 'failed', null, null, null ) );
				$result  = $display->panel_result_from_context( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', $context );
				self::assertIsArray( $result );
				$target_entry = 'validate' === $operation ? ( $result['lines'][1] ?? array() ) : $result;
				self::assertSame( $destination, $target_entry['link_destination'] ?? null );
				$model      = array_combine( array( 'result', 'secrets_url', 'webhooks_url' ), array( $result, $display->provider_settings_url( 'gh', 'signing-secrets' ), $webhooks_url ) );
				$panel_part = 'result';
				ob_start();
				require dirname( __DIR__, 4 ) . '/RAN/Admin/WebhookManagement/views/panel.php';
				$html = (string) ob_get_clean();
				self::assertStringContainsString( $expected, $html );
				self::assertStringContainsString( $phrase, wp_strip_all_tags( $html ) );
				if ( 'secret_preparation_failed' === $code ) {
					self::assertStringNotContainsString( 'Secure credential storage', $result['message'] );
				}
				if ( ( ! $authorized && 'secrets' === $destination ) || ( 'webhooks' === $destination && ( null === $webhooks_url || ! str_starts_with( $webhooks_url, 'https://' ) ) ) ) {
					self::assertStringNotContainsString( '<a ', $html );
				}
			}
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param list<Package>                       $plugins
	 * @param array<string, string>               $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	private function display_model( array $state_rows = array(), array $plugins = array(), array $credentials = array(), array $webhook_profiles = array() ): WebhookDisplayModel {
		$repos         = $this->package_repositories( $plugins );
		$cred_profiles = array();
		foreach ( $credentials as $id => $label ) {
			$cred_profiles[ $id ] = self::credential_profile( $id, $label );
		}
		$secrets = $this->secrets_file_stub( $cred_profiles, $webhook_profiles );
		$state   = self::state_store_from_rows( $state_rows );

		return new WebhookDisplayModel(
			new WebhookReadiness( $repos['plugin_repo'], $repos['theme_repo'], $secrets, $this->createStub( Database::class ), static fn (): bool => true, static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', $state ),
			$state
		);
	}
}
