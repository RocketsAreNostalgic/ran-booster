<?php
/**
 * Dashboard native package hooks, advanced source views, release extension arguments, and retained readiness tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\AdminPackageProjection;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\{AdoptionIdentity, ManagedRepository, Package, PackageSource, Plugin};
use RAN\RepositoryProvider\{ProviderCode, ProviderCredentialPolicySupplier, ProviderMetadata, ProviderRegistry, RepositoryProvider, WebhookNormalizer};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{PluginNotFound, PluginRepository, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RuntimeException;

final class DashboardPackageHooksTest extends DashboardIndexRoutingTestCase {

	public function test_native_package_hooks_receive_bounded_projections_and_degrade_on_failure(): void {
		$settings_reads   = array();
		$management_reads = array();
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][]          = static function ( AdminPackageProjection $package, string $settings_url ) use ( &$settings_reads ): void {
			$settings_reads[] = array( $package->identifier(), $settings_url );
			echo '<section>Release settings</section>';
		};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][]    = static function ( array $rows, string $surface, array $packages ) use ( &$management_reads ): array {
			$management_reads[]         = array( $surface, array_keys( $packages ) );
			$rows['plugin/example.php'] = array_combine( array( 'badges', 'status' ), array( array( array_combine( array( 'label', 'tone' ), array( 'Release', 'ok' ) ) ), 'Latest release: 1.1.0.' ) );
			return $rows;
		};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'][] = static function ( array $actions, string $surface, AdminPackageProjection $package ): array {
			self::assertSame( 'plugin', $surface );
			return array_replace( $actions, array( 'fixture:manage' => array_combine( array( 'label', 'type', 'url' ), array( 'Manage releases', 'link', $package->settings_url() ) ) ) );
		};
		$package = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );

		$_GET  = array( 'package' => 'plugin/example.php' );
		$edit  = $dashboard->get_plugins()['data'];
		$_GET  = array();
		$index = $dashboard->get_plugins()['data'];
		$url   = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php';
		self::assertSame( array( array( 'plugin/example.php', $url ) ), array( array( $settings_reads[0][0], $this->canonical_query_url( $settings_reads[0][1] ) ) ) );
		self::assertSame( array( array( 'plugin', array( 'plugin/example.php' ) ) ), $management_reads );
		self::assertSame( array( '<section>Release settings</section>' ), $edit['package_extension_panels'] );
		self::assertNull( $edit['repository_branch_check_outcome'] );
		self::assertSame( 'Latest release: 1.1.0.', $index['package_extension_rows']['plugin/example.php']['status'] );
		self::assertSame( $url, $this->canonical_query_url( $index['package_extension_actions']['plugin/example.php']['fixture:manage']['url'] ) );

		// Whitespace-only add-on settings panels are ignored rather than emitting blank cards.
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'] = array(
			static function (): void {
				echo "   \n\t  ";
			},
		);
		$_GET              = array( 'package' => 'plugin/example.php' );
		$whitespace_panels = $dashboard->get_plugins()['data']['package_extension_panels'];
		self::assertSame( array(), $whitespace_panels );

		// Failing hooks degrade cleanly without breaking Core pages.
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections']       = array(
			static function (): void {
				throw new RuntimeException( 'Settings unavailable.' );
			},
		);
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] = array(
			static function (): array {
				throw new RuntimeException( 'Management unavailable.' );
			},
		);
		$_GET           = array( 'package' => 'plugin/example.php' );
		$failing_panels = $dashboard->get_plugins()['data']['package_extension_panels'];
		self::assertSame( array(), $failing_panels );
		$_GET         = array();
		$failing_rows = $dashboard->get_plugins()['data']['package_extension_rows'];
		self::assertSame( array(), $failing_rows );
	}

	public function test_advanced_source_views_summary_projection_and_release_extension_arguments(): void {
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_advanced_source_sections'][] = static function (): void {
			echo '<section>Advanced source settings</section>';
		};
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$id      = 'plugin' === $type ? 'plugin/example.php' : 'example-theme';
			$package = $this->managed_package( $id, 'Example Package', 'repo', subdirectory: 'packages/example' );
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			$dash = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );

			// Closed by default; either source_view alone or ran_booster_open_advanced=1 opens Advanced source settings.
			$_GET         = array( 'package' => $id );
			$default_open = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertFalse( $default_open['package_source']['advanced_open'], $type );

			$_GET       = array(
				'package'     => $id,
				'source_view' => 'branch',
			);
			$source_arg = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertTrue( $source_arg['package_source']['advanced_open'], $type );

			$_GET = array(
				'package'                   => $id,
				'ran_booster_open_advanced' => '1',
			);
			$data = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertTrue( $data['package_source']['advanced_open'], $type );
			self::assertSame( array( '<section>Advanced source settings</section>' ), $data['package_source']['advanced_sections'], $type );
			self::assertArrayNotHasKey( 'sections', $data['package_source'], $type );
			self::assertSame(
				array(
					'heading' => 'Branch',
					'badges'  => array( array( 'label' => 'packages/example' ) ),
					'status'  => 'Active',
				),
				$data['package_source']['advanced_summary_projection']
			);
			self::assertSame( 'Releases', $data['package_source']['choices']['release_asset']['heading'] );

			// Saved release source stays unavailable without add-on.
			$rel_pkg = $this->managed_package( $id, 'Release', 'repo', PackageSource::RELEASE_ASSET );
			$p_rel   = $this->createStub( PluginRepository::class );
			$t_rel   = $this->createStub( ThemeRepository::class );
			$p_rel->method( 'booster_plugin_from_file' )->willReturn( $rel_pkg );
			$t_rel->method( 'booster_theme_from_stylesheet' )->willReturn( $rel_pkg );
			$_GET     = array(
				'package'     => $id,
				'source_view' => 'branch',
			);
			$rel_data = 'plugin' === $type ? $this->dashboard( $this->throwing_secrets(), plugins: $p_rel, themes: $t_rel )->get_plugins()['data'] : $this->dashboard( $this->throwing_secrets(), plugins: $p_rel, themes: $t_rel )->get_themes()['data'];
			self::assertSame( array( 'release_asset', 'release_asset', true ), array( $rel_data['package_source']['current'], $rel_data['package_source']['selected'], $rel_data['package_source']['unavailable'] ) );
		}

		// Release deployment hooks receive exact outer create/edit/index arguments.
		$calls = array_fill_keys( array( 'source', 'section', 'summary', 'row', 'action' ), array() );
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_source_choices']          = array(
			static function ( array $choices, string $mode, string $type, ?AdminPackageProjection $pkg, string $url ) use ( &$calls ): array {
				$calls['source'][]                    = array( $mode, $type, $pkg?->identifier(), $url );
				$choices['release_asset']['disabled'] = false;
				$choices['release_asset']['hydrated'] = true;
				$choices['release_asset']['url']      = add_query_arg( 'source_view', 'release_asset', $url );
				return $choices;
			},
		);
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_advanced_source_sections']        = array(
			static function ( string $mode, string $type, string $selected, ?AdminPackageProjection $pkg, string $url ) use ( &$calls ): void {
				$calls['section'][] = array( $mode, $type, $selected, $pkg?->identifier(), $url );
				echo '<section>Release source</section>';
			},
		);
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_advanced_source_summary'] = array(
			static function ( string $summary, string $mode, string $type, string $selected, ?AdminPackageProjection $pkg ) use ( &$calls ): string {
				$calls['summary'][] = array( $summary, $mode, $type, $selected, $pkg?->identifier() );
				return 'Published release fixture';
			},
		);
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows']         = array(
			static function ( array $rows, string $type, array $pkgs ) use ( &$calls ): array {
				$calls['row'][] = array( array_keys( $rows ), $type, array_keys( $pkgs ) );
				return $rows;
			},
		);
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions']      = array(
			static function ( array $actions, string $type, AdminPackageProjection $pkg ) use ( &$calls ): array {
				$calls['action'][] = array( $actions, $type, $pkg->identifier(), $pkg->settings_url() );
				return $actions;
			},
		);

		$pkg     = $this->managed_package( 'plugin/example.php', 'Example', 'repo', PackageSource::RELEASE_ASSET );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $pkg );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $pkg ) );
		$dash = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, database: new ReadyDashboardDatabase() );

		$_GET   = array( 'source_view' => 'release_asset' );
		$create = $dash->get_plugins_create()['data'];
		$_GET   = array(
			'package'     => 'plugin/example.php',
			'source_view' => 'release_asset',
		);
		$edit   = $dash->get_plugins()['data'];
		$_GET   = array();
		$index  = $dash->get_plugins()['data'];

		$create_url = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';
		$edit_url   = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php';
		self::assertSame( array( array( 'create', 'plugin', null, $create_url ), array( 'edit', 'plugin', 'plugin/example.php', $edit_url ) ), array( $calls['source'][0], array( $calls['source'][1][0], $calls['source'][1][1], $calls['source'][1][2], $this->canonical_query_url( $calls['source'][1][3] ) ) ) );
		self::assertSame( array( array( 'create', 'plugin', 'branch', null, $create_url ), array( 'edit', 'plugin', 'release_asset', 'plugin/example.php', $edit_url ) ), array( $calls['section'][0], array( $calls['section'][1][0], $calls['section'][1][1], $calls['section'][1][2], $calls['section'][1][3], $this->canonical_query_url( $calls['section'][1][4] ) ) ) );
		self::assertSame(
			array(
				array( 'Branch · repository default', 'create', 'plugin', 'branch', null ),
				array( 'Releases', 'edit', 'plugin', 'release_asset', 'plugin/example.php' ),
			),
			$calls['summary']
		);
		self::assertSame( array( 'branch', 'release_asset', 'Published release fixture' ), array( $create['package_source']['selected'], $edit['package_source']['selected'], $edit['package_source']['advanced_summary'] ) );
		self::assertSame( array( array( array( 'plugin/example.php' ), 'plugin', array( 'plugin/example.php' ) ) ), $calls['row'] );
		self::assertSame( $edit_url, $this->canonical_query_url( $calls['action'][0][3] ) );
		self::assertArrayHasKey( 'plugin/example.php', $index['package_extension_rows'] );
	}

	/** @return list<array{bool}> */
	public static function sidecar_availability_provider(): array {
		return array( array( false ), array( true ) );
	}

	#[DataProvider( 'sidecar_availability_provider' )]
	public function test_release_package_retains_branch_readiness_without_provider_operations( bool $secrets_unavailable ): void {
		$fields  = array_fill_keys( array( 'Name', 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array( 'Network' => false );
		$package = Plugin::from_wp_array( 'release/release.php', array_replace( $fields, array( 'Name' => 'Release' ) ) );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/repository', '101', 'main', false ) );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_adoption_token( AdoptionIdentity::create( 'gh', '101' ) );
		$plugins  = new class( $package ) extends PluginRepository {
			public int $inventory_reads = 0;
			public function __construct( private Plugin $package ) {}
			public function booster_plugin_from_file( mixed $file ): Plugin {
				return 'release/release.php' === $file ? $this->package : throw PluginNotFound::for_identifier(); }
			/** @return list<Package> */
			public function all_booster_plugins(): array {
				return array( $this->package ); }
			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array(); }
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Retains contract.
			public function all_deployment_plugins( ?PackageSource $source = null ): array {
				++$this->inventory_reads;
				return array( 'release/release.php' => $this->package );
			}
		};
		$themes   = new class() extends ThemeRepository {
			public int $inventory_reads = 0;
			public function __construct() {}
			public function all_booster_themes(): array {
				return array(); }
			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array(); }
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Retains contract.
			public function all_deployment_themes( ?PackageSource $source = null ): array {
				++$this->inventory_reads;
				return array();
			}
		};
		$secrets  = new class( $secrets_unavailable ) extends SecretsFile {
			public function __construct( private bool $unavailable ) {
				parent::__construct( '/unused/test-secrets.php', array() );
			}
			public function assert_managed_storage_ready(): void {}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Retains contract.
			public function webhook_profiles( ProviderCode|string $provider ): array {
				if ( $this->unavailable ) {
					throw new RuntimeException( 'Controlled sidecar failure.' );
				}
				return array( 'webhook-profile' => array_combine( array( 'scope', 'target', 'authority_id', 'configured' ), array( 'repository', 'owner/repository', '101', true ) ) );
			}
		};
		$provider = $this->createMockForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, WebhookNormalizer::class ) );
		$policies = ShippedSecretPolicyCatalog::create();
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ) );
		$provider->method( 'get_credential_policy' )->willReturn( $policies->credential_policy( ProviderCode::parse( 'gh' ) ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $policies->webhook_policy( ProviderCode::parse( 'gh' ) ) );
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$provider->expects( self::never() )->method( 'prepare_archive' );
		self::assertInstanceOf( RepositoryProvider::class, $provider );

		$_GET      = array_combine( array( 'package', 'source_view' ), array( 'release/release.php', 'branch' ) );
		$readiness = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, database: new ReadyDashboardDatabase(), providers: new ProviderRegistry( array( $provider ) ), webhook_assistance: new WebhookReadiness( $plugins, $themes, $secrets, new ReadyDashboardDatabase(), static fn (): bool => true ) )->get_plugins()['data']['package_branch_readiness'];
		self::assertTrue( $readiness['retained'] ?? false );
		self::assertSame( $secrets_unavailable ? 'blocked' : 'ready', $readiness['site']['status'] );
		self::assertSame( '101', $readiness['repository']['repository_id'] );
		self::assertSame( $secrets_unavailable ? 'unknown' : 'repository', $readiness['repository']['local_secret_coverage'] );
		self::assertSame( array( 1, 1 ), array( $plugins->inventory_reads, $themes->inventory_reads ) );
	}
}
