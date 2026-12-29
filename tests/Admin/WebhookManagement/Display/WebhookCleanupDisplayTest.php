<?php
/**
 * Fail-closed cleanup_panel() and views/panel.php rendering, escaping, and accessibility tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement\Display;

require_once __DIR__ . '/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Tests\Admin\WebhookManagement\WebhookManagementFixtures;
use RAN\Tests\Support\DomXPathTrait;

/**
 * Verifies fail-closed cleanup panel gating, entity escaping, row enrichment, and status labels.
 *
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
final class WebhookCleanupDisplayTest extends TestCase {
	use DomXPathTrait;
	use WebhookManagementFixtures;

	#[Before]
	protected function set_up_display_globals(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
	}

	#[After]
	protected function tear_down_display_globals(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_diagnostic_policy_allowed'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_cleanup_panel_disables_remove_across_non_ready_storage_states_multiple_credentials_and_renders_visible_reason(): void {
		$path_not_configured = new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
		$constant_cred       = array( SecretsFile::CONSTANT_PROFILE => self::credential_profile( SecretsFile::CONSTANT_PROFILE, 'Constant token', 'constant' ) );
		$return_url          = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories';

		$cases = array(
			'setup_available' => array(
				$this->display_model( $constant_cred, $path_not_configured, SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' ) ),
				'Secure credential storage is not set up yet.',
			),
			'not_configured'  => array(
				$this->display_model( $constant_cred, $path_not_configured, SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' ) ),
				'Secure credential storage is not set up yet.',
			),
			'unavailable'     => array(
				$this->display_model( $constant_cred, new SecretsStorageUnavailable( 'Missing key.', SecretsStorageUnavailable::REASON_KEY_MISSING ) ),
				'secure credential storage is unavailable',
			),
		);

		foreach ( $cases as $label => list( $model, $expected_reason ) ) {
			$panel = $model->cleanup_panel( 'gh', 'GitHub', '101', 'owner/repo', $return_url, true, true, false, '' );
			self::assertCount( 1, $panel['operations'], $label );
			self::assertSame( 'remove', $panel['operations'][0]['key'], $label );
			self::assertTrue( $panel['operations'][0]['disabled'], $label );
			self::assertStringContainsString( $expected_reason, $panel['operations'][0]['disabled_reason'], $label );
			self::assertNull( $panel['management_credential_id'], $label );
			self::assertNull( $panel['interaction_request'], $label );

			$xpath = self::dom_xpath( $this->render_cleanup_view( $panel ) );
			self::assert_xpath_count( 1, $xpath, '//button[normalize-space(.)="Remove" and @disabled and @aria-disabled="true" and contains(@aria-describedby,"repository-webhook-management-disabled-reason-remove")]', $label );
			self::assert_xpath_count( 1, $xpath, '//p[@id="repository-webhook-management-disabled-reason-remove" and not(@hidden) and not(contains(@class,"screen-reader-text"))]', $label );
			self::assertStringContainsString( $expected_reason, self::xpath_text( $xpath, '//p[@id="repository-webhook-management-disabled-reason-remove"]' ), $label );
		}

		$multi = $this->display_model(
			array(
				'cred_1' => self::credential_profile( 'cred_1', 'Contents' ),
				'cred_2' => self::credential_profile( 'cred_2', 'Webhooks' ),
			)
		)->cleanup_panel( 'gh', 'GitHub', '101', 'owner/repo', $return_url, true, true, false, '' );
		self::assertNull( $multi['management_credential_id'] );
		self::assertTrue( $multi['operations'][0]['disabled'] );
		self::assertStringContainsString( 'Multiple saved credentials exist for GitHub.', $multi['operations'][0]['disabled_reason'] );

		$denied = $this->display_model( $constant_cred )->cleanup_panel( 'gh', 'GitHub', '101', 'owner/repo', $return_url, false, true, false, '' );
		self::assertTrue( $denied['operations'][0]['disabled'] );
		self::assertNull( $denied['interaction_request'] );
	}

	public function test_cleanup_view_escapes_provider_label_and_double_encodes_repository_id(): void {
		$panel = $this->display_model( array( 'cred_1' => self::credential_profile( 'cred_1', 'Token' ) ) )
			->cleanup_panel( 'gh', 'Git<script>Hub</script>', 'repo&amp;id"x', 'owner/repo', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', true, true, false, '', 'https://github.com/owner/repo/settings/hooks' );
		$html  = $this->render_cleanup_view( $panel );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( 'Git&lt;script&gt;Hub&lt;/script&gt;', $html );
		self::assertStringContainsString( 'name="repository_id" value="repo&amp;amp;id&quot;x"', $html );
	}

	public function test_enrich_rows_enables_eligible_row_keeps_decoy_disabled_and_formats_states(): void {
		$model = $this->display_model( array( 'cred_1' => self::credential_profile( 'cred_1', 'Token' ) ), null, null, true, '2026-04-12T10:30:00Z' );
		$rows  = array(
			'eligible' => $this->webhook_row( 'disabled-hint' ),
			'decoy'    => $this->webhook_row( 'decoy-hint' ),
		);
		$proj  = array(
			'eligible' => array( 'repository_id' => '101' ),
			'decoy'    => array( 'repository_id' => '999' ),
		);

		$enriched = $model->enrich_rows( $rows, 'gh', $proj, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh' );
		self::assertFalse( $enriched['eligible']['actions']['core:webhook-management']['disabled'] );
		self::assertSame( '', $enriched['eligible']['actions']['core:webhook-management']['described_by'] );
		self::assertStringContainsString( 'repository=101', (string) $enriched['eligible']['actions']['core:webhook-management']['url'] );
		$enriched_details = array_column( $enriched['eligible']['details'], 'value', 'key' );
		self::assertArrayHasKey( 'core:webhook-last-verified', $enriched_details );
		self::assertNotSame( 'Never', $enriched_details['core:webhook-last-verified'] );
		self::assertTrue( $enriched['decoy']['actions']['core:webhook-management']['disabled'] );
		self::assertSame( 'decoy-hint', $enriched['decoy']['actions']['core:webhook-management']['described_by'] );
		self::assertSame( array(), $enriched['decoy']['details'] );

		$historical         = $model->enrich_historical_rows( $rows, 'gh', $proj );
		$historical_details = array_column( $historical['eligible']['details'], 'value', 'key' );
		self::assertArrayHasKey( 'core:webhook-last-verified', $historical_details );
		self::assertNotSame( 'Never', $historical_details['core:webhook-last-verified'] );
		self::assertSame( array(), $historical['decoy']['details'] );

		foreach ( array(
			array( 'Not in use', false, true, 'repository', null, false, false ),
			array( 'Not ready', true, false, 'repository', null, true, false ),
			array( 'Not ready', true, true, 'none', null, true, false ),
			array( 'Not ready', true, true, 'repository', null, true, true ),
			array( 'Active', true, true, 'repository', '2026-04-12T10:30:00+00:00', true, false ),
			array( 'Ready', true, true, 'repository', null, true, false ),
		) as [$expected, $branch, $site_ready, $coverage, $verified, $supported, $setup_available] ) {
			self::assertSame( $expected, WebhookDisplayModel::push_to_deploy_state( $branch, $site_ready, $coverage, $verified, $supported, $setup_available )['label'] );
		}
		self::assertStringContainsString( 'Signed delivery received; last verified on', WebhookDisplayModel::state_line( true, '2026-04-12T10:30:00+00:00' ) );
		self::assertSame( 'not-a-date', WebhookDisplayModel::format_verified_at( 'not-a-date' ) );
	}

	/** @return array<string, mixed> */
	private function webhook_row( string $described_by ): array {
		return array(
			'details' => array(),
			'actions' => array(
				'core:webhook-management' => array(
					'url'          => '',
					'disabled'     => true,
					'described_by' => $described_by,
				),
			),
		);
	}

	/** @param array<string, mixed> $model */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Caller-bound variable read by views/panel.php.
	private function render_cleanup_view( array $model ): string {
		$panel_part      = 'cleanup';
		$form_attributes = '';
		ob_start();
		require dirname( __DIR__, 4 ) . '/RAN/Admin/WebhookManagement/views/panel.php';
		return (string) ob_get_clean();
	}

	/** @param array<string, CredentialProfile> $credentials */
	private function display_model(
		array $credentials,
		?SecretsStorageUnavailable $storage_failure = null,
		?SecretsStorageProvisioningResult $provisioning_status = null,
		bool $branch_source = false,
		?string $verified_at = null
	): WebhookDisplayModel {
		$repos   = $this->package_repositories(
			array(
				$this->package_stub(
					'owner/one.php',
					'owner/repo',
					'101',
					(string) array_key_first( $credentials ),
					$branch_source ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET,
					$branch_source ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::MANUAL
				),
			)
		);
		$secrets = $this->secrets_file_stub( $credentials, array(), $storage_failure );
		$state   = self::state_store_from_rows(
			null !== $verified_at ? self::state_rows( $verified_at, 'wh_' . str_repeat( 'a', 24 ) ) : array()
		);

		return new WebhookDisplayModel(
			new WebhookReadiness(
				$repos['plugin_repo'],
				$repos['theme_repo'],
				$secrets,
				$this->createStub( Database::class ),
				static fn (): bool => true,
				static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
				$state,
				$this->provisioner_stub( $provisioning_status )
			),
			$state
		);
	}
}
