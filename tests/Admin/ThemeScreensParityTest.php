<?php
/**
 * Theme screen parity, capability, multisite, fail-closed, and failure-notice tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\BackgroundDeploymentFailureMonitor;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\ManagedPluginFailureRows;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\AdoptionIdentity;
use RAN\Booster;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Theme;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

/** Behavioral, capability, and multisite contracts for WordPress Themes screen integration. */
final class ThemeScreensParityTest extends TestCase {
	#[Before]
	public function set_up_theme_screen_stubs(): void {
		require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
		require_once __DIR__ . '/BoosterPluginRowRuntimeFunctions.php';
		require_once __DIR__ . '/ThemeScreensParityWordPressFunctions.php';
		$this->reset_theme_row_state();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_theme_action_links_capabilities_multisite_and_create_prefill_boundaries(): void {
		// admin_init registers only load-themes.php without reading inventory; missing manage_options registers nothing.
		$this->booster( 'ready' )->register_theme_action_links();
		self::assertSame( array( 'load-themes.php' ), array_column( $GLOBALS['ran_booster_plugin_row_hooks'], 'hook' ) );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_capability_checks'] );

		$this->reset_theme_row_state();
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = false;
		$this->booster( 'ready' )->prepare_theme_action_links();
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_hooks'] );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );

		// Single-site theme links apply shared manage/connect eligibility rules with one inventory read.
		$this->reset_theme_row_state();
		$input = array();
		foreach ( array(
			array( 'managed-theme', '1.0.0', 'https://github.com/owner/managed-theme', 'Managed.' ),
			array( 'Unresolved', '1.0.0', '', '' ),
			array( 'github-theme', '1.0.0', 'https://github.com/Owner/github-theme', 'GitHub.' ),
			array( 'bitbucket-theme', '1.0.0', 'https://bitbucket.org/workspace/bb-theme', 'Bitbucket.' ),
			array( 'private-theme', '1.0.0', 'false', '' ),
			array( 'custom-theme', '1.0.0', '', 'Custom.' ),
			array( 'no-version-theme', '', '', '' ),
			array( 'twentytwentyfive', '1.1', '', 'Default.' ),
			array( 'vendor-updated', '1.0', 'https://github.com/owner/vendor-updated', 'Vendor.' ),
			array( 'third-party-theme', '1.0.0', 'https://vendor.example/updates', 'Third.' ),
			array( 'wporg-theme', '1.0.0', 'https://wordpress.org/themes/wporg-theme/', 'WPOrg.' ),
			array( 'unchecked-theme', '1.0.0', '', 'Unchecked.' ),
			array( 'nested/subtheme', '1.0.0', 'false', 'Nested.' ),
		) as list( $slug, $version, $uri, $description ) ) {
			$this->register_installed_theme( $slug, $version, $uri );
			$input[ $slug ] = $this->theme_js_row( $slug, $description );
		}
		$this->booster( 'ready' )->prepare_theme_action_links();
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		$prepared = $this->hook( 'wp_prepare_themes_for_js' )['callback']( $input );
		self::assertSame( array( 'database', 'inventory', 'providers', 'wp_get_themes' ), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array( 'update_themes' ), $GLOBALS['ran_booster_plugin_row_transient_reads'] );
		foreach ( array(
			'managed-theme'    => 'page=ran-booster-themes&amp;package=managed-theme">Manage with Booster</a>',
			'Unresolved'       => 'page=ran-booster-themes">Manage with Booster</a>',
			'github-theme'     => 'page=ran-booster-themes-create&amp;connect=github-theme&amp;provider=gh&amp;repository=Owner%2Fgithub-theme">Connect to Booster</a>',
			'bitbucket-theme'  => 'page=ran-booster-themes-create&amp;connect=bitbucket-theme&amp;provider=bb&amp;repository=workspace%2Fbb-theme">Connect to Booster</a>',
			'private-theme'    => 'page=ran-booster-themes-create&amp;connect=private-theme">Connect to Booster</a>',
			'custom-theme'     => 'page=ran-booster-themes-create&amp;connect=custom-theme">Connect to Booster</a>',
			'no-version-theme' => 'page=ran-booster-themes-create&amp;connect=no-version-theme">Connect to Booster</a>',
		) as $slug => $needle ) {
			self::assertStringContainsString( $needle, $prepared[ $slug ]['description'], $slug );
		}
		foreach ( array( 'twentytwentyfive', 'vendor-updated', 'third-party-theme', 'wporg-theme', 'unchecked-theme', 'nested/subtheme' ) as $ineligible ) {
			self::assertStringNotContainsString( 'Booster', $prepared[ $ineligible ]['description'], $ineligible );
		}

		// Missing install_themes or update_themes keeps Manage links while suppressing Connect and header reads.
		foreach ( array( 'install_themes', 'update_themes' ) as $missing_cap ) {
			$this->reset_theme_row_state();
			$GLOBALS['ran_booster_plugin_row_capabilities'][ $missing_cap ] = false;
			$this->register_installed_theme( 'github-theme', '1.0.0', 'https://github.com/Owner/github-theme' );
			$filtered = $this->prepare_themes_for_js(
				array(
					'managed-theme' => $this->theme_js_row( 'managed-theme', 'Managed.' ),
					'github-theme'  => $this->theme_js_row( 'github-theme', 'GitHub.' ),
				)
			);
			self::assertStringContainsString( 'Manage with Booster', $filtered['managed-theme']['description'], $missing_cap );
			self::assertSame( 'GitHub.', $filtered['github-theme']['description'], $missing_cap );
			self::assertSame( array( 'database', 'inventory' ), $GLOBALS['ran_booster_plugin_row_reads'], $missing_cap );
			self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'], $missing_cap );
		}

		// Unready database and damaged inventory offer no theme links.
		foreach ( array( 'unready', 'damaged' ) as $storage ) {
			$this->reset_theme_row_state();
			$this->register_installed_theme( 'private-theme', '1.0.0', 'false' );
			$filtered = $this->prepare_themes_for_js( array( 'managed-theme' => $this->theme_js_row( 'managed-theme', 'Managed.' ) ), $storage );
			self::assertSame( 'Managed.', $filtered['managed-theme']['description'], $storage );
		}

		// Multisite hooks theme_action_links with Manage links only.
		$this->reset_theme_row_state();
		$this->register_installed_theme( 'private-theme', '1.0.0', 'false' );
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$this->booster( 'ready' )->prepare_theme_action_links();
		self::assertNotContains( 'wp_prepare_themes_for_js', array_column( $GLOBALS['ran_booster_plugin_row_hooks'], 'hook' ) );
		$filter = $this->hook( 'theme_action_links' );
		self::assertSame( 3, $filter['accepted_args'] );
		self::assertStringContainsString( 'network/admin.php?page=ran-booster-themes&amp;package=managed-theme', $filter['callback']( array(), new \WP_Theme( 'managed-theme' ), 'all' )[0] ?? '' );
		self::assertSame( array(), $filter['callback']( array(), new \WP_Theme( 'private-theme' ), 'all' ) );
		self::assertSame( array(), $filter['callback']( array(), new \WP_Theme( 'managed-theme' ), 'broken' ) );

		// Themes create prefill and connect choices respect capability, slug, multisite, and source-gate boundaries.
		$this->reset_theme_row_state();
		$dashboard = $this->routing_dashboard();
		$_GET      = array(
			'connect'    => 'my-theme',
			'provider'   => 'gh',
			'repository' => 'Owner/my-theme',
		);
		self::assertSame( 'my-theme', $dashboard->get_themes_create()['data']['connect_identifier'] ?? null );

		$all_caps = array_fill_keys( array( 'manage_options', 'install_themes', 'update_themes' ), true );
		foreach ( array( 'install_themes', 'update_themes' ) as $missing ) {
			$GLOBALS['ran_booster_plugin_row_capabilities']             = $all_caps;
			$GLOBALS['ran_booster_plugin_row_capabilities'][ $missing ] = false;
			self::assertArrayNotHasKey( 'connect_identifier', $dashboard->get_themes_create()['data'], $missing );
		}
		$GLOBALS['ran_booster_plugin_row_capabilities'] = $all_caps;
		$_GET['connect']                                = 'nested/subtheme';
		self::assertArrayNotHasKey( 'connect_identifier', $dashboard->get_themes_create()['data'], 'nested stylesheet' );
		$_GET['connect']                             = 'my-theme';
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		self::assertArrayNotHasKey( 'connect_identifier', $dashboard->get_themes_create()['data'], 'multisite prefill' );

		$this->reset_theme_row_state();
		$this->register_installed_theme( 'twentytwentyfive', '1.1', '' );
		$this->register_installed_theme( 'vendor-updated', '1.0', '' );
		$this->register_installed_theme( 'third-party-theme', '1.0.0', 'https://vendor.example/updates' );
		$by_id   = static fn ( array $rows ): array => array_column( $rows, null, 'identifier' );
		$allowed = $by_id( $dashboard->get_themes_create()['data']['connect_choices']['choices'] ?? array() );
		self::assertSame(
			array( true, true, '' ),
			array( $allowed['twentytwentyfive']['eligible'], $allowed['twentytwentyfive']['wordpress_org'], $allowed['twentytwentyfive']['reason'] )
		);
		self::assertSame(
			array( false, 'external_updater', false, 'external_updater' ),
			array( $allowed['vendor-updated']['eligible'], $allowed['vendor-updated']['reason'], $allowed['third-party-theme']['eligible'], $allowed['third-party-theme']['reason'] )
		);

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$paused = $by_id( $dashboard->get_themes_create()['data']['connect_choices']['choices'] ?? array() );
			self::assertSame(
				array( false, false, 'wordpress_org', 'external_updater' ),
				array( $paused['twentytwentyfive']['eligible'], $paused['twentytwentyfive']['wordpress_org'], $paused['twentytwentyfive']['reason'], $paused['vendor-updated']['reason'] )
			);
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_themes_screen_failure_notice_and_wordpress_state_semantics(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
		require_once __DIR__ . '/BackgroundDeploymentFailureWordPressFunctions.php';

		$pair = array(
			'stylesheet' => 'child-theme',
			'template'   => 'parent-theme',
		);
		self::assertSame( 'Active', PackagePagePresenter::wordpress_state( 'theme', 'child-theme', $pair )['label'] );
		self::assertSame( 'Parent of active', PackagePagePresenter::wordpress_state( 'theme', 'parent-theme', $pair )['label'] );
		self::assertSame( 'Inactive', PackagePagePresenter::wordpress_state( 'theme', 'idle-theme', $pair )['label'] );
		self::assertSame( 'Active', PackagePagePresenter::wordpress_state( 'theme', 'parent-theme', array_fill_keys( array( 'stylesheet', 'template' ), 'parent-theme' ) )['label'] );

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->register_installed_theme( 'failing-theme', '1.0.0', '' );
		$theme = Theme::from_wp_theme_object( new \WP_Theme( 'failing-theme' ) );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/failing-theme', 'R_theme', 'main', true, 'profile_theme' ) );
		$theme->set_source( PackageSource::BRANCH, 1 );
		$theme->set_deployment_policy( DeploymentPolicy::MANUAL );
		$theme->set_adoption_token( AdoptionIdentity::create( 'gh', 'R_theme' ) );
		$plugins = $this->createStub( PluginRepository::class );
		$repo    = new class( $theme ) extends ThemeRepository {
			public function __construct( private Theme $theme ) {}
			/** @return array<string, Theme> */
			public function all_booster_themes(): array {
				return array( (string) $this->theme->get_identifier() => $this->theme );
			}
			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return array();
			}
		};

		$GLOBALS['ran_booster_repository_admin_allowed']      = true;
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array_fill_keys( array( 'manage_options', 'update_themes' ), true );
		$GLOBALS['ran_booster_repository_admin_user_id']      = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']    = array();
		$GLOBALS['ran_booster_background_failure_actions']    = array();
		$GLOBALS['ran_booster_package_view_multisite']        = false;
		$make_monitor = static function ( array $rows ) use ( $plugins, $repo ): BackgroundDeploymentFailureMonitor {
			$db               = new ActivityConnection();
			$db->read_results = array( $rows );
			return new BackgroundDeploymentFailureMonitor( new ActivityStore( $db ), $plugins, $repo, new ProviderRegistry() );
		};
		$register     = static function ( BackgroundDeploymentFailureMonitor $monitor ) use ( $plugins, $repo ): void {
			( new ManagedPluginFailureRows( $plugins, $monitor, null, $repo ) )->register_themes();
		};

		$register( $make_monitor( array() ) );
		self::assertSame( array(), $GLOBALS['ran_booster_background_failure_actions'], 'no failures' );

		$token        = (string) AdoptionIdentity::of( $theme );
		$failure_rows = array(
			(object) array_merge(
				json_decode( '{"id":9,"sort_at":"2026-07-23 12:09:30","started_at":"2026-07-23 12:09:00","completed_at":"2026-07-23 12:09:30","provider":"gh","subject_type":"theme","subject_identity":"failing-theme","context":"","operation":"update","purpose":null,"provenance":"core","actor":0,"status":"failed","stage":"completed","message":"","remediation":"","effect":"none"}', true, 512, JSON_THROW_ON_ERROR ),
				array(
					'correlation'    => substr( hash( 'sha256', 'theme-fail' ), 0, 32 ),
					'adoption_token' => $token,
					'context_key'    => hash( 'sha256', "theme\0failing-theme\0" . $token . "\0" ),
					'reason'         => DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED,
					'facts'          => '{"deployment_attempt_id":9,"deployment_package_slug":"failing-theme","deployment_source":"webhook","deployment_state":"failed","deployment_outcome":"provider_credential_rejected","deployment_resolved_at":null}',
				)
			),
		);

		$GLOBALS['ran_booster_repository_admin_capabilities'] = array_fill_keys( array( 'manage_options', 'update_themes' ), false );
		$register( $make_monitor( $failure_rows ) );
		self::assertSame( array(), $GLOBALS['ran_booster_background_failure_actions'], 'denied without update_themes' );

		$GLOBALS['ran_booster_repository_admin_capabilities'] = array_fill_keys( array( 'manage_options', 'update_themes' ), true );
		$monitor = $make_monitor( $failure_rows );
		$register( $monitor );
		self::assertSame( array(), $GLOBALS['ran_booster_background_failure_actions'], 'suppressed while global banner active' );

		$GLOBALS['ran_booster_repository_admin_user_meta'][17][ DeploymentAdminPresenter::USER_META_KEY ] = $monitor->fingerprint();
		$register( $monitor );
		$regs = $GLOBALS['ran_booster_background_failure_actions']['admin_notices'] ?? array();
		self::assertCount( 1, $regs );

		$capture = static function ( callable $cb ): string {
			ob_start();
			$cb();
			return (string) ob_get_clean();
		};
		$html    = $capture( $regs[0]['callback'] );
		self::assertStringContainsString( 'replace_credential=profile_theme', $html );
		self::assertStringNotContainsString( 'secret', strtolower( $html ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		self::assertStringNotContainsString( 'Replace credential</a>', $capture( $regs[0]['callback'] ) );
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );

		$GLOBALS['ran_booster_background_failure_actions']                      = array();
		$GLOBALS['ran_booster_repository_admin_user_meta']                      = array();
		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		$register( $monitor );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_actions']['admin_notices'] ?? array() );

		$GLOBALS['ran_booster_background_failure_actions'] = array();
		$GLOBALS['ran_booster_package_view_multisite']     = true;
		$register( $monitor );
		self::assertArrayNotHasKey( 'admin_notices', $GLOBALS['ran_booster_background_failure_actions'] );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_actions']['network_admin_notices'] ?? array() );
	}

	private function reset_theme_row_state(): void {
		$GLOBALS['ran_booster_plugin_row_hooks']             = array();
		$GLOBALS['ran_booster_plugin_row_capability_checks'] = array();
		$GLOBALS['ran_booster_plugin_row_capabilities']      = array_fill_keys( array( 'manage_options', 'install_themes', 'update_themes' ), true );
		$GLOBALS['ran_booster_plugin_row_multisite']         = false;
		$GLOBALS['ran_booster_plugin_row_admin_url_inputs']  = array();
		$GLOBALS['ran_booster_plugin_row_transient_reads']   = array();
		$GLOBALS['ran_booster_plugin_row_transients']        = array(
			'update_themes' => (object) json_decode( '{"last_checked":1764806400,"checked":{"custom-theme":"1.0.0","no-version-theme":"","twentytwentyfive":"1.1","vendor-updated":"1.0"},"response":{"vendor-updated":{"theme":"vendor-updated","new_version":"2.0","url":"https://vendor.example/themes/vendor-updated/","package":"https://vendor.example/vendor-updated.zip"}},"no_update":{"twentytwentyfive":{"theme":"twentytwentyfive","new_version":"1.1","url":"https://wordpress.org/themes/twentytwentyfive/","package":""}}}', true, 512, JSON_THROW_ON_ERROR ),
		);
		$GLOBALS['ran_booster_plugin_row_reads']             = array();
		$GLOBALS['ran_booster_wp_theme_stub_data']           = array();
		$GLOBALS['ran_booster_theme_parity_installed']       = array();
		$_GET = array();
	}

	/**
	 * @param array<string, array{id: string, description: string}> $rows
	 * @return array<string, array{id: string, description: string}>
	 */
	private function prepare_themes_for_js( array $rows, string $storage = 'ready' ): array {
		$this->booster( $storage )->prepare_theme_action_links();
		return $this->hook( 'wp_prepare_themes_for_js' )['callback']( $rows );
	}

	/** @return array{id: string, description: string} */
	private function theme_js_row( string $slug, string $description ): array {
		return array(
			'id'          => $slug,
			'description' => $description,
		);
	}

	private function register_installed_theme( string $slug, string $ver, string $uri ): void {
		$GLOBALS['ran_booster_wp_theme_stub_data'][ $slug ]     = array(
			'template' => $slug,
			'headers'  => array(
				'Name'      => $slug,
				'Version'   => $ver,
				'UpdateURI' => $uri,
			),
			'exists'   => true,
			'errors'   => false,
		);
		$GLOBALS['ran_booster_theme_parity_installed'][ $slug ] = new \WP_Theme( $slug );
	}

	private function booster( string $storage ): Booster {
		$container = new CoreContainer();
		$container->bind( 'RAN\\Storage\\Database', $this->stub_database( $storage ) );
		$container->bind( 'RAN\\Storage\\ThemeRepository', $this->stub_theme_repository( $storage ) );
		$providers = array(
			'gh' => new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ),
			'bb' => new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace' ),
		);
		$container->bind(
			ProviderRegistry::class,
			new class( $providers ) {
				/** @param array<string, ProviderMetadata> $p */
				public function __construct( private array $p ) {}
				/** @return array<string, ProviderMetadata> */
				public function metadata(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'providers';
					return $this->p;
				}
			}
		);
		return new Booster( $container );
	}

	private function stub_database( string $storage ): Database {
		return new class( $storage ) extends Database {
			public function __construct( private string $s ) {}
			public function require_ready(): void {
				$GLOBALS['ran_booster_plugin_row_reads'][] = 'database';
				if ( 'unready' === $this->s ) {
					throw new DatabaseCompatibilityFailure( 'test_failure' );
				}
			}
		};
	}

	private function stub_theme_repository( string $storage ): ThemeRepository {
		return new class( $storage ) extends ThemeRepository {
			public function __construct( private string $s ) {}
			/** @return array<string, Theme> */
			public function all_booster_themes(): array {
				$GLOBALS['ran_booster_plugin_row_reads'][] = 'inventory';
				if ( 'damaged' === $this->s ) {
					throw new \InvalidArgumentException( 'Damaged.' );
				}
				$mk = static function ( string $stylesheet ): Theme {
					return new class( $stylesheet ) extends Theme {
						public function __construct( string $value = '' ) {
							$this->stylesheet = $value;
						}
					};
				};
				return array(
					'managed-theme' => $mk( 'managed-theme' ),
					'Unresolved'    => $mk( 'unresolved' ),
				);
			}
		};
	}

	private function routing_dashboard(): RoutingDashboard {
		return new RoutingDashboard(
			$this->stub_database( 'ready' ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter( new ProviderRegistry(), $this->createStub( SecretsFile::class ), new CredentialUsageReader() ),
			new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), new ProviderRegistry() )
		);
	}

	/** @return array{hook: string, callback: callable, priority: int, accepted_args: int} */
	private function hook( string $name ): array {
		foreach ( $GLOBALS['ran_booster_plugin_row_hooks'] as $hook ) {
			if ( $name === $hook['hook'] ) {
				return $hook;
			}
		}
		self::fail( 'Missing hook ' . $name );
	}
}
