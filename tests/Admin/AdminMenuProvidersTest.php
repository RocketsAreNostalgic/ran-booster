<?php
/**
 * Sidebar submenu registration, visibility gating, and submenu_file highlighting tests for active Git providers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\GitHubVisibility;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Support\StubRepositoryProvider;

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
require_once __DIR__ . '/ExtensionsPageWordPressFunctions.php';
require_once __DIR__ . '/GitHubVisibilityConnection.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies active Git provider submenu ordering, GitHubVisibility filtering, submenu_file highlighting, and multisite parity. */
final class AdminMenuProvidersTest extends TestCase {

	private mixed $previous_wpdb = null;

	#[Before]
	public function set_up_menu_globals(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$_GET                = array();

		$GLOBALS['ran_booster_dashboard_test_multisite'] = false;
		$GLOBALS['ran_booster_extensions_page_menus']    = array();
		$GLOBALS['ran_booster_extensions_page_submenus'] = array();
		$GLOBALS['ran_booster_extensions_page_filters']  = array();
		$GLOBALS['ran_booster_runtime_actions']          = array();
		$GLOBALS['ran_booster_test_capabilities']        = array( 'manage_options' => true );
		$GLOBALS['ran_booster_storage_test_options']     = array();
		$GLOBALS['ran_booster_admin_test_translations']  = array();
	}

	#[After]
	public function tear_down_menu_globals(): void {
		$_GET = array();
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the pre-test global wpdb fixture after isolated GeneralPreferenceStore verification.
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		unset(
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_extensions_page_menus'],
			$GLOBALS['ran_booster_extensions_page_submenus'],
			$GLOBALS['ran_booster_extensions_page_filters'],
			$GLOBALS['ran_booster_runtime_actions'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_admin_test_translations']
		);
	}

	public function test_registers_active_providers_after_themes_in_deterministic_order_and_highlights_provider_sub_views(): void {
		$providers = new ProviderRegistry(
			array(
				$this->provider( 'fixture', 'Fixture & <Custom>', ProviderNavigationPlacement::OTHER_PROVIDER, 300 ),
				$this->provider( 'bb', 'Bitbucket Cloud', ProviderNavigationPlacement::GIT_HOST, 200 ),
				$this->provider( 'gh', 'GitHub', ProviderNavigationPlacement::GIT_HOST, 100 ),
				new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( 'meta' ), 'Metadata Only', 'https://example.test/', 'Owner' ) ),
			)
		);
		$providers->seal();

		$this->booster_with_providers( $providers )->admin_menu();

		$submenus = $GLOBALS['ran_booster_extensions_page_submenus'];
		self::assertSame(
			array(
				'ran-booster',
				'ran-booster-plugins-create',
				'ran-booster-plugins',
				'ran-booster-themes-create',
				'ran-booster-themes',
				'admin.php?page=ran-booster&tab=gh',
				'admin.php?page=ran-booster&tab=bb',
				'admin.php?page=ran-booster&tab=fixture',
				'ran-booster-transporter',
				'ran-booster-extensions',
				'ran-booster-settings',
				'admin.php?page=ran-booster&tab=troubleshooting',
			),
			array_column( $submenus, 'menu_slug' )
		);
		self::assertSame(
			array(
				'Overview',
				'Install Plugin',
				'Plugins',
				'Install Theme',
				'Themes',
				'GitHub',
				'Bitbucket Cloud',
				'Fixture &amp; &lt;Custom&gt;',
				'Transporter',
				'Extensions',
				'Settings',
				'Troubleshooting',
			),
			array_column( $submenus, 'menu_title' )
		);
		self::assertSame( 'Fixture & <Custom>', $submenus[7]['page_title'] );
		self::assertSame( array_fill( 0, 12, 'manage_options' ), array_column( $submenus, 'capability' ) );

