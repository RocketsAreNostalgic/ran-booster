<?php
/**
 * Dashboard native package/release hooks, advanced source views, retained readiness, and package recovery routing tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Package;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

final class DashboardPackageHooksAndRecoveryTest extends DashboardIndexRoutingTestCase {

	public function test_native_package_hooks_receive_bounded_projections_for_settings_rows_and_actions(): void {
		$settings_reads   = array();
		$management_reads = array();
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][]          =
			static function ( \RAN\Admin\AdminPackageProjection $package, string $settings_url ) use ( &$settings_reads ): void {
				$settings_reads[] = array( $package->identifier(), $settings_url );
				echo '<section>Release settings</section>';
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][]    =
			static function ( array $rows, string $surface, array $packages ) use ( &$management_reads ): array {
				$management_reads[] = array( $surface, array_keys( $packages ) );

				$rows['plugin/example.php'] = array(
					'badges' => array(
						array(
							'label' => 'Release',
							'tone'  => 'ok',
						),
					),
					'status' => 'Latest release: 1.1.0.',
				);

				return $rows;
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'][] =
			static function ( array $actions, string $surface, \RAN\Admin\AdminPackageProjection $package ): array {
				self::assertSame( 'plugin', $surface );

				return $actions + array(
					'fixture:manage' => array(
						'label' => 'Manage releases',
						'type'  => 'link',
						'url'   => $package->settings_url(),
					),
				);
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

		$settings_reads[0][1] = $this->canonical_query_url( $settings_reads[0][1] );
		self::assertSame(
			array(
				array(
					'plugin/example.php',
					'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
				),
			),
			$settings_reads
		);
		self::assertSame( array( array( 'plugin', array( 'plugin/example.php' ) ) ), $management_reads );
		self::assertSame( array( '<section>Release settings</section>' ), $edit['package_extension_panels'] );
		self::assertNull( $edit['repository_branch_check_outcome'] );
		self::assertArrayNotHasKey( 'repositoryBranchCheckNonce', $edit );
		self::assertSame( 'Latest release: 1.1.0.', $index['package_extension_rows']['plugin/example.php']['status'] );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$this->canonical_query_url( $index['package_extension_actions']['plugin/example.php']['fixture:manage']['url'] )
		);
	}

	public function test_failing_native_package_hooks_do_not_break_core_package_pages(): void {
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][]       =
			static function (): void {
				throw new RuntimeException( 'Settings unavailable.' );
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][] =
			static function (): array {
				throw new RuntimeException( 'Management unavailable.' );
			};
		$package = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );

		$_GET = array( 'package' => 'plugin/example.php' );
		self::assertSame( array(), $dashboard->get_plugins()['data']['package_extension_panels'] );
		$_GET = array();
		self::assertSame( array(), $dashboard->get_plugins()['data']['package_extension_rows'] );
	}

	public function test_explicit_package_source_view_uses_only_shared_advanced_sections_for_plugins_and_themes(): void {
		$_GET['source_view'] = 'branch';
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_advanced_source_sections'][] =
			static function (): void {
				echo '<section>Advanced source settings</section>';
			};
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier = 'plugin' === $type ? 'plugin/example.php' : 'example-theme';
			$package    = $this->managed_package( $identifier, 'Example Package', 'repository-id' );
			$plugins    = $this->createStub( PluginRepository::class );
			$themes     = $this->createStub( ThemeRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
			$_GET      = array(
				'package'     => $identifier,
				'source_view' => 'branch',
			);
			$data      = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

			self::assertTrue( $data['package_source']['advanced_open'], $type );
			self::assertSame( array( '<section>Advanced source settings</section>' ), $data['package_source']['advanced_sections'], $type );
			self::assertArrayNotHasKey( 'sections', $data['package_source'], $type );
		}
	}

	public function test_explicit_advanced_open_flag_opens_the_selected_source_view(): void {
		$package = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );
		$_GET      = array(
			'package'                   => 'plugin/example.php',
			'source_view'               => 'branch',
			'ran_booster_open_advanced' => '1',
		);

		$data = $dashboard->get_plugins()['data'];

		self::assertTrue( $data['package_source']['advanced_open'] );
		self::assertSame( 'branch', $data['package_source']['selected'] );
	}

	public function test_advanced_source_summary_projection_includes_the_saved_branch_subdirectory(): void {
		$package = $this->managed_package(
			'plugin/example.php',
			'Example Plugin',
			'plugin-repository-id',
			subdirectory: 'packages/example'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );
		$_GET      = array( 'package' => 'plugin/example.php' );

		$data = $dashboard->get_plugins()['data'];

		self::assertSame(
			array(
				'heading' => 'Branch',
				'badges'  => array(
					array(
						'label' => 'packages/example',
					),
				),
				'status'  => 'Active',
			),
			$data['package_source']['advanced_summary_projection']
		);
		self::assertSame( 'Releases', $data['package_source']['choices']['release_asset']['heading'] );
	}

	public function test_release_deployment_hooks_receive_exact_outer_create_edit_and_index_arguments(): void {
		$source_calls  = array();
		$section_calls = array();
		$summary_calls = array();
		$row_calls     = array();
		$action_calls  = array();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_source_choices'][]          =
			static function ( array $choices, string $mode, string $type, ?\RAN\Admin\AdminPackageProjection $package, string $page_url ) use ( &$source_calls ): array {
				$source_calls[]                       = array( $mode, $type, $package?->identifier(), $page_url );
				$choices['release_asset']['disabled'] = false;
				$choices['release_asset']['hydrated'] = true;
				$choices['release_asset']['url']      = add_query_arg( 'source_view', 'release_asset', $page_url );

				return $choices;
			};
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_advanced_source_sections'][]        =
			static function ( string $mode, string $type, string $selected, ?\RAN\Admin\AdminPackageProjection $package, string $page_url ) use ( &$section_calls ): void {
				$section_calls[] = array( $mode, $type, $selected, $package?->identifier(), $page_url );
				echo '<section>Release deployment source</section>';
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_advanced_source_summary'][] =
			static function ( string $summary, string $mode, string $type, string $selected, ?\RAN\Admin\AdminPackageProjection $package ) use ( &$summary_calls ): string {
				$summary_calls[] = array( $summary, $mode, $type, $selected, $package?->identifier() );

				return 'Published release fixture';
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][]         =
			static function ( array $rows, string $type, array $packages ) use ( &$row_calls ): array {
				$row_calls[] = array( array_keys( $rows ), $type, array_keys( $packages ) );

				return $rows;
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'][]      =
			static function ( array $actions, string $type, \RAN\Admin\AdminPackageProjection $package ) use ( &$action_calls ): array {
				$action_calls[] = array( $actions, $type, $package->identifier(), $package->settings_url() );

				return $actions;
			};

		$package = $this->managed_package(
			'plugin/example.php',
			'Example Plugin',
			'plugin-repository-id',
			\RAN\PackageSource::RELEASE_ASSET
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			database: new ReadyDashboardDatabase()
		);

		$_GET   = array( 'source_view' => 'release_asset' );
		$create = $dashboard->get_plugins_create()['data'];
		$_GET   = array(
			'package'     => 'plugin/example.php',
			'source_view' => 'release_asset',
		);
		$edit   = $dashboard->get_plugins()['data'];
		$_GET   = array();
		$index  = $dashboard->get_plugins()['data'];

		$create_url          = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';
		$edit_url            = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php';
		$source_calls[1][3]  = $this->canonical_query_url( $source_calls[1][3] );
		$section_calls[1][4] = $this->canonical_query_url( $section_calls[1][4] );
		$action_calls[0][3]  = $this->canonical_query_url( $action_calls[0][3] );
		self::assertSame(
			array(
				array( 'create', 'plugin', null, $create_url ),
				array( 'edit', 'plugin', 'plugin/example.php', $edit_url ),
			),
			$source_calls
		);
		self::assertSame(
			array(
				array( 'create', 'plugin', 'branch', null, $create_url ),
				array( 'edit', 'plugin', 'release_asset', 'plugin/example.php', $edit_url ),
			),
			$section_calls
		);
		self::assertSame( array( 'create', 'edit' ), array_column( $summary_calls, 1 ) );
		self::assertSame( array( 'branch', 'release_asset' ), array_column( $summary_calls, 3 ) );
		self::assertSame( array( array( array( 'plugin/example.php' ), 'plugin', array( 'plugin/example.php' ) ) ), $row_calls );
		self::assertSame( array( array( array(), 'plugin', 'plugin/example.php', $edit_url ) ), $action_calls );
		self::assertSame( 'branch', $create['package_source']['selected'] );
		self::assertSame( 'release_asset', $edit['package_source']['selected'] );
		self::assertSame( 'Published release fixture', $edit['package_source']['advanced_summary'] );
		self::assertArrayHasKey( 'plugin/example.php', $index['package_extension_rows'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_saved_release_source_remains_unavailable_without_its_add_on_for_both_package_types( string $type ): void {
		$identifier = 'plugin' === $type ? 'release/release.php' : 'release-theme';
		$package    = $this->managed_package(
			$identifier,
			'Release Package',
			'release-repository',
			\RAN\PackageSource::RELEASE_ASSET
		);
		$plugins    = $this->createStub( PluginRepository::class );
		$themes     = $this->createStub( ThemeRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$_GET      = array(
			'package'     => $identifier,
			'source_view' => 'branch',
		);

		$data = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

		self::assertSame( 'release_asset', $data['package_source']['current'] );
		self::assertSame( 'release_asset', $data['package_source']['selected'] );
		self::assertTrue( $data['package_source']['unavailable'] );
	}

	/** @return list<array{bool}> */
	public static function retained_readiness_sidecar_provider(): array {
		return array( array( false ), array( true ) );
	}

	#[DataProvider( 'retained_readiness_sidecar_provider' )]
	public function test_release_package_retains_current_branch_readiness_without_provider_operations( bool $secrets_unavailable ): void {
		$package  = $this->managed_package(
			'release/release.php',
			'Release Package',
			'101',
			\RAN\PackageSource::RELEASE_ASSET,
			'gh',
			\RAN\Deployment\DeploymentPolicy::MANUAL,
			'owner/repository'
		);
		$plugins  = new class( $package ) extends PluginRepository {
			public int $inventory_reads = 0;

			public function __construct( private Package $package ) {
			}

			/** @return Package */
			public function booster_plugin_from_file( mixed $file ): Package {
				if ( 'release/release.php' === $file ) {
					return $this->package;
				}

				throw \RAN\Storage\PluginNotFound::for_identifier();
			}

			/** @return list<Package> */
			public function all_booster_plugins(): array {
				return array( $this->package );
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
			public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
				++$this->inventory_reads;
				return array( 'release/release.php' => $this->package );
			}
		};
		$themes   = new class() extends ThemeRepository {
			public int $inventory_reads = 0;

			public function __construct() {
			}

			public function all_booster_themes(): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_themes retains the production method contract; these inputs do not affect this controlled result.
			public function all_deployment_themes( ?\RAN\PackageSource $source = null ): array {
				++$this->inventory_reads;
				return array();
			}
		};
		$secrets  = new class( $secrets_unavailable ) extends SecretsFile {
			public function __construct( private bool $unavailable ) {
				parent::__construct( '/unused/test-secrets.php', array() );
			}

			public function assert_managed_storage_ready(): void {
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_profiles retains the production method contract; these inputs do not affect this controlled result.
			public function webhook_profiles( ProviderCode|string $provider ): array {
				if ( $this->unavailable ) {
					throw new RuntimeException( 'Controlled sidecar failure.' );
				}
				return array(
					'webhook-profile' => array(
						'scope'        => 'repository',
						'target'       => 'owner/repository',
						'authority_id' => '101',
						'configured'   => true,
					),
				);
			}
		};
		$provider = $this->createMockForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				ProviderCredentialPolicySupplier::class,
				\RAN\RepositoryProvider\WebhookNormalizer::class,
			)
		);
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ) );
		$policies = ShippedSecretPolicyCatalog::create();
		$provider->method( 'get_credential_policy' )->willReturn( $policies->credential_policy( ProviderCode::parse( 'gh' ) ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $policies->webhook_policy( ProviderCode::parse( 'gh' ) ) );
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$provider->expects( self::never() )->method( 'prepare_archive' );
		self::assertInstanceOf( \RAN\RepositoryProvider\WebhookNormalizer::class, $provider );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$evaluator = new WebhookReadiness( $plugins, $themes, $secrets, new ReadyDashboardDatabase(), static fn (): bool => true );
		$dashboard = $this->dashboard(
			$secrets,
			plugins: $plugins,
			themes: $themes,
			database: new ReadyDashboardDatabase(),
			providers: new ProviderRegistry( array( $provider ) ),
			webhook_assistance: $evaluator
		);
		$_GET      = array(
			'package'     => 'release/release.php',
			'source_view' => 'branch',
		);

		$readiness = $dashboard->get_plugins()['data']['package_branch_readiness'];

		self::assertIsArray( $readiness );
		self::assertArrayHasKey( 'retained', $readiness );
		self::assertTrue( $readiness['retained'] );
		self::assertSame( $secrets_unavailable ? 'blocked' : 'ready', $readiness['site']['status'] );
		self::assertSame( '101', $readiness['repository']['repository_id'] );
		self::assertSame( $secrets_unavailable ? 'unknown' : 'repository', $readiness['repository']['local_secret_coverage'] );
		self::assertSame( 1, $plugins->inventory_reads, 'The receiver projection is the only inventory reader needed by this package page.' );
		self::assertSame( 1, $themes->inventory_reads );
	}

	/** @return list<array{string, bool}> */
	public static function package_storage_read_provider(): array {
		return array(
			array( 'plugin', false ),
			array( 'plugin', true ),
			array( 'theme', false ),
			array( 'theme', true ),
		);
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unidentified_recovery_url_never_reads_inventory_or_offers_unrelated_targets( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$_GET    = array( 'recovery' => '1' );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/recovery', $result['view'] );
		self::assertSame( 'unknown', $result['data']['recovery_state'] );
		self::assertSame( '', $result['data']['recovery_identifier'] );
		self::assertNull( $result['data']['recovery_confirmation'] );
		self::assertArrayNotHasKey( 'recovery_targets', $result['data'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_healthy_direct_recovery_target_returns_to_normal_settings_without_removal_confirmation( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = array(
			'recovery'        => '1',
			'recovery_target' => $identifier,
		);
		$package    = $this->managed_package( $identifier, 'Healthy package', 'repository-id' );
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$gateway = $this->createStub( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->willReturn( array( $identifier => 'Healthy package' ) );
		$removals  = new PackageRemovalService( $plugins, $themes, $gateway, null, $this->createStub( WordPressUpdaterLock::class ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: $removals );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/recovery', $result['view'] );
		self::assertSame( 'healthy', $result['data']['recovery_state'] );
		self::assertSame( $identifier, $result['data']['recovery_identifier'] );
		self::assertNull( $result['data']['recovery_confirmation'] );
		self::assertSame( array(), $dashboard->messages );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_missing_provider_keeps_the_ordinary_package_settings_and_its_saved_identity( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = array( 'package' => $identifier );
		$package    = $this->managed_package( $identifier, 'Provider-dependent package', 'saved-provider-id', provider: 'temporarily-offline' );
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, providers: new ProviderRegistry( array() ) );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/edit', $result['view'] );
		self::assertSame( $package, $result['data']['package'] );
		self::assertFalse( $result['data']['package_working_copy'] );
		self::assertSame( 'temporarily-offline', $result['data']['package_provider_settings']['default_provider'] );
		self::assertFalse( $result['data']['package_provider_settings']['providers'][0]['available'] );
		self::assertSame( array(), $dashboard->messages );
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_invalid_storage_retains_known_detail_identity_but_never_guesses_an_inventory_target( string $type, bool $detail ): void {
		if ( $detail ) {
			$_GET['package'] = 'upstream-provider-canary';
		}
		$dashboard = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: new FailingDashboardPluginRepository(),
			themes: new FailingDashboardThemeRepository()
		);
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( $detail ? 'packages/recovery' : 'packages/index', $result['view'] );
		if ( $detail ) {
			self::assertSame( 'upstream-provider-canary', $result['data']['recovery_identifier'] );
			self::assertSame( 'blocked', $result['data']['recovery_state'] );
			self::assertNull( $result['data']['recovery_confirmation'] );
		} else {
			self::assertSame( array(), $result['data']['packages'] );
			self::assertTrue( $result['data']['package_list_unavailable'] );
			self::assertFalse( $result['data']['management_removal_help'] ?? false );
		}
		if ( ! $detail ) {
			self::assertNotEmpty( $dashboard->messages );
			self::assertSame( 'error', $dashboard->messages[0]['type'] );
			self::assertStringNotContainsString( 'upstream-provider-canary', $dashboard->messages[0]['message'] );
		}
	}

	/** @return list<array{string, bool, bool}> */
	public static function package_recovery_review_provider(): array {
		$cases = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $detail ) {
				foreach ( array( false, true ) as $blocked ) {
					$cases[] = array( $type, $detail, $blocked );
				}
			}
		}
		return $cases;
	}

	#[DataProvider( 'package_recovery_review_provider' )]
	public function test_invalid_saved_settings_keep_exact_target_and_verify_eligibility_before_confirmation( string $type, bool $detail, bool $blocked ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = $detail ? array( 'package' => $identifier ) : array(
			'recovery'        => '1',
			'recovery_target' => $identifier,
		);
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( self::never() )->method( 'recover_unlink' );
		$themes->expects( self::never() )->method( 'recover_unlink' );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'booster_plugin_from_file' )->with( $identifier )->willThrowException( new \InvalidArgumentException( 'The managed package source revision is invalid.' ) );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'booster_theme_from_stylesheet' )->with( $identifier )->willThrowException( new \InvalidArgumentException( 'The managed package source revision is invalid.' ) );
		$record     = array(
			'id'             => '42',
			'package'        => $identifier,
			'type'           => 'plugin' === $type ? 1 : 2,
			'adoption_token' => 'lifetime-token',
			'source'         => 'branch',
			'digest'         => 'record-digest',
		);
		$repository = 'plugin' === $type ? $plugins : $themes;
		$repository->expects( self::once() )->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
		$gateway = $this->createMock( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->with( $type )->willReturn(
			array(
				$identifier           => 'Installed package',
				'unrelated/other.php' => 'Unrelated installed package',
			)
		);
		$gateway->expects( self::once() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'installed-digest' );
		$attempt_database = new AttemptRepositoryDatabase();
		if ( $blocked ) {
			$attempt                 = DashboardActivityWpdb::attempt( 1, 'running' );
			$attempt['package_type'] = $type;
			$attempt['outcome_code'] = null;
			$attempt['finished_at']  = null;
			$attempt_database->rows  = array( $attempt );
		}
		$attempts = new DeploymentAttemptRepository( $attempt_database, 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$lock     = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$removals  = new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: $removals );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/recovery', $result['view'] );
		self::assertSame( $blocked ? 'blocked' : 'damaged', $result['data']['recovery_state'] );
		self::assertSame( $identifier, $result['data']['recovery_identifier'] );
		self::assertSame( 'Installed package', $result['data']['recovery_name'] );
		self::assertStringContainsString( 'revision', $result['data']['recovery_reason'] );
		if ( $blocked ) {
			self::assertNull( $result['data']['recovery_confirmation'] );
			self::assertStringContainsString( 'unresolved deployment work', $result['data']['recovery_blocker'] );
		} else {
			self::assertSame( $record + array( 'installed_digest' => 'installed-digest' ), $result['data']['recovery_confirmation'] );
			self::assertNull( $result['data']['recovery_blocker'] );
		}
		self::assertArrayNotHasKey( 'recovery_targets', $result['data'] );
		self::assertNotEmpty( array_filter( $attempt_database->queries, static fn ( string $query ): bool => str_contains( $query, "state IN ('queued','running')" ) ) );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unregistered_managed_package_routes_to_recovery_and_indexes_unavailable_callout( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$identifier = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$slug       = 'plugin' === $type ? 'broken-plugin' : 'broken-theme';
		$record     = array(
			'id'             => '42',
			'package'        => $identifier,
			'type'           => 'plugin' === $type ? 1 : 2,
			'adoption_token' => 'gh:repo-42:11111111-1111-4111-8111-111111111111',
			'source'         => 'release_asset',
			'digest'         => str_repeat( 'a', 64 ),
		);

		// 1. Package index projects unavailable_packages alongside strictly healthy rows.
		$_GET    = array();
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$repo    = 'plugin' === $type ? $plugins : $themes;
		$repo->method( 'plugin' === $type ? 'all_booster_plugins' : 'all_booster_themes' )->willReturn( array() );
		$repo->method( 'unavailable_managed_records' )->willReturn(
			array(
				array(
					'identifier' => $identifier,
					'repository' => 'org/broken',
					'provider'   => 'gh',
					'source'     => 'release_asset',
				),
			)
		);
		$index_result = ( 'plugin' === $type
			? $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_plugins()
			: $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_themes() );
		self::assertSame( 'packages/index', $index_result['view'] );
		self::assertSame( array(), $index_result['data']['packages'] );
		self::assertCount( 1, $index_result['data']['unavailable_packages'] );
		self::assertSame( $identifier, $index_result['data']['unavailable_packages'][0]['identifier'] );

		// 2. Direct ?package=<id> and ?recovery=1&recovery_target=<id> route unregistered rows to recovery.php.
		foreach ( array(
			array( 'package' => $identifier ),
			array(
				'recovery'        => '1',
				'recovery_target' => $identifier,
			),
		) as $query ) {
			foreach ( array( true, false ) as $folder_absent ) {
				$_GET    = $query;
				$plugins = $this->createMock( PluginRepository::class );
				$themes  = $this->createMock( ThemeRepository::class );
				$repo    = 'plugin' === $type ? $plugins : $themes;
				$repo->expects( self::once() )->method( 'plugin' === $type ? 'booster_plugin_from_file' : 'booster_theme_from_stylesheet' )
					->with( $identifier )
					->willThrowException( 'plugin' === $type ? new PluginNotFound( 'Missing.' ) : new ThemeNotFound( 'Missing.' ) );
				$repo->expects( self::once() )->method( 'has_management_record' )->with( $identifier )->willReturn( true );
				$repo->expects( self::once() )->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
				$gateway = $this->createMock( PackageRemovalGateway::class );
				$gateway->method( 'installed_targets' )->with( $type )->willReturn( array() );
				$gateway->method( 'deletion_postcondition' )->with( $type, $identifier, true )->willReturn( static fn (): bool => $folder_absent );
				$attempts  = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
				$removals  = new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $this->createStub( WordPressUpdaterLock::class ) );
				$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: $removals );
				$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

				self::assertSame( 'packages/recovery', $result['view'] );
				self::assertSame( 'unregistered', $result['data']['recovery_state'] );
				self::assertSame( $identifier, $result['data']['recovery_identifier'] );
				self::assertSame( $slug, $result['data']['recovery_name'] );
				self::assertSame( $record + array( 'folder_absent' => $folder_absent ), $result['data']['recovery_confirmation'] );
				self::assertNull( $result['data']['recovery_blocker'] );
			}
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_signed_unregistered_unlink_notices_use_distinct_absent_and_on_disk_copy( string $type ): void {
		$identifier = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$slug       = 'plugin' === $type ? 'broken-plugin' : 'broken-theme';
		foreach ( array(
			'unlink-absent'  => array(
				'success',
				'package_unlink_absent',
				'Booster stopped managing ' . $slug . '. You can install it again.',
			),
			'unlink-on-disk' => array(
				'warning',
				'package_unlink_on_disk',
				'Booster stopped managing ' . $slug . ' without deleting files. Remove its folder from disk before reinstalling.',
			),
		) as $operation => list( $expected_type, $expected_feedback, $expected_message ) ) {
			$_GET      = array(
				'ran_booster_result'        => $operation,
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
			);
			$dashboard = $this->dashboard( $this->throwing_secrets() );
			$notice    = ( new \RAN\Admin\PackageAdminController() )->add_success_notice( $dashboard, $type );

			self::assertSame(
				array(
					'operation'  => $operation,
					'identifier' => $identifier,
				),
				$notice
			);
			self::assertCount( 1, $dashboard->messages );
			self::assertSame( $expected_type, $dashboard->messages[0]['type'] );
			self::assertSame( $expected_feedback, $dashboard->messages[0]['feedback'] );
			self::assertSame( $expected_message, $dashboard->messages[0]['message'] );
			self::assertArrayNotHasKey( 'saved_package', $dashboard->messages[0] );

			$_GET['_ran_booster_notice_nonce'] = 'forged';
			$forged_dashboard                  = $this->dashboard( $this->throwing_secrets() );
			self::assertNull( ( new \RAN\Admin\PackageAdminController() )->add_success_notice( $forged_dashboard, $type ) );
			self::assertSame( array(), $forged_dashboard->messages );
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_malformed_package_navigation_keeps_ahealthy_list_without_management_removal_help( string $type ): void {
		foreach ( array( '', array( 'corrupt' ), str_repeat( 'x', 256 ) ) as $identifier ) {
			$_GET    = array( 'package' => $identifier );
			$plugins = $this->createMock( PluginRepository::class );
			$themes  = $this->createMock( ThemeRepository::class );
			$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
			$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
			$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'all_booster_plugins' )->willReturn( array() );
			$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'all_booster_themes' )->willReturn( array() );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
			$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

			self::assertSame( 'packages/index', $result['view'] );
			self::assertSame( array(), $dashboard->messages );
			self::assertArrayNotHasKey( 'management_removal_help', $result['data'] );
			self::assertArrayNotHasKey( 'package_list_unavailable', $result['data'] );
			$package_view      = $result['data']['package_view'];
			$packages          = $result['data']['packages'];
			$package_providers = $result['data']['package_providers'];
			ob_start();
			require dirname( __DIR__, 3 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'recovery=1', $html );
			self::assertStringNotContainsString( 'Review management removal', $html );
		}
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_presentation_validation_failure_is_not_diagnosed_as_unreadable_saved_package_settings( string $type, bool $detail ): void {
		$_GET    = $detail ? array( 'package' => 'example' ) : array();
		$package = $this->managed_package( 'example', 'Example package', 'repository-id' );
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )
			->method( $detail ? 'booster_plugin_from_file' : 'all_booster_plugins' )->willReturn( $detail ? $package : array( $package ) );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )
			->method( $detail ? 'booster_theme_from_stylesheet' : 'all_booster_themes' )->willReturn( $detail ? $package : array( $package ) );
		$failure = new \InvalidArgumentException( 'Presentation-only validation failure.' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->willThrowException( $failure );
		$dashboard = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, provider_credentials: true );

		try {
			'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			self::fail( 'Presentation validation must not become a saved-settings failure.' );
		} catch ( \InvalidArgumentException $actual ) {
			self::assertSame( $failure, $actual );
			self::assertSame( array(), $dashboard->messages );
		}
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_general_storage_failure_never_offers_management_removal( string $type, bool $detail ): void {
		foreach ( array( PackageStorageFailure::query_failed(), PackageStorageFailure::unsupported_database(), PackageStorageFailure::duplicate_package_rows() ) as $failure ) {
			$_GET    = $detail ? array( 'package' => 'corrupt' ) : array();
			$plugins = $this->createMock( PluginRepository::class );
			$themes  = $this->createMock( ThemeRepository::class );
			$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( $detail ? 'booster_plugin_from_file' : 'all_booster_plugins' )->willThrowException( $failure );
			$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( $detail ? 'booster_theme_from_stylesheet' : 'all_booster_themes' )->willThrowException( $failure );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
			$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

			self::assertSame( $detail ? 'packages/recovery' : 'packages/index', $result['view'] );
			if ( $detail ) {
				self::assertSame( 'blocked', $result['data']['recovery_state'] );
				self::assertSame( 'corrupt', $result['data']['recovery_identifier'] );
				self::assertNull( $result['data']['recovery_confirmation'] );
			} else {
				self::assertSame( array(), $result['data']['packages'] );
				self::assertFalse( $result['data']['management_removal_help'] ?? false );
				self::assertTrue( $result['data']['package_list_unavailable'] );
			}
			if ( ! $detail ) {
				self::assertNotEmpty( $dashboard->messages );
			}
		}
	}
}
