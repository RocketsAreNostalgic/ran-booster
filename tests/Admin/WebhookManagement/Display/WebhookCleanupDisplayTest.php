<?php
/**
 * Fail-closed cleanup_panel() and views/panel.php rendering, escaping, and accessibility tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement\Display;

require_once __DIR__ . '/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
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
use RAN\Webhook\WebhookStateStore;

final class WebhookCleanupDisplayTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_diagnostic_policy_allowed'],
			$GLOBALS['ran_booster_test_capabilities']
		);
	}

	public function test_cleanup_panel_disables_remove_across_non_ready_storage_states_multiple_credentials_and_renders_visible_reason(): void {
		$path_not_configured = new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
		$constant_cred       = array(
			SecretsFile::CONSTANT_PROFILE => array(
				'id'     => SecretsFile::CONSTANT_PROFILE,
				'label'  => 'Constant token',
				'source' => 'constant',
			),
		);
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

			$html     = $this->render_cleanup_view( $panel );
			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );

			// Unique IDs, disabled Remove button referencing visible (non-SR-only, non-hidden) <p> reason.
			$seen_ids = array();
			$id_nodes = $xpath->query( '//*[@id]' );
			self::assertInstanceOf( \DOMNodeList::class, $id_nodes, $label );
			foreach ( $id_nodes as $node ) {
				if ( $node instanceof \DOMElement ) {
					$id = $node->getAttribute( 'id' );
					self::assertArrayNotHasKey( $id, $seen_ids, $label . ': duplicate id ' . $id );
					$seen_ids[ $id ] = true;
				}
			}
			self::assertSame( 1.0, $xpath->evaluate( 'count(//button[normalize-space(.)="Remove" and @disabled and @aria-disabled="true" and contains(@aria-describedby,"repository-webhook-management-disabled-reason-remove")])' ), $label );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="repository-webhook-management-disabled-reason-remove" and not(@hidden) and not(contains(@class,"screen-reader-text"))])' ), $label );
			self::assertStringContainsString( $expected_reason, (string) $xpath->evaluate( 'string(//p[@id="repository-webhook-management-disabled-reason-remove"])' ), $label );
		}

		// Multiple saved credentials, missing capability, and file_mods_disabled also disable cleanup Remove.
		$multi = $this->display_model(
			array(
				'cred_1' => array(
					'id'     => 'cred_1',
					'label'  => 'Contents',
					'source' => 'file',
				),
				'cred_2' => array(
					'id'     => 'cred_2',
					'label'  => 'Webhooks',
					'source' => 'file',
				),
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
		$panel = $this->display_model(
			array(
				'cred_1' => array(
					'id'     => 'cred_1',
					'label'  => 'Token',
					'source' => 'file',
				),
			)
		)->cleanup_panel( 'gh', 'Git<script>Hub</script>', 'repo&amp;id"x', 'owner/repo', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', true, true, false, '', 'https://github.com/owner/repo/settings/hooks' );
		$html  = $this->render_cleanup_view( $panel );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( 'Git&lt;script&gt;Hub&lt;/script&gt;', $html );
		self::assertStringContainsString( 'name="repository_id" value="repo&amp;amp;id&quot;x"', $html );
	}

	public function test_enrich_rows_enables_eligible_row_keeps_decoy_disabled_and_formats_states(): void {
		$model = $this->display_model(
			array(
				'cred_1' => array(
					'id'     => 'cred_1',
					'label'  => 'Token',
					'source' => 'file',
				),
			),
			null,
			null,
			true,
			'2026-04-12T10:30:00Z'
		);
		$rows  = array(
			'eligible' => array(
				'details' => array(),
				'actions' => array(
					'core:webhook-management' => array(
						'url'          => '',
						'disabled'     => true,
						'described_by' => 'disabled-hint',
					),
				),
			),
			'decoy'    => array(
				'details' => array(),
				'actions' => array(
					'core:webhook-management' => array(
						'url'          => '',
						'disabled'     => true,
						'described_by' => 'decoy-hint',
					),
				),
			),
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

		self::assertSame( 'Not in use', WebhookDisplayModel::push_to_deploy_state( false, true, 'repository', null, false )['label'] );
		self::assertSame( 'Not ready', WebhookDisplayModel::push_to_deploy_state( true, false, 'repository', null, true )['label'] );
		self::assertSame( 'Not ready', WebhookDisplayModel::push_to_deploy_state( true, true, 'none', null, true )['label'] );
		self::assertSame( 'Not ready', WebhookDisplayModel::push_to_deploy_state( true, true, 'repository', null, true, true )['label'] );
		self::assertSame( 'Active', WebhookDisplayModel::push_to_deploy_state( true, true, 'repository', '2026-04-12T10:30:00+00:00', true )['label'] );
		self::assertSame( 'Ready', WebhookDisplayModel::push_to_deploy_state( true, true, 'repository', null, true )['label'] );
		self::assertStringContainsString( 'Signed delivery received; last verified on', WebhookDisplayModel::state_line( true, '2026-04-12T10:30:00+00:00' ) );
		self::assertSame( 'not-a-date', WebhookDisplayModel::format_verified_at( 'not-a-date' ) );
	}

	/** @param array<string, mixed> $model */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Caller-bound variable read by views/panel.php.
	private function render_cleanup_view( array $model ): string {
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

	/** @param array<string, array<string, mixed>> $credentials */
	private function display_model(
		array $credentials,
		?SecretsStorageUnavailable $storage_failure = null,
		?SecretsStorageProvisioningResult $provisioning_status = null,
		bool $branch_source = false,
		?string $verified_at = null
	): WebhookDisplayModel {
		$pkg = $this->createStub( Package::class );
		$pkg->method( 'get_identifier' )->willReturn( 'owner/one.php' );
		$pkg->method( 'get_provider_code' )->willReturn( 'gh' );
		$pkg->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', '101', 'main', true, array_key_first( $credentials ) ) );
		$pkg->method( 'get_provider_repository_id' )->willReturn( '101' );
		$pkg->method( 'get_source' )->willReturn( $branch_source ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET );
		$pkg->method( 'get_deployment_policy' )->willReturn( $branch_source ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::MANUAL );
		$pkg->method( 'get_credential_id' )->willReturn( (string) array_key_first( $credentials ) );

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $pkg ) );
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$secrets = new class( $credentials, $storage_failure ) extends SecretsFile {
			/** @param array<string, array<string, mixed>> $credentials */
			public function __construct( private readonly array $credentials, private readonly ?SecretsStorageUnavailable $storage_failure ) {
				parent::__construct( '/unused/display-secrets.php', array() );
			}
			public function assert_managed_storage_ready(): void {
				if ( null !== $this->storage_failure ) {
					throw $this->storage_failure;
				}
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixed test double.
			public function credential_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				$out = array();
				foreach ( $this->credentials as $id => $entry ) {
					$out[ $id ] = array(
						'id'            => (string) $entry['id'],
						'provider'      => 'gh',
						'label'         => (string) $entry['label'],
						'kind'          => 'fine_grained',
						'configuration' => array(),
						'source'        => 'file' === ( $entry['source'] ?? '' ) ? 'file' : 'constant',
						'immutable'     => 'constant' === ( $entry['source'] ?? '' ),
						'configured'    => true,
						'self_destruct' => false,
						'destroy_on'    => null,
					);
				}
				return $out;
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixed test double.
			public function webhook_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				return array();
			}
		};
		$stored  = array();
		$exists  = false;
		$state   = new WebhookStateStore(
			static function ( string $o, mixed $e, mixed $r, bool $a ) use ( &$stored, &$exists ): bool {
				unset( $o, $e, $a );
				$stored = is_array( $r ) ? $r : array();
				$exists = true;
				return true;
			},
			static function () use ( &$stored, &$exists ): array {
				return array(
					'exists' => $exists,
					'value'  => $stored,
				);
			}
		);
		if ( null !== $verified_at ) {
			$state->record_verified( 'gh', '101', $verified_at, 'wh_' . str_repeat( 'a', 24 ) );
		}
		$prov = null !== $provisioning_status
			? new class( $provisioning_status ) extends SecretsStorageProvisioner {
				public function __construct( private readonly SecretsStorageProvisioningResult $fixed ) {
					parent::__construct();
				}
				public function status(): SecretsStorageProvisioningResult {
					return $this->fixed;
				}
			}
			: null;

		return new WebhookDisplayModel(
			new WebhookReadiness( $plugin_repo, $theme_repo, $secrets, $this->createStub( Database::class ), static fn (): bool => true, static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', $state, $prov ),
			$state
		);
	}
}