		$select = $GLOBALS['ran_booster_extensions_page_filters']['submenu_file'];
		foreach ( array(
			'github overview'           => array(
				array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
				),
				'admin.php?page=ran-booster&tab=gh',
			),
			'github credentials'        => array(
				array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
					'view' => 'credentials',
				),
				'admin.php?page=ran-booster&tab=gh',
			),
			'github signing secrets'    => array(
				array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
					'view' => 'signing-secrets',
				),
				'admin.php?page=ran-booster&tab=gh',
			),
			'github repositories panel' => array(
				array(
					'page'  => 'ran-booster',
					'tab'   => 'gh',
					'panel' => 'repositories',
				),
				'admin.php?page=ran-booster&tab=gh',
			),
			'github repository detail'  => array(
				array(
					'page'       => 'ran-booster',
					'tab'        => 'gh',
					'panel'      => 'repositories',
					'repository' => '12345',
				),
				'admin.php?page=ran-booster&tab=gh',
			),
			'bitbucket normalized tab'  => array(
				array(
					'page' => 'ran-booster',
					'tab'  => '  BB  ',
					'view' => 'credentials',
				),
				'admin.php?page=ran-booster&tab=bb',
			),
			'troubleshooting preserved' => array(
				array(
					'page'  => 'ran-booster',
					'tab'   => 'troubleshooting',
					'panel' => 'diagnostics',
				),
				'admin.php?page=ran-booster&tab=troubleshooting',
			),
			'metadata-only provider'    => array(
				array(
					'page' => 'ran-booster',
					'tab'  => 'meta',
				),
				'ran-booster',
			),
			'unknown or add-on tab'     => array(
				array(
					'page' => 'ran-booster',
					'tab'  => 'custom-addon',
				),
				'ran-booster',
			),
			'other admin page'          => array(
				array(
					'page' => 'other',
					'tab'  => 'gh',
				),
				'ran-booster',
			),
			'non-string tab'            => array(
				array(
					'page' => 'ran-booster',
					'tab'  => array( 'gh' ),
				),
				'ran-booster',
			),
		) as $label => [ $query, $expected ] ) {
			$_GET = $query;
			self::assertSame( $expected, $select( 'ran-booster' ), $label );
		}
	}

	public function test_omits_github_when_hide_github_preference_is_active_and_eligible(): void {
		$providers = GitHubSupplierState::apply(
			new ProviderRegistry(
				array(
					$this->provider( 'gh', 'GitHub', ProviderNavigationPlacement::GIT_HOST, 100 ),
					$this->provider( 'bb', 'Bitbucket Cloud', ProviderNavigationPlacement::GIT_HOST, 200 ),
				)
			),
			ProviderRegistry::GITHUB_BUNDLED
		);
		$providers->seal();

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Match WordPress wp_options serialized storage read by GeneralPreferenceStore.
		$serialized = serialize( array( 'hide_github' => true ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install an isolated wpdb double for GeneralPreferenceStore fresh option reads.
		$GLOBALS['wpdb'] = new class( $serialized ) {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function __construct( private readonly string $raw ) {}
			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}
			public function get_var( string $query ): string {
				unset( $query );
				return $this->raw;
			}
		};

		$this->booster_with_providers( $providers )->admin_menu();

		$slugs = array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' );
		self::assertNotContains( 'admin.php?page=ran-booster&tab=gh', $slugs );
		self::assertContains( 'admin.php?page=ran-booster&tab=bb', $slugs );

		$select = $GLOBALS['ran_booster_extensions_page_filters']['submenu_file'];
		$_GET   = array(
			'page' => 'ran-booster',
			'tab'  => 'gh',
		);
		self::assertSame( 'ran-booster', $select( 'ran-booster' ) );

		$_GET = array(
			'page' => 'ran-booster',
			'tab'  => 'bb',
		);
		self::assertSame( 'admin.php?page=ran-booster&tab=bb', $select( 'ran-booster' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_omits_github_when_hide_constant_is_active_and_keeps_github_when_ineligible(): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', true );

		$eligible = GitHubSupplierState::apply(
			new ProviderRegistry(
				array(
					$this->provider( 'gh', 'GitHub', ProviderNavigationPlacement::GIT_HOST, 100 ),
					$this->provider( 'bb', 'Bitbucket Cloud', ProviderNavigationPlacement::GIT_HOST, 200 ),
				)
			),
			ProviderRegistry::GITHUB_BUNDLED
		);
		$eligible->seal();

		$this->booster_with_providers( $eligible )->admin_menu();
		self::assertNotContains(
			'admin.php?page=ran-booster&tab=gh',
			array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' )
		);

		// When GitHub is the sole provider, GitHubVisibility stays ineligible and keeps GitHub in the sidebar.
		$GLOBALS['ran_booster_extensions_page_submenus'] = array();
		$only_github                                     = GitHubSupplierState::apply(
			new ProviderRegistry( array( $this->provider( 'gh', 'GitHub', ProviderNavigationPlacement::GIT_HOST, 100 ) ) ),
			ProviderRegistry::GITHUB_BUNDLED
		);
		$only_github->seal();

		$this->booster_with_providers( $only_github )->admin_menu();
		self::assertContains(
			'admin.php?page=ran-booster&tab=gh',
			array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' )
		);

		// When visibility storage reads fail, GitHub remains visible in the sidebar rather than disappearing.
		$GLOBALS['ran_booster_extensions_page_submenus'] = array();
		$failing_connection                              = new GitHubVisibilityConnection();
		$failing_connection->fail_read                   = true;
		$this->booster_with_providers( $eligible, $failing_connection )->admin_menu();
		self::assertContains(
			'admin.php?page=ran-booster&tab=gh',
			array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' )
		);
	}

	public function test_single_site_and_multisite_hooks_register_identical_provider_menus_and_skip_non_admins(): void {
		$providers = new ProviderRegistry(
			array(
				$this->provider( 'gh', 'GitHub', ProviderNavigationPlacement::GIT_HOST, 100 ),
				$this->provider( 'bb', 'Bitbucket Cloud', ProviderNavigationPlacement::GIT_HOST, 200 ),
			)
		);
		$providers->seal();

		$menus_by_mode = array(
			'single'    => array(),
			'multisite' => array(),
		);
		foreach ( array(
			'single'    => array( false, 'admin_menu' ),
			'multisite' => array( true, 'network_admin_menu' ),
		) as $mode => [ $multisite, $expected_hook ] ) {
			$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
			$GLOBALS['ran_booster_runtime_actions']          = array();
			$GLOBALS['ran_booster_extensions_page_submenus'] = array();

			$this->booster_with_providers( $providers )->init();
			$matching = array_values(
				array_filter(
					$GLOBALS['ran_booster_runtime_actions'],
					static fn ( array $action ): bool => $expected_hook === $action['hook']
				)
			);
			self::assertCount( 1, $matching, $mode );
			( $matching[0]['callback'] )();

			$menus_by_mode[ $mode ] = array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' );
			self::assertSame(
				array_fill( 0, count( $menus_by_mode[ $mode ] ), 'manage_options' ),
				array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'capability' ),
				$mode
			);
		}
		self::assertSame( $menus_by_mode['single'], $menus_by_mode['multisite'] );
		self::assertContains( 'admin.php?page=ran-booster&tab=gh', $menus_by_mode['multisite'] );
		self::assertContains( 'admin.php?page=ran-booster&tab=bb', $menus_by_mode['multisite'] );

		// Non-administrators never resolve AdminTabRegistry or GitHubVisibility during admin_menu.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$GLOBALS['ran_booster_extensions_page_submenus']            = array();
		$container = new CoreContainer();
		$container->bind( AdminTabRegistry::class, static fn (): never => throw new \RuntimeException( 'AdminTabRegistry must not resolve for non-admins.' ) );
		$container->bind( GitHubVisibility::class, static fn (): never => throw new \RuntimeException( 'GitHubVisibility must not resolve for non-admins.' ) );

		( new Booster( $container ) )->admin_menu();
		$non_admin_slugs = array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' );
		self::assertNotContains( 'admin.php?page=ran-booster&tab=gh', $non_admin_slugs );
		self::assertNotContains( 'admin.php?page=ran-booster&tab=bb', $non_admin_slugs );
	}

	private function booster_with_providers( ProviderRegistry $providers, ?GitHubVisibilityConnection $connection = null ): Booster {
		$container = new CoreContainer();
		$container->bind( ProviderRegistry::class, $providers );
		$container->bind(
			GitHubVisibility::class,
			new GitHubVisibility( new GeneralPreferenceStore(), $providers, $connection ?? new GitHubVisibilityConnection() )
		);

		return new Booster( $container );
	}

	private function provider( string $code, string $label, string $group, int $priority ): RepositoryProvider {
		return new StubRepositoryProvider(
			new ProviderMetadata(
				ProviderCode::parse( $code ),
				$label,
				'https://example.test/',
				'Owner',
				new ProviderAdminMetadata(
					array(),
					array(),
					navigation: new ProviderNavigationPlacement( $group, $priority )
				)
			)
		);
	}
}
