<?php
/**
 * Behavioral, capability, escaping, and panel projection tests for WebhookDisplayModel.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement\Display;

require_once __DIR__ . '/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookStateStore;

final class WebhookDisplayModelTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$GLOBALS['ran_booster_webhook_display_test_translations'] = array();
		unset(
			$GLOBALS['ran_booster_webhook_display_test_multisite'],
			$GLOBALS['ran_booster_webhook_display_test_capabilities'],
			$GLOBALS['ran_booster_webhook_display_test_blog_id'],
			$GLOBALS['ran_booster_webhook_display_test_options']
		);
	}

	public function test_receiver_and_site_reason_messages_enforce_capabilities_multisite_priority_and_external_link_marking(): void {
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/options-general.php">public HTTPS URL</a>', WebhookDisplayModel::receiver_unavailable_message( true ) );

		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => false );
		self::assertStringNotContainsString( '<a ', WebhookDisplayModel::receiver_unavailable_message( true ) );

		// Multisite manage_sites gate (isolated: granted vs denied).
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = true;
		$GLOBALS['ran_booster_webhook_display_test_blog_id']      = 7;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array(
			'manage_sites'   => true,
			'manage_options' => false,
		);
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/network/site-info.php?id=7">public HTTPS URL</a>', WebhookDisplayModel::receiver_unavailable_message( true ) );

		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array(
			'manage_sites'   => false,
			'manage_options' => true,
		);
		self::assertStringNotContainsString( '<a ', WebhookDisplayModel::receiver_unavailable_message( true ) );

		// Site-reason precedence, messages, multisite URL routing, and unknown-code null.
		$GLOBALS['ran_booster_webhook_display_test_multisite'] = false;
		self::assertSame( 'database_unavailable', WebhookDisplayModel::primary_site_reason( array( 'callback_requires_public_https', 'database_unavailable' ) ) );
		self::assertSame( 'secrets_storage_unavailable', WebhookDisplayModel::primary_site_reason( array( 'secrets_storage_not_configured', 'secrets_storage_unavailable' ) ) );
		self::assertSame( 'secrets_storage_not_configured', WebhookDisplayModel::primary_site_reason( array( 'callback_requires_public_https', 'secrets_storage_not_configured' ) ) );
		self::assertStringContainsString( 'admin.php?page=ran-booster&amp;tab=troubleshooting', (string) WebhookDisplayModel::site_reason_message( 'database_unavailable', true ) );
		self::assertStringContainsString( 'admin.php?page=ran-booster-settings#ran-booster-storage', (string) WebhookDisplayModel::site_reason_message( 'secrets_storage_unavailable', true ) );
		self::assertStringContainsString( 'admin.php?page=ran-booster-plugins', (string) WebhookDisplayModel::site_reason_message( 'managed_packages_unavailable', true ) );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', (string) WebhookDisplayModel::site_reason_message( 'secrets_storage_not_configured', true ) );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', WebhookDisplayModel::storage_setup_available_message( true ) );
		self::assertNull( WebhookDisplayModel::site_reason_message( 'unknown_code', true ) );

		$previous_multisite = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		try {
			$GLOBALS['ran_booster_webhook_display_test_multisite'] = true;
			$GLOBALS['ran_booster_package_view_multisite']         = true;
			self::assertStringContainsString( 'wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', (string) WebhookDisplayModel::site_reason_message( 'secrets_storage_not_configured', true ) );
			self::assertStringContainsString( 'wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', WebhookDisplayModel::storage_setup_available_message( true ) );
		} finally {
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			}
		}

		// link_sentence marks off-site URLs, keeps wp-admin links unmarked, escapes HTML, and strips tags when unlinked.
		$GLOBALS['ran_booster_webhook_display_test_multisite'] = false;
		$off_site = WebhookDisplayModel::link_sentence( 'See <tag> %1$sGitHub%2$s.', 'https://github.com/owner/repo/settings/hooks', true );
		self::assertStringContainsString( '&lt;tag&gt;', $off_site );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $off_site );
		self::assertStringContainsString( '(opens in a new tab)', $off_site );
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
	public function test_notice_maps_operation_state_and_local_secret_branches(
		string $code,
		string $provider_label,
		?string $operation,
		string $state,
		array $contains,
		array $excludes
	): void {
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
		$pkg       = array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) );
		$creds     = array( 'cred_1' => 'Repo token' );
		$profiles  = array(
			$secret_id => array_combine(
				array( 'label', 'scope', 'target', 'authority_id', 'source', 'immutable', 'configured' ),
				array( 'Repository secret', 'repository', 'owner/repo', '101', 'file', false, true )
			),
		);

		$before = $this->display_model( array( 'gh:101' => $this->state_row( '2026-09-05T11:59:59Z', $secret_id ) ), $pkg, $creds, $profiles );
		self::assertNull( $before->panel( 'gh', 'GitHub', '101', $url, null, false ) );
		$listen = $before->panel( 'gh', 'GitHub', '101', $url, 'configuration_confirmed', true, null, null, 'ping_requested', 'validate', 'succeeded', 'succeeded', $since );
		self::assertIsArray( $listen );
		self::assertSame( 'cred_1', $listen['management_credential_id'] );
		self::assertSame( $secret_id, $listen['webhook_profile_id'] );
		self::assertSame( array( 'upsert', 'validate', 'remove' ), array_column( $listen['operations'], 'key' ) );
		self::assertSame( 'Set up', $listen['operations'][0]['label'] );
		self::assertSame( 'Remove webhook', $listen['operations'][2]['confirm_title'] );
		self::assertIsArray( $listen['result'] );
		self::assertArrayHasKey( 'listen', $listen['result'] );
		self::assertSame( 'notice-warning', $listen['result']['class'] );

		// Multiple eligible credentials leave management_credential_id unselected.
		$multi = $this->display_model(
			array(),
			$pkg,
			array(
				'cred_1' => 'Contents',
				'cred_2' => 'Webhooks',
			)
		)->panel( 'gh', 'GitHub', '101', $url, null, true );
		self::assertIsArray( $multi );
		self::assertNull( $multi['management_credential_id'] );
		self::assertSame( array( 'cred_1', 'cred_2' ), array_column( $multi['credential_choices'], 'id' ) );

		// Delivery at/after $since settles; validate drift, ping failure, and ping_unsupported map classes cleanly.
		$after   = $this->display_model( array( 'gh:101' => $this->state_row( '2026-09-05T12:00:00Z' ) ), $pkg, $creds );
		$settled = $after->panel( 'gh', 'GitHub', '101', $url, 'configuration_confirmed', true, null, null, 'ping_requested', 'validate', 'succeeded', 'succeeded', $since );
		self::assertIsArray( $settled );
		self::assertIsArray( $settled['result'] );
		self::assertArrayNotHasKey( 'listen', $settled['result'] );
		self::assertSame( 'notice-success', $settled['result']['class'] );
		self::assertSame( 'Signed delivery received', $settled['result']['lines'][1]['text'] ?? null );

		$drift = $after->panel( 'gh', 'GitHub', '101', $url, 'configuration_drift', true, null, null, 'skipped', 'validate', 'succeeded' );
		self::assertSame( 'webhook_management_configuration_drift', $drift['result']['key'] ?? null );
		$ping_fail = $after->panel( 'gh', 'GitHub', '101', $url, 'configuration_confirmed', true, null, null, 'operation_failed', 'validate', 'succeeded', 'failed' );
		self::assertSame( 'notice-error', $ping_fail['result']['class'] ?? null );
		$val_unsup = $after->panel( 'gh', 'Bitbucket', '101', $url, 'configuration_confirmed', true, null, null, 'ping_unsupported', 'validate', 'succeeded', 'failed' );
		self::assertSame( 'notice-info', $val_unsup['result']['class'] ?? null );
		self::assertArrayNotHasKey( 'listen', $val_unsup['result'] ?? array() );
		$up_unsup = $after->panel( 'gh', 'Bitbucket', '101', $url, 'configured_pending_delivery', true, null, null, 'ping_unsupported', 'upsert', 'succeeded', 'failed' );
		self::assertSame( 'notice-success', $up_unsup['result']['class'] ?? null );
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
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities']      = array_fill_keys( array( 'manage_options', 'activate_plugins' ), $authorized );
		try {
			$display = $this->display_model();
			$result  = $display->panel_result_from_context(
				'gh',
				'GitHub',
				'101',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
				array_combine(
					array( 'result', 'operation', 'state', 'ping', 'ping_state', 'since', 'remediation', 'ping_remediation' ),
					array( $code, $operation, null === $ping ? 'failed' : 'succeeded', $ping, null === $ping ? null : 'failed', null, null, null )
				)
			);
			self::assertIsArray( $result );
			$target_entry = 'validate' === $operation ? ( $result['lines'][1] ?? array() ) : $result;
			self::assertSame( $destination, $target_entry['link_destination'] ?? null );
			$model      = array(
				'result'       => $result,
				'secrets_url'  => $display->provider_settings_url( 'gh', 'signing-secrets' ),
				'webhooks_url' => $webhooks_url,
			);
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
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	/** @return array<string, mixed> */
	private function state_row( ?string $verified_at, ?string $created_secret_id = null ): array {
		return array_combine(
			array( 'schema_version', 'last_verified_at', 'last_verified_secret_id', 'created_secret_id', 'created_secret_revision' ),
			array( WebhookStateStore::SCHEMA_VERSION, $verified_at, null, $created_secret_id, null === $created_secret_id ? null : 1 )
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param list<Package>                       $plugins
	 * @param array<string, string>               $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	private function display_model(
		array $state_rows = array(),
		array $plugins = array(),
		array $credentials = array(),
		array $webhook_profiles = array()
	): WebhookDisplayModel {
		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$secrets = new class( $credentials, $webhook_profiles ) extends SecretsFile {
			/**
			 * @param array<string, string>               $credentials
			 * @param array<string, array<string, mixed>> $webhook_profiles
			 */
			public function __construct( private readonly array $credentials, private readonly array $webhook_profiles ) {
				parent::__construct( '/unused/display-secrets.php', array() );
			}
			public function assert_managed_storage_ready(): void {}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixed test double.
			public function credential_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				$profiles = array();
				foreach ( $this->credentials as $id => $label ) {
					$profiles[ $id ] = array_combine(
						array( 'id', 'provider', 'label', 'kind', 'configuration', 'source', 'immutable', 'configured', 'self_destruct', 'destroy_on' ),
						array( $id, 'gh', $label, 'fine_grained', array(), 'file', false, true, false, null )
					);
				}
				return $profiles;
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixed test double.
			public function webhook_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				return $this->webhook_profiles;
			}
		};
		$state   = new WebhookStateStore(
			static fn (): bool => true,
			static fn (): array => array(
				'exists' => array() !== $state_rows,
				'value'  => $state_rows,
			)
		);
		return new WebhookDisplayModel(
			new WebhookReadiness( $plugin_repo, $theme_repo, $secrets, $this->createStub( Database::class ), static fn (): bool => true, static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', $state ),
			$state
		);
	}

	private function branch_package( string $id, string $repo, string $repo_id, string $cred_id ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $id );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', $repo, $repo_id, 'main', '' !== $cred_id, '' === $cred_id ? null : $cred_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '' === $repo_id ? null : $repo_id );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( $cred_id );
		return $package;
	}
}
