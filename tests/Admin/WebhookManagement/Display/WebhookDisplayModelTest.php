<?php
/**
 * Unit tests for Core webhook display model sentences, results, and panel projections.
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
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

final class WebhookDisplayModelTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_webhook_display_test_translations'] = array();
		unset(
			$GLOBALS['ran_booster_webhook_display_test_multisite'],
			$GLOBALS['ran_booster_webhook_display_test_capabilities'],
			$GLOBALS['ran_booster_webhook_display_test_blog_id']
		);
	}

	public function test_receiver_sentence_links_where_the_site_address_is_set_only_for_a_user_who_can_set_it(): void {
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		self::assertSame(
			'This site needs a <a href="https://example.test/wp-admin/options-general.php">public HTTPS URL</a> to receive webhooks; manual updates still work.',
			WebhookDisplayModel::receiver_unavailable_message( true )
		);

		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => false );
		self::assertSame(
			'This site needs a public HTTPS URL to receive webhooks; manual updates still work.',
			WebhookDisplayModel::receiver_unavailable_message( true )
		);

		$GLOBALS['ran_booster_webhook_display_test_multisite']    = true;
		$GLOBALS['ran_booster_webhook_display_test_blog_id']      = 7;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_sites' => true );
		self::assertSame(
			'This site needs a <a href="https://example.test/wp-admin/network/site-info.php?id=7">public HTTPS URL</a> to receive webhooks; manual updates still work.',
			WebhookDisplayModel::receiver_unavailable_message( true )
		);
	}

	public function test_site_reason_sentences_carry_one_link_to_their_fix_and_escape_their_text(): void {
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		self::assertSame(
			'database_unavailable',
			WebhookDisplayModel::primary_site_reason( array( 'callback_requires_public_https', 'database_unavailable' ) )
		);

		$db = WebhookDisplayModel::site_reason_message( 'database_unavailable', true );
		self::assertIsString( $db );
		self::assertStringContainsString( 'admin.php?page=ran-booster&amp;tab=troubleshooting', $db );

		$secrets = WebhookDisplayModel::site_reason_message( 'secrets_storage_unavailable', true );
		self::assertIsString( $secrets );
		self::assertStringContainsString( 'admin.php?page=ran-booster-settings#ran-booster-storage', $secrets );

		$not_configured = WebhookDisplayModel::site_reason_message( 'secrets_storage_not_configured', true );
		self::assertIsString( $not_configured );
		self::assertStringContainsString( 'not set up yet', $not_configured );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $not_configured );
		self::assertStringContainsString( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $not_configured );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', $not_configured );
		self::assertStringNotContainsString( 'target="_blank"', $not_configured );

		$setup_available = WebhookDisplayModel::storage_setup_available_message( true );
		self::assertStringContainsString( 'not set up yet', $setup_available );
		self::assertStringContainsString( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $setup_available );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', $setup_available );
		self::assertStringNotContainsString( 'target="_blank"', $setup_available );

		// Multisite links route to network admin Settings.
		$previous_multisite = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		try {
			$GLOBALS['ran_booster_webhook_display_test_multisite'] = true;
			$GLOBALS['ran_booster_package_view_multisite']         = true;
			self::assertStringContainsString(
				'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage',
				(string) WebhookDisplayModel::site_reason_message( 'secrets_storage_not_configured', true )
			);
			self::assertStringContainsString(
				'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage',
				WebhookDisplayModel::storage_setup_available_message( true )
			);
		} finally {
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			}
		}

		self::assertSame(
			'secrets_storage_unavailable',
			WebhookDisplayModel::primary_site_reason( array( 'secrets_storage_not_configured', 'secrets_storage_unavailable' ) )
		);
		self::assertSame(
			'secrets_storage_not_configured',
			WebhookDisplayModel::primary_site_reason( array( 'callback_requires_public_https', 'secrets_storage_not_configured' ) )
		);

		$packages = WebhookDisplayModel::site_reason_message( 'managed_packages_unavailable', true );
		self::assertIsString( $packages );
		self::assertStringContainsString( 'admin.php?page=ran-booster-plugins', $packages );

		self::assertNull( WebhookDisplayModel::site_reason_message( 'unknown_code', true ) );
	}

	public function test_link_sentence_marks_off_site_links_with_external_link_marker_and_leaves_wp_admin_links_unmarked(): void {
		$GLOBALS['ran_booster_webhook_display_test_multisite'] = false;

		$off_site = WebhookDisplayModel::link_sentence(
			'See %1$sthe delivery on GitHub%2$s.',
			'https://github.com/owner/repo/settings/hooks',
			true
		);
		self::assertSame(
			'See <a href="https://github.com/owner/repo/settings/hooks" target="_blank" rel="noopener noreferrer">the delivery on GitHub <span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span></a>.',
			$off_site
		);

		$internal = WebhookDisplayModel::link_sentence(
			'Open %1$sSigning secrets%2$s.',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
			true
		);
		self::assertSame(
			'Open <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Signing secrets</a>.',
			$internal
		);
		self::assertStringNotContainsString( 'target="_blank"', $internal );
		self::assertStringNotContainsString( '↗', $internal );

		$plain = WebhookDisplayModel::link_sentence(
			'See %1$sthe delivery on GitHub%2$s.',
			'https://github.com/owner/repo/settings/hooks',
			false
		);
		self::assertSame( 'See the delivery on GitHub.', $plain );
	}

	public function test_panel_result_exposes_stable_key_operation_and_concise_summary_for_validate_outcomes(): void {
		$model = $this->display_model(
			array(),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Repo token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			)
		);

		$drift = $model->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', 'configuration_drift', true, null, null, 'skipped', 'validate', 'succeeded' );
		self::assertIsArray( $drift );
		self::assertIsArray( $drift['result'] );
		self::assertSame( 'webhook_management_configuration_drift', $drift['result']['key'] ?? null );
		self::assertSame( 'validate', $drift['result']['operation'] ?? null );
		self::assertSame( 'The webhook settings on GitHub do not match this site. Run Set up to update them.', $drift['result']['summary'] ?? null );
		self::assertCount( 2, $drift['result']['lines'] ?? array() );

		$ping_failed = $model->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', 'configuration_confirmed', true, null, null, 'operation_failed', 'validate', 'succeeded', 'failed', null, 'Retry ping from provider.' );
		self::assertIsArray( $ping_failed );
		self::assertIsArray( $ping_failed['result'] );
		self::assertSame( 'notice-error', $ping_failed['result']['class'] );
		self::assertSame( 'Match', $ping_failed['result']['lines'][0]['text'] ?? null );
		self::assertSame( 'Webhook management could not confirm the operation outcome. Inspect the Git provider before retrying.', $ping_failed['result']['summary'] ?? null );
	}

	#[DataProvider( 'option_a_notice_cases' )]
	public function test_option_a_failure_and_outcome_sentences_match_approved_copy(
		string $code,
		string $provider_label,
		?string $operation,
		string $state,
		string $expected
	): void {
		$model = $this->display_model();

		self::assertSame( $expected, $model->notice( $code, $provider_label, null, $operation, $state ) );
	}

	/** @return array<string, array{string, string, ?string, string, string}> */
	public static function option_a_notice_cases(): array {
		return array(
			'classic scope on upsert'                      => array(
				'classic_scope_insufficient',
				'GitHub',
				'upsert',
				'failed',
				'This classic token needs the admin:repo_hook scope. Nothing was changed.',
			),
			'classic scope on remove NEVER has removal clause' => array(
				'classic_scope_insufficient',
				'GitHub',
				'remove',
				'failed',
				'This classic token needs the admin:repo_hook scope. Nothing was changed.',
			),
			'repository identity mismatch'                 => array(
				'repository_identity_mismatch',
				'GitHub',
				'upsert',
				'failed',
				'This credential is for a different repository. Nothing was changed.',
			),
			'fine-grained denied on upsert'                => array(
				'fine_grained_permission_denied',
				'GitHub',
				'upsert',
				'failed',
				'This fine-grained token needs the Webhooks permission (read and write) on this repository.',
			),
			'fine-grained denied on remove gets removal clause' => array(
				'fine_grained_permission_denied',
				'GitHub',
				'remove',
				'failed',
				'This fine-grained token needs the Webhooks permission (read and write) on this repository, or remove the webhook by hand on GitHub.',
			),
			'permission denied on remove gets removal clause' => array(
				'permission_denied',
				'GitHub',
				'remove',
				'failed',
				'The selected credential cannot manage webhooks on this repository, or remove the webhook by hand on GitHub.',
			),
			'credential rejected on remove gets removal clause' => array(
				'credential_rejected',
				'GitHub',
				'remove',
				'failed',
				'GitHub rejected the selected credential. Choose a valid credential and try again, or remove the webhook by hand on GitHub.',
			),
			'repo not found on remove gets removal clause' => array(
				'repository_not_found_or_no_access',
				'GitHub',
				'remove',
				'failed',
				'GitHub could not find the repository, or the credential cannot manage its webhooks, or remove the webhook by hand on GitHub.',
			),
			'assessment unavailable'                       => array(
				'assessment_unavailable',
				'GitHub',
				'upsert',
				'failed',
				'Couldn\'t reach GitHub. Nothing was changed; try again.',
			),
			'transport_other failed pre-mutation'          => array(
				'transport_other',
				'GitHub',
				'upsert',
				'failed',
				'Couldn\'t reach GitHub. Nothing was changed; try again.',
			),
			'transport_other ambiguous post-mutation'      => array(
				'transport_other',
				'GitHub',
				'upsert',
				'ambiguous',
				'Couldn\'t reach GitHub; the outcome is unknown. Validate or inspect the webhook on GitHub before retrying.',
			),
			'response_invalid'                             => array(
				'response_invalid',
				'GitHub',
				'validate',
				'failed',
				'GitHub returned an invalid repository response. Nothing was changed; try again.',
			),
			'matching_hooks_ambiguous'                     => array(
				'matching_hooks_ambiguous',
				'GitHub',
				'upsert',
				'failed',
				'More than one webhook for this site exists on GitHub. Remove the duplicates there, then try again.',
			),
			'rate limited failed'                          => array(
				'rate_limited',
				'GitHub',
				'upsert',
				'failed',
				'GitHub rate limited the request. Nothing was changed; try again.',
			),
			'rate limited ambiguous'                       => array(
				'rate_limited',
				'GitHub',
				'upsert',
				'ambiguous',
				'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed.',
			),
			'provider label with percent sign'             => array(
				'removed',
				'100% Git',
				'remove',
				'succeeded',
				'Webhook removed from 100% Git.',
			),
		);
	}

	public function test_panel_preselects_package_credential_and_created_secret_and_exposes_three_fixed_slots(): void {
		$secret_id = 'wh_' . str_repeat( 'a', 24 );
		$model     = $this->display_model(
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => null,
					'last_verified_secret_id' => null,
					'created_secret_id'       => $secret_id,
					'created_secret_revision' => 1,
				),
			),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Repo token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			),
			array(
				$secret_id => array(
					'label'        => 'Repository secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			)
		);

		$panel = $model->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', null, true );
		self::assertIsArray( $panel );
		self::assertSame( 'cred_1', $panel['management_credential_id'] );
		self::assertSame( $secret_id, $panel['webhook_profile_id'] );
		self::assertSame( array( 'upsert', 'validate', 'remove' ), array_column( $panel['operations'], 'key' ) );
		// Primary button always reads Set up / Setting up…, even when a matched hook or state record exists (#1495).
		self::assertSame( 'Set up', $panel['operations'][0]['label'] );
		self::assertSame( 'Setting up…', $panel['operations'][0]['busy_label'] );
		self::assertStringNotContainsString( 'Repair', $panel['operations'][0]['description'] );
		self::assertFalse( $panel['operations'][0]['novalidate'] );
		self::assertNull( $panel['operations'][0]['confirm_title'] );
		self::assertNull( $panel['operations'][0]['confirm_action'] );
		self::assertSame( 'Validate', $panel['operations'][1]['label'] );
		self::assertFalse( $panel['operations'][1]['novalidate'] );
		self::assertNull( $panel['operations'][1]['confirm_title'] );
		self::assertNull( $panel['operations'][1]['confirm_action'] );
		self::assertSame( 'Remove', $panel['operations'][2]['label'] );
		self::assertFalse( $panel['operations'][2]['novalidate'] );
		self::assertSame( 'Remove webhook', $panel['operations'][2]['confirm_title'] );
		self::assertSame( 'Remove', $panel['operations'][2]['confirm_action'] );

		foreach ( array( 'hook_absent', 'configuration_confirmed', 'configuration_drift', 'repaired_pending_delivery' ) as $code ) {
			$state_panel = $model->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', $code, true, null, null, 'skipped', 'validate', 'succeeded' );
			self::assertIsArray( $state_panel );
			self::assertSame( 'Set up', $state_panel['operations'][0]['label'], $code );
			self::assertSame( 'Setting up…', $state_panel['operations'][0]['busy_label'], $code );
		}
	}

	public function test_panel_and_cleanup_panel_leave_management_credential_unselected_when_multiple_eligible_credentials_exist(): void {
		$credentials = array(
			'cred_download' => array(
				'id'        => 'cred_download',
				'label'     => 'Contents token',
				'kind'      => 'fine_grained',
				'source'    => 'file',
				'immutable' => false,
			),
			'cred_webhooks' => array(
				'id'        => 'cred_webhooks',
				'label'     => 'Webhooks token',
				'kind'      => 'fine_grained',
				'source'    => 'file',
				'immutable' => false,
			),
		);

		$branch_model = $this->display_model(
			array(),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_download' ) ),
			$credentials
		);
		$panel        = $branch_model->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', null, true );
		self::assertIsArray( $panel );
		self::assertNull( $panel['management_credential_id'] );
		self::assertSame( array( 'cred_download', 'cred_webhooks' ), array_column( $panel['credential_choices'], 'id' ) );

		$release_model = $this->display_model(
			array(),
			array( $this->release_package( 'owner/one.php', 'owner/repo', '101', 'cred_download' ) ),
			$credentials
		);
		$cleanup       = $release_model->cleanup_panel(
			'gh',
			'GitHub',
			'101',
			'owner/repo',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
			true,
			true,
			false,
			''
		);
		self::assertNull( $cleanup['management_credential_id'] );
		self::assertTrue( $cleanup['operations'][0]['disabled'] );
		self::assertStringContainsString( 'Multiple saved credentials exist for GitHub.', $cleanup['operations'][0]['disabled_reason'] );
	}

	public function test_panel_listens_only_until_delivery_arrives_at_or_after_since(): void {
		$since     = '2026-09-05T12:00:00Z';
		$before    = $this->display_model(
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T11:59:59Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Repo token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			)
		);
		$listening = $before->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', 'configuration_confirmed', true, null, null, 'ping_requested', 'validate', 'succeeded', 'succeeded', $since );
		self::assertIsArray( $listening );
		self::assertIsArray( $listening['result'] );
		self::assertArrayHasKey( 'listen', $listening['result'] );
		self::assertSame( 'notice-warning', $listening['result']['class'] );

		$after   = $this->display_model(
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Repo token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			)
		);
		$settled = $after->panel( 'gh', 'GitHub', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories', 'configuration_confirmed', true, null, null, 'ping_requested', 'validate', 'succeeded', 'succeeded', $since );
		self::assertIsArray( $settled );
		self::assertIsArray( $settled['result'] );
		self::assertArrayNotHasKey( 'listen', $settled['result'] );
		self::assertSame( 'notice-success', $settled['result']['class'] );
		self::assertSame( 'Signed delivery received', $settled['result']['lines'][1]['text'] ?? null );
	}

	public function test_enrich_rows_projects_passive_verification_and_enables_management_action_when_eligible(): void {
		$model = $this->display_model(
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) )
		);

		$rows = $model->enrich_rows(
			array(
				'101' => array(
					'details' => array(),
					'actions' => array(
						'core:webhook-management' => array(
							'url'          => '',
							'disabled'     => true,
							'described_by' => 'reason',
						),
					),
				),
			),
			'gh',
			array( '101' => array( 'repository_id' => '101' ) ),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories'
		);

		self::assertFalse( $rows['101']['actions']['core:webhook-management']['disabled'] );
		self::assertSame( 'core:webhook-recorded-status', $rows['101']['details'][0]['key'] );
		self::assertSame( 'Signed delivery received', $rows['101']['details'][0]['value'] );
		self::assertSame( 'core:webhook-last-verified', $rows['101']['details'][1]['key'] );
		self::assertSame( '2026-09-05T12:00:00Z', $rows['101']['details'][1]['datetime'] );
	}

	public function test_format_verified_at_and_state_line_use_site_date_and_time_format_and_fall_back_gracefully(): void {
		$previous_options = $GLOBALS['ran_booster_webhook_display_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_webhook_display_test_options'] = array(
				'date_format' => 'F j, Y',
				'time_format' => 'g:i a',
			);
			self::assertSame(
				'December 6, 2026 10:00 pm',
				WebhookDisplayModel::format_verified_at( '2026-12-06T22:00:00Z' )
			);
			self::assertSame(
				'Signed delivery received; last verified on December 6, 2026 10:00 pm.',
				WebhookDisplayModel::state_line( true, '2026-12-06T22:00:00Z' )
			);
			self::assertSame(
				'not-a-timestamp',
				WebhookDisplayModel::format_verified_at( 'not-a-timestamp' )
			);

			// When site date/time options are absent, fall back gracefully to the raw ISO string.
			$GLOBALS['ran_booster_webhook_display_test_options'] = array();
			self::assertSame(
				'2026-12-06T22:00:00Z',
				WebhookDisplayModel::format_verified_at( '2026-12-06T22:00:00Z' )
			);
		} finally {
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_webhook_display_test_options'] );
			} else {
				$GLOBALS['ran_booster_webhook_display_test_options'] = $previous_options;
			}
		}
	}

	public function test_cleanup_panel_disables_remove_whenever_local_storage_is_not_ready(): void {
		$previous_file_mods  = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag       = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$previous_caps       = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$path_not_configured = new SecretsStorageUnavailable(
			'The encrypted Booster secrets path is not configured.',
			SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED
		);
		$constant_cred       = array(
			SecretsFile::CONSTANT_PROFILE => array(
				'id'        => SecretsFile::CONSTANT_PROFILE,
				'label'     => 'Constant token',
				'kind'      => 'fine_grained',
				'source'    => 'constant',
				'immutable' => true,
			),
		);
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
			$GLOBALS['ran_booster_test_capabilities']                = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);

			// State 1 (STORAGE_SETUP_AVAILABLE) with constant credential and site_blocked=false must still disable Remove.
			$state_one = $this->display_model(
				plugins: array( $this->release_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: $constant_cred,
				storage_failure: $path_not_configured,
				provisioning_status: SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' )
			);
			$panel_one = $state_one->cleanup_panel(
				'gh',
				'GitHub',
				'101',
				'owner/repo',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
				true,
				true,
				false,
				''
			);
			self::assertCount( 1, $panel_one['operations'] );
			self::assertSame( 'remove', $panel_one['operations'][0]['key'] );
			self::assertTrue( $panel_one['operations'][0]['disabled'] );
			self::assertSame( 'Secure credential storage is not set up yet.', $panel_one['operations'][0]['disabled_reason'] );
			self::assertNull( $panel_one['management_credential_id'] );
			self::assertNull( $panel_one['interaction_request'] );

			// State 2 (STORAGE_NOT_CONFIGURED) disables Remove even if a caller passes site_blocked=false.
			$state_two = $this->display_model(
				plugins: array( $this->release_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: $constant_cred,
				storage_failure: $path_not_configured,
				provisioning_status: SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' )
			);
			$panel_two = $state_two->cleanup_panel(
				'gh',
				'GitHub',
				'101',
				'owner/repo',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
				true,
				true,
				false,
				''
			);
			self::assertTrue( $panel_two['operations'][0]['disabled'] );
			self::assertSame( 'Secure credential storage is not set up yet.', $panel_two['operations'][0]['disabled_reason'] );
			self::assertNull( $panel_two['management_credential_id'] );
			self::assertNull( $panel_two['interaction_request'] );

			// State 3 (STORAGE_UNAVAILABLE) disables Remove even if a caller passes site_blocked=false.
			$state_three = $this->display_model(
				plugins: array( $this->release_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: $constant_cred,
				storage_failure: new SecretsStorageUnavailable( 'Missing key.', SecretsStorageUnavailable::REASON_KEY_MISSING )
			);
			$panel_three = $state_three->cleanup_panel(
				'gh',
				'GitHub',
				'101',
				'owner/repo',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
				true,
				true,
				false,
				''
			);
			self::assertTrue( $panel_three['operations'][0]['disabled'] );
			self::assertStringContainsString( 'secure credential storage is unavailable', $panel_three['operations'][0]['disabled_reason'] );
			self::assertNull( $panel_three['management_credential_id'] );
			self::assertNull( $panel_three['interaction_request'] );

			// Direct cleanup view rendering keeps the disabled Remove reason visible and referenced via aria-describedby in all three states without duplicate IDs.
			foreach (
				array(
					'state_1' => array( $panel_one, 'Secure credential storage is not set up yet.' ),
					'state_2' => array( $panel_two, 'Secure credential storage is not set up yet.' ),
					'state_3' => array( $panel_three, 'secure credential storage is unavailable' ),
				) as $state_label => list( $panel_model, $expected_reason )
			) {
				$html     = $this->render_cleanup_panel_view( $panel_model );
				$document = new \DOMDocument();
				$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new \DOMXPath( $document );

				$id_nodes = $xpath->query( '//*[@id]' );
				self::assertInstanceOf( \DOMNodeList::class, $id_nodes, $state_label );
				$seen_ids = array();
				foreach ( $id_nodes as $node ) {
					if ( $node instanceof \DOMElement ) {
						$id = $node->getAttribute( 'id' );
						self::assertArrayNotHasKey( $id, $seen_ids, $state_label . ': duplicate id ' . $id );
						$seen_ids[ $id ] = true;
					}
				}

				$buttons = $xpath->query( '//button[normalize-space(.)="Remove"]' );
				self::assertInstanceOf( \DOMNodeList::class, $buttons, $state_label );
				self::assertSame( 1, $buttons->length, $state_label );
				$remove = $buttons->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $remove, $state_label );
				self::assertTrue( $remove->hasAttribute( 'disabled' ), $state_label );
				self::assertSame( 'true', $remove->getAttribute( 'aria-disabled' ), $state_label );
				$described = preg_split( '/\s+/', trim( $remove->getAttribute( 'aria-describedby' ) ) );
				self::assertContains( 'repository-webhook-management-disabled-reason-remove', is_array( $described ) ? $described : array(), $state_label );

				$reason_nodes = $xpath->query( '//*[@id="repository-webhook-management-disabled-reason-remove"]' );
				self::assertInstanceOf( \DOMNodeList::class, $reason_nodes, $state_label );
				self::assertSame( 1, $reason_nodes->length, $state_label );
				$reason_node = $reason_nodes->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $reason_node, $state_label );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property.
				self::assertSame( 'p', strtolower( $reason_node->tagName ), $state_label );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property.
				self::assertStringContainsString( $expected_reason, (string) $reason_node->textContent, $state_label );
				$classes = preg_split( '/\s+/', trim( $reason_node->getAttribute( 'class' ) ) );
				self::assertNotContains( 'screen-reader-text', is_array( $classes ) ? $classes : array(), $state_label );
				self::assertFalse( $reason_node->hasAttribute( 'hidden' ), $state_label );
			}
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
	}

	public function test_missing_webhook_secret_maps_to_dedicated_field_guidance(): void {
		$model = $this->display_model();

		self::assertSame(
			'Select a webhook secret, then try again.',
			$model->notice( 'missing_webhook_secret', 'GitHub', null, 'upsert', 'failed' )
		);
	}

	/**
	 * Render the fixed Core cleanup view for one cleanup_panel() display model.
	 *
	 * @param array<string, mixed> $model
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Caller-bound view variable read by views/panel.php.
	private function render_cleanup_panel_view( array $model ): string {
		$panel_part             = 'cleanup';
		$form_attributes        = '';
		$site_notice_id         = '';
		$manual_setup_available = false;
		$manual_disabled_reason = '';
		$credential_error       = '';
		ob_start();
		require dirname( __DIR__, 4 ) . '/RAN/Admin/WebhookManagement/views/panel.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param list<Package>                       $plugins
	 * @param array<string, array<string, mixed>> $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	private function display_model(
		array $state_rows = array(),
		array $plugins = array(),
		array $credentials = array(),
		array $webhook_profiles = array(),
		?SecretsStorageUnavailable $storage_failure = null,
		?SecretsStorageProvisioningResult $provisioning_status = null
	): WebhookDisplayModel {
		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$database = $this->createMock( Database::class );
		$secrets  = new class( $credentials, $webhook_profiles, $storage_failure ) extends SecretsFile {
			/**
			 * @param array<string, array<string, mixed>> $credentials
			 * @param array<string, array<string, mixed>> $webhook_profiles
			 */
			public function __construct(
				private readonly array $credentials,
				private readonly array $webhook_profiles,
				private readonly ?SecretsStorageUnavailable $storage_failure
			) {
				parent::__construct( '/unused/display-secrets.php', array() );
			}

			public function assert_managed_storage_ready(): void {
				if ( null !== $this->storage_failure ) {
					throw $this->storage_failure;
				}
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed credential profiles.
			public function credential_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				$profiles = array();
				foreach ( $this->credentials as $id => $entry ) {
					$profiles[ $id ] = array(
						'id'            => is_string( $entry['id'] ?? null ) ? $entry['id'] : $id,
						'provider'      => 'gh',
						'label'         => is_string( $entry['label'] ?? null ) ? $entry['label'] : $id,
						'kind'          => is_string( $entry['kind'] ?? null ) ? $entry['kind'] : 'fine_grained',
						'configuration' => array(),
						'source'        => 'file' === ( $entry['source'] ?? null ) ? 'file' : 'constant',
						'immutable'     => (bool) ( $entry['immutable'] ?? false ),
						'configured'    => true,
						'self_destruct' => false,
						'destroy_on'    => null,
					);
				}

				return $profiles;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook profiles.
			public function webhook_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				return $this->webhook_profiles;
			}
		};

		$state = new WebhookStateStore(
			static fn (): bool => true,
			static fn (): array => array(
				'exists' => array() !== $state_rows,
				'value'  => $state_rows,
			)
		);

		$provisioner = null !== $provisioning_status
			? new class( $provisioning_status ) extends SecretsStorageProvisioner {
				public function __construct( private readonly SecretsStorageProvisioningResult $fixed_status ) {
					parent::__construct();
				}

				public function status(): SecretsStorageProvisioningResult {
					return $this->fixed_status;
				}
			}
			: null;

		return new WebhookDisplayModel(
			new WebhookReadiness(
				$plugin_repo,
				$theme_repo,
				$secrets,
				$database,
				static fn (): bool => true,
				static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
				$state,
				$provisioner
			),
			$state
		);
	}

	/** @return array<string, array{code: string, expected_fragment: string, forbid_remote_inspect: bool}> */
	public static function local_secret_preparation_notices(): array {
		return array(
			'duplicate repository secret' => array(
				'code'                  => 'webhook_secret_exists',
				'expected_fragment'     => 'already exists for this repository',
				'forbid_remote_inspect' => true,
			),
			'webhook secret limit'        => array(
				'code'                  => 'webhook_secret_limit_reached',
				'expected_fragment'     => 'reached its webhook secret limit',
				'forbid_remote_inspect' => true,
			),
			'local secret preparation'    => array(
				'code'                  => 'secret_preparation_failed',
				'expected_fragment'     => 'could not prepare the local webhook secret',
				'forbid_remote_inspect' => true,
			),
			'replaced secret rollback'    => array(
				'code'                  => 'secret_rollback_failed',
				'expected_fragment'     => 'could not restore the previous webhook secret',
				'forbid_remote_inspect' => false,
			),
		);
	}

	#[DataProvider( 'local_secret_preparation_notices' )]
	public function test_local_secret_preparation_notices_avoid_remote_inspection_guidance( string $code, string $expected_fragment, bool $forbid_remote_inspect ): void {
		$notice = $this->display_model()->notice( $code, 'GitHub', null, 'upsert', 'failed' );
		self::assertStringContainsString( $expected_fragment, $notice );
		if ( $forbid_remote_inspect ) {
			self::assertStringContainsString( 'Nothing was changed', $notice );
			self::assertStringNotContainsString( 'Inspect the Git provider', $notice );
		}
	}

	public function test_ping_unsupported_renders_informational_validate_and_success_setup_notices(): void {
		$model = $this->display_model(
			array(),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Repo token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			)
		);

		$validate_panel = $model->panel(
			'gh',
			'Bitbucket',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&panel=repositories',
			'configuration_confirmed',
			true,
			null,
			null,
			'ping_unsupported',
			'validate',
			'succeeded',
			'failed'
		);
		self::assertIsArray( $validate_panel );
		self::assertIsArray( $validate_panel['result'] );
		self::assertSame( 'notice-info', $validate_panel['result']['class'] );
		self::assertArrayNotHasKey( 'listen', $validate_panel['result'] );
		self::assertStringContainsString( 'Bitbucket does not support test pings', $validate_panel['result']['lines'][1]['text'] ?? '' );

		$setup_panel = $model->panel(
			'gh',
			'Bitbucket',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&panel=repositories',
			'configured_pending_delivery',
			true,
			null,
			null,
			'ping_unsupported',
			'upsert',
			'succeeded',
			'failed'
		);
		self::assertIsArray( $setup_panel );
		self::assertIsArray( $setup_panel['result'] );
		self::assertSame( 'notice-success', $setup_panel['result']['class'] );
		self::assertStringContainsString( 'Webhook set up. Bitbucket does not support test pings', $setup_panel['result']['message'] );
	}

	private function release_package( string $identifier, string $repository, string $repository_id, string $credential_id ): Package {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', $repository, $repository_id, 'main', '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}

	private function branch_package( string $identifier, string $repository, string $repository_id, string $credential_id ): Package {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', $repository, $repository_id, 'main', '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '' === $repository_id ? null : $repository_id );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}
}
