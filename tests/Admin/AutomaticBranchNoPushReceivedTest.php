<?php
/**
 * Neutral "No push received yet" projection, capability gating, and fail-closed delivery-history tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\Webhook\WebhookStateStore;

final class AutomaticBranchNoPushReceivedTest extends TestCase {

	#[Before]
	public function reset_no_push_globals(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		$this->clear_request_and_option_globals();
	}

	#[After]
	public function cleanup_no_push_globals(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
		$this->clear_request_and_option_globals();
	}

	private function clear_request_and_option_globals(): void {
		unset(
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_repository_webhook_management_test_options'],
			$GLOBALS['ran_booster_bulk_active_plugins']
		);
		$_GET  = array();
		$_POST = array();
	}

	/** @return iterable<string, array{bool, string, string, bool, bool, ?string}> */
	public static function awaiting_first_push_cases(): iterable {
		yield 'automatic branch null push' => array( true, 'branch', 'automatic', true, true, null );
		yield 'automatic branch empty push' => array( true, 'branch', 'automatic', true, true, '' );
		yield 'automatic branch recorded push' => array( false, 'branch', 'automatic', true, true, '2026-11-29 12:00:00' );
		yield 'receiver not ready' => array( false, 'branch', 'automatic', false, true, null );
		yield 'delivery history unavailable' => array( false, 'branch', 'automatic', true, false, null );
		yield 'manual branch' => array( false, 'branch', 'manual', true, true, null );
		yield 'disabled branch' => array( false, 'branch', 'disabled', true, true, null );
		yield 'automatic release asset' => array( false, 'release_asset', 'automatic', true, true, null );
	}

	#[DataProvider( 'awaiting_first_push_cases' )]
	public function test_awaiting_first_push_evaluates_source_policy_readiness_and_history(
		bool $expected,
		string $source,
		string $policy,
		bool $receiver_ready,
		bool $available,
		?string $last_push
	): void {
		self::assertSame(
			$expected,
			PackagePagePresenter::awaiting_first_push( $source, $policy, $receiver_ready, $available, $last_push )
		);
	}

	public function test_push_to_deploy_url_enforces_repository_id_availability_and_manage_options_capability(): void {
		$admin_url = 'https://example.test/wp-admin/admin.php';
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42#ran-booster-repository-webhook-heading',
			PackagePagePresenter::push_to_deploy_url( $admin_url, 'gh', 'repo-42', true )
		);
		self::assertNull( PackagePagePresenter::push_to_deploy_url( $admin_url, 'gh', '', true ) );
		self::assertNull( PackagePagePresenter::push_to_deploy_url( $admin_url, 'gh', 'repo-42', false ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( PackagePagePresenter::push_to_deploy_url( $admin_url, 'gh', 'repo-42', true ) );
	}

	public function test_package_index_projects_awaiting_first_push_only_for_eligible_automatic_branch_packages(): void {
		$packages  = array(
			$this->plugin( 'no-push/no-push.php', 'No Push Plugin', 'gh', 'repo-no-push', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH ),
			$this->plugin( 'with-push/with-push.php', 'With Push Plugin', 'gh', 'repo-with-push', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH ),
			$this->plugin( 'manual/manual.php', 'Manual Plugin', 'gh', 'repo-manual', DeploymentPolicy::MANUAL, PackageSource::BRANCH ),
			$this->plugin( 'disabled/disabled.php', 'Disabled Plugin', 'gh', 'repo-disabled', DeploymentPolicy::DISABLED, PackageSource::BRANCH ),
			$this->plugin( 'releases/releases.php', 'Releases Plugin', 'gh', 'repo-releases', DeploymentPolicy::AUTOMATIC, PackageSource::RELEASE_ASSET ),
			$this->plugin( 'unreachable/unreachable.php', 'Unreachable Plugin', 'bb', 'repo-bb', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH ),
			$this->plugin( 'missing-id/missing-id.php', 'Missing Repo ID Plugin', 'gh', '', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH ),
		);
		$projected = PackagePagePresenter::plugin()->index(
			$packages,
			array(
				array(
					'code'                => 'gh',
					'label'               => 'GitHub',
					'deploy'              => true,
					'webhooks'            => true,
					'credential_profiles' => array(),
				),
				array(
					'code'                => 'bb',
					'label'               => 'Bitbucket',
					'deploy'              => true,
					'webhooks'            => true,
					'credential_profiles' => array(),
				),
			),
			array(
				'search'    => '',
				'provider'  => '',
				'source'    => '',
				'policy'    => '',
				'attention' => '',
			),
			new DeploymentAdminPresenter(),
			array(
				'gh' => array(
					'receiver_ready' => true,
					'available'      => true,
					'deliveries'     => array( 'repo-with-push' => '2026-11-29 10:00:00' ),
				),
				'bb' => array(
					'receiver_ready' => false,
					'available'      => true,
					'deliveries'     => array(),
				),
			)
		);

		self::assertArrayHasKey( 'package_awaiting_first_push', $projected );
		self::assertSame( array( 'no-push/no-push.php', 'missing-id/missing-id.php' ), $projected['package_awaiting_first_push'] );
	}

	public function test_repository_rows_normalizer_projects_verified_push_evidence_without_redundant_flag(): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$data       = array(
			'provider'                     => array(
				'code'         => 'gh',
				'label'        => 'GitHub',
				'owner_label'  => 'Owner',
				'capabilities' => array( 'webhooks' => true ),
			),
			'provider_repositories'        => array(
				'available'    => true,
				'repositories' => array(
					array(
						'target'                        => 'owner/example',
						'repository_id'                 => 'repo-42',
						'source'                        => 'branch',
						'package_references'            => array( 'auto-branch/plugin.php' ),
						'branch_package_references'     => array( 'auto-branch/plugin.php' ),
						'has_automatic_branch_consumer' => true,
						'deployment_policies'           => array(
							'automatic' => 1,
							'manual'    => 0,
							'disabled'  => 0,
						),
						'package_summaries'             => array(),
					),
				),
			),
			'webhook_assistance_readiness' => array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => 'https://site.example/wp-json/ran-booster/v1/webhooks/gh',
				),
				'repositories' => array(
					array(
						'provider_code'         => 'gh',
						'repository_id'         => 'repo-42',
						'repository'            => 'owner/example',
						'eligible'              => true,
						'reason_codes'          => array(),
						'local_secret_coverage' => 'repository',
					),
				),
			),
			'requested_repository_id'      => 'repo-42',
			'verified_repository_pushes'   => array(),
		);

		$row = $normalizer->project_page( $data )['selected_repository_row'];
		self::assertIsArray( $row );
		self::assertArrayHasKey( 'verified_push_available', $row );
		self::assertArrayHasKey( 'verified_push_at', $row );
		self::assertTrue( $row['verified_push_available'] );
		self::assertNull( $row['verified_push_at'] );
		self::assertArrayNotHasKey( 'awaiting_first_push', $row );

		$data['verified_repository_pushes'] = array( 'repo-42' => '2026-11-29 14:30:00' );
		$delivered                          = $normalizer->project_page( $data )['selected_repository_row'];
		self::assertIsArray( $delivered );
		self::assertArrayHasKey( 'verified_push_at', $delivered );
		self::assertSame( '2026-11-29 14:30:00', $delivered['verified_push_at'] );
	}

	public function test_dashboard_uses_signed_push_deliveries_only_and_ignores_ping_only_webhook_state_store(): void {
		// Seed a ping-only verification timestamp: pings MUST NOT clear "No push received yet".
		$GLOBALS['ran_booster_repository_webhook_management_test_options'][ WebhookStateStore::OPTION_NAME ] = array(
			'gh:565105478' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-11-29T12:00:00Z',
				'last_verified_secret_id' => 'wh_0123456789abcdef01234567',
				'created_secret_id'       => 'wh_0123456789abcdef01234567',
				'created_secret_revision' => 1,
			),
		);

		$ping_only_plugin = $this->plugin( 'ping-only/plugin.php', 'Ping Only Plugin', 'gh', '565105478', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$handmade_plugin  = $this->plugin( 'handmade/plugin.php', 'Handmade Webhook Plugin', 'gh', '565105479', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$attempt_rows     = array(
			(object) array(
				'provider_repository_id' => '565105479',
				'received_at'            => '2026-11-29 13:45:00',
			),
		);
		$dashboard        = $this->build_dashboard( array( $ping_only_plugin, $handmade_plugin ), $this->attempt_db( $attempt_rows ) );

		// 1. Package list: ping-only repository still awaits first push; hand-made signed push clears it.
		$_GET = array();
		self::assertSame( array( 'ping-only/plugin.php' ), $dashboard->get_plugins()['data']['package_awaiting_first_push'] );

		// 2. Package edit: ping-only has null verified_push_at; hand-made has recorded timestamp.
		$_GET      = array( 'package' => 'ping-only/plugin.php' );
		$edit_ping = $dashboard->get_plugins()['data']['package_branch_readiness'];
		self::assertIsArray( $edit_ping );
		self::assertArrayHasKey( 'verified_push_available', $edit_ping );
		self::assertArrayHasKey( 'verified_push_at', $edit_ping );
		self::assertTrue( $edit_ping['verified_push_available'] );
		self::assertNull( $edit_ping['verified_push_at'] );

		$_GET          = array( 'package' => 'handmade/plugin.php' );
		$edit_handmade = $dashboard->get_plugins()['data']['package_branch_readiness'];
		self::assertIsArray( $edit_handmade );
		self::assertArrayHasKey( 'verified_push_at', $edit_handmade );
		self::assertSame( '2026-11-29 13:45:00', $edit_handmade['verified_push_at'] );

		// 3. Repository table rows preserve numeric string IDs and separate ping-only vs signed push.
		$_GET       = array(
			'tab'   => 'gh',
			'panel' => 'repositories',
		);
		$rows_by_id = array_column( $dashboard->get_index( 'gh' )['data']['repository_table_rows'], null, 'repository_id' );
		self::assertArrayHasKey( '565105478', $rows_by_id );
		self::assertArrayHasKey( '565105479', $rows_by_id );
		self::assertArrayNotHasKey( 'awaiting_first_push', $rows_by_id['565105478'] );
		self::assertTrue( $rows_by_id['565105478']['verified_push_available'] );
		self::assertNull( $rows_by_id['565105478']['verified_push_at'] );
		self::assertTrue( $rows_by_id['565105479']['verified_push_available'] );
		self::assertSame( '2026-11-29 13:45:00', $rows_by_id['565105479']['verified_push_at'] );

		// 4. Pruned / empty history restores awaiting state for both repositories.
		$attempt_rows = array();
		$_GET         = array();
		self::assertSame(
			array( 'ping-only/plugin.php', 'handmade/plugin.php' ),
			$dashboard->get_plugins()['data']['package_awaiting_first_push']
		);

		// 5. Provider without webhook support never reports awaiting first push.
		$no_webhook_dashboard = $this->build_dashboard( array( $ping_only_plugin ), $this->attempt_db( $attempt_rows ), false );
		$_GET                 = array();
		self::assertSame( array(), $no_webhook_dashboard->get_plugins()['data']['package_awaiting_first_push'] );
	}

	public function test_dashboard_fails_closed_when_delivery_history_read_fails(): void {
		$plugin    = $this->plugin( 'fail-closed/plugin.php', 'Fail Closed Plugin', 'gh', '565105480', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$empty     = array();
		$dashboard = $this->build_dashboard( array( $plugin ), $this->attempt_db( $empty, true ) );

		$_GET = array();
		self::assertSame( array(), $dashboard->get_plugins()['data']['package_awaiting_first_push'] );

		$_GET           = array( 'package' => 'fail-closed/plugin.php' );
		$edit_readiness = $dashboard->get_plugins()['data']['package_branch_readiness'];
		self::assertIsArray( $edit_readiness );
		self::assertArrayNotHasKey( 'verified_push_available', $edit_readiness );

		$_GET      = array(
			'tab'   => 'gh',
			'panel' => 'repositories',
		);
		$repo_rows = $dashboard->get_index( 'gh' )['data']['repository_table_rows'];
		self::assertNotEmpty( $repo_rows );
		foreach ( $repo_rows as $repo_row ) {
			self::assertArrayHasKey( 'verified_push_available', $repo_row );
			self::assertArrayHasKey( 'verified_push_at', $repo_row );
			self::assertFalse( $repo_row['verified_push_available'] );
			self::assertNull( $repo_row['verified_push_at'] );
		}
	}

	/** @param list<object> $rows */
	private function attempt_db( array &$rows, bool $fail_reads = false ): \wpdb {
		return new class( $rows, $fail_reads ) extends \wpdb {
			/** @param list<object> $attempt_rows */
			public function __construct( private array &$attempt_rows, private readonly bool $fail_reads ) {
			}

			/**
			 * @param string $query
			 * @param mixed  ...$arguments
			 */
			public function prepare( $query, ...$arguments ): string {
				unset( $arguments );

				return (string) $query;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				if ( $this->fail_reads ) {
					throw new \RuntimeException( 'Database unavailable.' );
				}

				return $this->attempt_rows;
			}
		};
	}

	private function plugin(
		string $identifier,
		string $name,
		string $provider,
		string $repository_id,
		DeploymentPolicy $policy,
		PackageSource $source
	): Plugin {
		$wp_data     = array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
			+ array(
				'Name'    => $name,
				'Network' => false,
			);
		$plugin      = '' === $repository_id
			? ( new class() extends Plugin {
				public function get_provider_repository_id(): ?string {
					return null;
				}
			} )::from_wp_array( $identifier, $wp_data )
			: Plugin::from_wp_array( $identifier, $wp_data );
		$resolved_id = '' === $repository_id ? 'placeholder-id' : $repository_id;
		$plugin->set_repository( new ManagedRepository( $provider, 'owner/' . dirname( $identifier ), $resolved_id, 'main' ) );
		$plugin->set_adoption_token( $provider . ':' . $resolved_id . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_source( $source, 1 );

		return $plugin;
	}

	/** @param list<Plugin> $managed_plugins */
	private function build_dashboard( array $managed_plugins, \wpdb $attempt_db, bool $supports_webhooks = true ): RoutingDashboard {
		$policies   = ShippedSecretPolicyCatalog::create();
		$interfaces = $supports_webhooks
			? array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, WebhookNormalizer::class )
			: array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class );
		$provider   = $this->createStubForIntersectionOfInterfaces( $interfaces );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata(
				ProviderCode::parse( 'gh' ),
				'GitHub',
				'https://github.com/',
				'Owner',
				new ProviderAdminMetadata( array(), array(), null )
			)
		);
		$provider->method( 'get_credential_policy' )->willReturn( $policies->credential_policy( ProviderCode::parse( 'gh' ) ) );
		if ( $supports_webhooks ) {
			$provider->method( 'get_webhook_policy' )->willReturn( $policies->webhook_policy( ProviderCode::parse( 'gh' ) ) );
		}
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$providers = new ProviderRegistry( array( $provider ) );

		$secrets  = $this->createStub( SecretsFile::class );
		$database = $this->createStub( Database::class );
		$keyed    = array();
		foreach ( $managed_plugins as $item ) {
			$keyed[ (string) $item->get_identifier() ] = $item;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( $managed_plugins );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $keyed );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( mixed $file ): Plugin => $keyed[ (string) $file ] ?? throw new PluginNotFound( 'Missing fixture plugin.' )
		);
		$themes = $this->createStub( ThemeRepository::class );

		$readiness = new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$database,
			static fn (): bool => true,
			static fn ( string $code ): string => 'https://site.example/wp-json/ran-booster/v1/webhooks/' . rawurlencode( $code )
		);
		$attempts  = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $database
		);
		$settings  = new ProviderSettingsPresenter(
			$providers,
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new PublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			null,
			$plugins,
			$themes,
			$readiness
		);

		return new RoutingDashboard(
			$database,
			$plugins,
			new Booster(),
			$themes,
			$settings,
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			new AdminTabRegistry( $providers ),
			new ProviderDocumentationPresenter( $providers ),
			null,
			$attempts
		);
	}
}
