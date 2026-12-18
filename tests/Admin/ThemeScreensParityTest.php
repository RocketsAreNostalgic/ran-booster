<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\BackgroundDeploymentFailureMonitor;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\ManagedPluginFailureRows;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\AdoptionIdentity;
use RAN\Booster;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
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

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ThemeScreensParityTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
		require_once __DIR__ . '/BoosterPluginRowRuntimeFunctions.php';
		require_once __DIR__ . '/ThemeScreensParityWordPressFunctions.php';

		$GLOBALS['ran_booster_plugin_row_hooks']               = array();
		$GLOBALS['ran_booster_plugin_row_capability_checks']   = array();
		$GLOBALS['ran_booster_plugin_row_capabilities']        = array(
			'manage_options' => true,
			'install_themes' => true,
			'update_themes'  => true,
		);
		$GLOBALS['ran_booster_plugin_row_multisite']           = false;
		$GLOBALS['ran_booster_plugin_row_admin_url_inputs']    = array();
		$GLOBALS['ran_booster_plugin_row_transient_reads']     = array();
		$GLOBALS['ran_booster_plugin_row_transients']          = array(
			'update_themes' => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array(
					'custom-theme'     => '1.0.0',
					'no-version-theme' => '',
					'twentytwentyfive' => '1.1',
					'vendor-updated'   => '1.0',
				),
				'response'     => array( 'vendor-updated' => array( 'new_version' => '2.0' ) ),
				'no_update'    => array( 'twentytwentyfive' => array( 'new_version' => '1.1' ) ),
			),
		);
		$GLOBALS['ran_booster_plugin_row_reads']               = array();
		$GLOBALS['ran_booster_wp_theme_stub_data']             = array();
		$GLOBALS['ran_booster_theme_parity_installed']         = array();
		$GLOBALS['ran_booster_theme_parity_active_stylesheet'] = '';
		$GLOBALS['ran_booster_theme_parity_active_template']   = '';
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function test_admin_init_only_registers_themes_screen_hook_and_reads_nothing(): void {
		$booster = $this->booster( 'ready' );

		$booster->register_theme_action_links();

		self::assertSame(
			array( 'load-themes.php' ),
			array_column( $GLOBALS['ran_booster_plugin_row_hooks'], 'hook' ),
			'Other admin screens and AJAX requests read no theme inventory.'
		);
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'] );
	}

	public function test_users_without_manage_options_get_no_theme_hooks_or_reads(): void {
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = false;

		$this->booster( 'ready' )->prepare_theme_action_links();

		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_hooks'] );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
	}

	public function test_single_site_themes_screen_adds_manage_and_connect_links_with_shared_rules(): void {
		$this->register_installed_theme( 'managed-theme', '1.0.0', 'https://github.com/owner/managed-theme' );
		$this->register_installed_theme( 'Unresolved', '1.0.0', '' );
		$this->register_installed_theme( 'github-theme', '1.0.0', 'https://github.com/Owner/github-theme' );
		$this->register_installed_theme( 'bitbucket-theme', '1.0.0', 'https://bitbucket.org/workspace/bb-theme' );
		$this->register_installed_theme( 'private-theme', '1.0.0', 'false' );
		$this->register_installed_theme( 'custom-theme', '1.0.0', '' );
		$this->register_installed_theme( 'no-version-theme', '', '' );
		$this->register_installed_theme( 'twentytwentyfive', '1.1', '' );
		$this->register_installed_theme( 'vendor-updated', '1.0', 'https://github.com/owner/vendor-updated' );
		$this->register_installed_theme( 'third-party-theme', '1.0.0', 'https://vendor.example/updates' );
		$this->register_installed_theme( 'wporg-theme', '1.0.0', 'https://wordpress.org/themes/wporg-theme/' );
		$this->register_installed_theme( 'unchecked-theme', '1.0.0', '' );
		$this->register_installed_theme( 'nested/subtheme', '1.0.0', 'false' );

		$this->booster( 'ready' )->prepare_theme_action_links();

		$filter = $this->hook( 'wp_prepare_themes_for_js' );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'], 'Preparing reads nothing until themes prepare.' );

		$prepared = $filter['callback'](
			array(
				'managed-theme'     => array(
					'id'          => 'managed-theme',
					'description' => 'Managed description.',
				),
				'Unresolved'        => array(
					'id'          => 'Unresolved',
					'description' => '',
				),
				'github-theme'      => array(
					'id'          => 'github-theme',
					'description' => 'GitHub theme.',
				),
				'bitbucket-theme'   => array(
					'id'          => 'bitbucket-theme',
					'description' => 'Bitbucket theme.',
				),
				'private-theme'     => array(
					'id'          => 'private-theme',
					'description' => '',
				),
				'custom-theme'      => array(
					'id'          => 'custom-theme',
					'description' => 'Hand-built theme.',
				),
				'no-version-theme'  => array(
					'id'          => 'no-version-theme',
					'description' => '',
				),
				'twentytwentyfive'  => array(
					'id'          => 'twentytwentyfive',
					'description' => 'Default theme.',
				),
				'vendor-updated'    => array(
					'id'          => 'vendor-updated',
					'description' => 'Vendor updated.',
				),
				'third-party-theme' => array(
					'id'          => 'third-party-theme',
					'description' => 'Third party.',
				),
				'wporg-theme'       => array(
					'id'          => 'wporg-theme',
					'description' => 'WordPress.org.',
				),
				'unchecked-theme'   => array(
					'id'          => 'unchecked-theme',
					'description' => 'Unchecked.',
				),
				'nested/subtheme'   => array(
					'id'          => 'nested/subtheme',
					'description' => 'Nested.',
				),
			)
		);

		self::assertSame(
			array( 'database', 'inventory', 'providers', 'wp_get_themes' ),
			$GLOBALS['ran_booster_plugin_row_reads'],
			'Inventory, providers, and installed themes are each read once per Themes screen.'
		);
		self::assertSame( array( 'update_themes' ), $GLOBALS['ran_booster_plugin_row_transient_reads'] );

		self::assertSame(
			'Managed description.<br><span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes&amp;package=managed-theme">Manage with Booster</a></span>',
			$prepared['managed-theme']['description']
		);
		self::assertSame(
			'<span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes">Manage with Booster</a></span>',
			$prepared['Unresolved']['description'],
			'Mismatched managed identity falls back to Managed Themes list, with no leading break for empty description.'
		);
		self::assertSame(
			'GitHub theme.<br><span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=github-theme&amp;provider=gh&amp;repository=Owner%2Fgithub-theme">Connect to Booster</a></span>',
			$prepared['github-theme']['description']
		);
		self::assertSame(
			'Bitbucket theme.<br><span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=bitbucket-theme&amp;provider=bb&amp;repository=workspace%2Fbb-theme">Connect to Booster</a></span>',
			$prepared['bitbucket-theme']['description']
		);
		self::assertSame(
			'<span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=private-theme">Connect to Booster</a></span>',
			$prepared['private-theme']['description']
		);
		self::assertSame(
			'Hand-built theme.<br><span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=custom-theme">Connect to Booster</a></span>',
			$prepared['custom-theme']['description']
		);
		self::assertSame(
			'<span class="ran-booster-theme-action"><a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=no-version-theme">Connect to Booster</a></span>',
			$prepared['no-version-theme']['description']
		);

		foreach ( array( 'twentytwentyfive', 'vendor-updated', 'third-party-theme', 'wporg-theme', 'unchecked-theme', 'nested/subtheme' ) as $ineligible ) {
			self::assertStringNotContainsString( 'Booster', $prepared[ $ineligible ]['description'], $ineligible . ' must not receive a Booster link.' );
		}
	}

	/** @return array<string, array{0: string}> */
	public static function missing_theme_connect_capability_provider(): array {
		return array(
			'missing install_themes' => array( 'install_themes' ),
			'missing update_themes'  => array( 'update_themes' ),
		);
	}

	#[DataProvider( 'missing_theme_connect_capability_provider' )]
	public function test_users_without_theme_connect_capability_get_manage_but_no_connect_or_header_reads( string $missing_capability ): void {
		$GLOBALS['ran_booster_plugin_row_capabilities'][ $missing_capability ] = false;
		$this->register_installed_theme( 'github-theme', '1.0.0', 'https://github.com/Owner/github-theme' );

		$this->booster( 'ready' )->prepare_theme_action_links();
		$prepared = $this->hook( 'wp_prepare_themes_for_js' )['callback'](
			array(
				'managed-theme' => array(
					'id'          => 'managed-theme',
					'description' => 'Managed.',
				),
				'github-theme'  => array(
					'id'          => 'github-theme',
					'description' => 'GitHub.',
				),
			)
		);

		self::assertStringContainsString( 'Manage with Booster', $prepared['managed-theme']['description'] );
		self::assertSame( 'GitHub.', $prepared['github-theme']['description'] );
		self::assertSame( array( 'database', 'inventory' ), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'] );
	}

	public function test_unready_database_and_damaged_inventory_offer_no_theme_links(): void {
		$this->register_installed_theme( 'private-theme', '1.0.0', 'false' );

		foreach ( array( 'unready', 'damaged' ) as $storage ) {
			$GLOBALS['ran_booster_plugin_row_hooks'] = array();
			$this->booster( $storage )->prepare_theme_action_links();
			$prepared = $this->hook( 'wp_prepare_themes_for_js' )['callback'](
				array(
					'managed-theme' => array(
						'id'          => 'managed-theme',
						'description' => 'Managed.',
					),
					'private-theme' => array(
						'id'          => 'private-theme',
						'description' => 'Private.',
					),
				)
			);

			self::assertSame( 'Managed.', $prepared['managed-theme']['description'], $storage );
			self::assertSame( 'Private.', $prepared['private-theme']['description'], $storage );
		}
	}

	public function test_multisite_themes_screen_hooks_theme_action_links_with_manage_only(): void {
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$this->register_installed_theme( 'managed-theme', '1.0.0', '' );
		$this->register_installed_theme( 'private-theme', '1.0.0', 'false' );

		$this->booster( 'ready' )->prepare_theme_action_links();

		self::assertNull( $this->hook_or_null( 'wp_prepare_themes_for_js' ) );
		$filter = $this->hook( 'theme_action_links' );
		self::assertSame( 3, $filter['accepted_args'] );

		self::assertSame(
			array(
				'enable' => '<a href="https://example.test/enable">Network Enable</a>',
				'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=managed-theme">Manage with Booster</a>',
			),
			$filter['callback'](
				array( 'enable' => '<a href="https://example.test/enable">Network Enable</a>' ),
				new \WP_Theme( 'managed-theme' ),
				'all'
			)
		);
		self::assertSame(
			array(),
			$filter['callback']( array(), new \WP_Theme( 'private-theme' ), 'all' ),
			'Multisite does not offer Connect to Booster.'
		);
		self::assertSame(
			array(),
			$filter['callback']( array(), new \WP_Theme( 'managed-theme' ), 'broken' ),
			'Broken themes view receives no links.'
		);
	}

	public function test_dashboard_themes_create_prefills_connect_for_authorized_supported_theme_only(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$dashboard = $this->routing_dashboard();

		$_GET = array(
			'connect'    => 'my-theme',
			'provider'   => 'gh',
			'repository' => 'Owner/my-theme',
		);

		$GLOBALS['ran_booster_plugin_row_capabilities'] = array(
			'manage_options' => true,
			'install_themes' => true,
			'update_themes'  => true,
		);
		$result = $dashboard->get_themes_create();
		self::assertIsArray( $result );
		self::assertSame( 'packages/create', $result['view'] );
		self::assertSame( 'my-theme', $result['data']['connect_identifier'] ?? null );
		self::assertSame( 'Owner/my-theme', $result['data']['connect_repository'] ?? null );

		// Without install_themes or update_themes, Connect prefill and choices are refused.
		foreach ( array( 'install_themes', 'update_themes' ) as $missing_capability ) {
			$GLOBALS['ran_booster_plugin_row_capabilities'] = array(
				'manage_options' => true,
				'install_themes' => 'install_themes' !== $missing_capability,
				'update_themes'  => 'update_themes' !== $missing_capability,
			);
			$denied = $dashboard->get_themes_create();
			self::assertIsArray( $denied );
			self::assertArrayNotHasKey( 'connect_identifier', $denied['data'], $missing_capability );
			self::assertNull( $denied['data']['connect_choices'], $missing_capability );
		}

		// Unsupported nested stylesheet is ignored.
		$GLOBALS['ran_booster_plugin_row_capabilities'] = array(
			'manage_options' => true,
			'install_themes' => true,
			'update_themes'  => true,
		);

		$_GET['connect'] = 'nested/subtheme';
		$invalid         = $dashboard->get_themes_create();
		self::assertIsArray( $invalid );
		self::assertArrayNotHasKey( 'connect_identifier', $invalid['data'] );

		// Multisite refuses Connect prefill.
		$_GET['connect']                             = 'my-theme';
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$multisite                                   = $dashboard->get_themes_create();
		self::assertIsArray( $multisite );
		self::assertArrayNotHasKey( 'connect_identifier', $multisite['data'] );
	}

	public function test_themes_screen_failure_notice_matches_plugin_failure_row_semantics(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
		require_once __DIR__ . '/BackgroundDeploymentFailureWordPressFunctions.php';

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$theme                                   = $this->managed_theme( 'failing-theme', 'Failing Theme' );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/failing-theme', 'R_theme', 'main', true, 'profile_theme' ) );
		$theme->set_adoption_token( AdoptionIdentity::create( 'gh', 'R_theme' ) );
		$plugins = $this->createStub( PluginRepository::class );
		$repo    = new class( $theme ) extends ThemeRepository {
			public function __construct( private Theme $theme ) {
			}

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
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options' => true,
			'update_themes'  => true,
		);
		$GLOBALS['ran_booster_repository_admin_user_id']      = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']    = array();
		$GLOBALS['ran_booster_background_failure_actions']    = array();
		$GLOBALS['ran_booster_package_view_multisite']        = false;

		$make_monitor = static function ( array $activity_rows ) use ( $plugins, $repo ): BackgroundDeploymentFailureMonitor {
			$db               = new ActivityConnection();
			$db->read_results = array( $activity_rows );

			return new BackgroundDeploymentFailureMonitor( new ActivityStore( $db ), $plugins, $repo, new ProviderRegistry() );
		};

		// No failures => no admin notice hook registered (no spam).
		$rows = new ManagedPluginFailureRows(
			$plugins,
			$make_monitor( array() ),
			null,
			$repo
		);
		$rows->register_themes();
		self::assertSame( array(), $GLOBALS['ran_booster_background_failure_actions'] );

		// Add a current deciding update failure for the managed theme.
		$token        = (string) AdoptionIdentity::of( $theme );
		$failure_rows = array(
			(object) array(
				'id'               => 9,
				'correlation'      => substr( hash( 'sha256', 'theme-fail' ), 0, 32 ),
				'sort_at'          => '2026-07-23 12:09:30',
				'started_at'       => '2026-07-23 12:09:00',
				'completed_at'     => '2026-07-23 12:09:30',
				'provider'         => 'gh',
				'subject_type'     => 'theme',
				'subject_identity' => 'failing-theme',
				'adoption_token'   => $token,
				'context'          => '',
				'context_key'      => hash( 'sha256', "theme\0failing-theme\0" . $token . "\0" ),
				'operation'        => 'update',
				'purpose'          => null,
				'provenance'       => 'core',
				'actor'            => 0,
				'status'           => 'failed',
				'stage'            => 'completed',
				'reason'           => DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED,
				'message'          => '',
				'remediation'      => '',
				'facts'            => \RAN\Admin\wp_json_encode(
					array(
						'deployment_attempt_id'   => 9,
						'deployment_package_slug' => 'failing-theme',
						'deployment_source'       => 'webhook',
						'deployment_state'        => 'failed',
						'deployment_outcome'      => DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED,
						'deployment_resolved_at'  => null,
					)
				),
				'effect'           => 'none',
			),
		);

		// Missing update_themes capability registers nothing.
		$GLOBALS['ran_booster_repository_admin_capabilities']['update_themes'] = false;
		$rows_denied = new ManagedPluginFailureRows(
			$plugins,
			$make_monitor( $failure_rows ),
			null,
			$repo
		);
		$rows_denied->register_themes();
		self::assertSame( array(), $GLOBALS['ran_booster_background_failure_actions'] );

		// While the global DeploymentAdminPresenter banner is active/unacknowledged, skip the themes.php duplicate notice.
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options' => true,
			'update_themes'  => true,
		);
		$monitor = $make_monitor( $failure_rows );
		self::assertTrue( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );
		$rows_suppressed = new ManagedPluginFailureRows(
			$plugins,
			$monitor,
			null,
			$repo
		);
		$rows_suppressed->register_themes();
		self::assertSame(
			array(),
			$GLOBALS['ran_booster_background_failure_actions'],
			'No second notice stacks under the active global DeploymentAdminPresenter banner.'
		);

		// Once the global notice is acknowledged, the themes.php failure notice renders with safe links.
		$GLOBALS['ran_booster_repository_admin_user_meta'][17][ DeploymentAdminPresenter::USER_META_KEY ] = $monitor->fingerprint();
		self::assertFalse( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );
		$rows_single = new ManagedPluginFailureRows(
			$plugins,
			$monitor,
			null,
			$repo
		);
		$rows_single->register_themes();
		$registrations = $GLOBALS['ran_booster_background_failure_actions']['admin_notices'] ?? array();
		self::assertCount( 1, $registrations );

		ob_start();
		$registrations[0]['callback']();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-background-theme-failure-notice', $html );
		self::assertStringContainsString( 'RAN Booster update failed', $html );
		self::assertStringContainsString( 'Failing Theme', $html );
		self::assertStringContainsString( 'Git provider rejected', $html );
		self::assertStringContainsString( 'Review deployment', $html );
		self::assertStringContainsString( 'Replace credential', $html );
		self::assertStringContainsString( 'replace_credential=profile_theme', $html );
		self::assertStringNotContainsString( 'secret', strtolower( $html ) );

		// DISALLOW_FILE_MODS hides Replace credential while keeping Review deployment.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		ob_start();
		$registrations[0]['callback']();
		$locked = (string) ob_get_clean();
		self::assertStringContainsString( 'Review deployment</a>', $locked );
		self::assertStringNotContainsString( 'Replace credential</a>', $locked );
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );

		// A user with update_themes but without manage_options never gets the global banner, so themes.php renders the notice.
		$GLOBALS['ran_booster_background_failure_actions']    = array();
		$GLOBALS['ran_booster_repository_admin_user_meta']    = array();
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options' => false,
			'update_themes'  => true,
		);
		$rows_theme_updater                                   = new ManagedPluginFailureRows(
			$this->createStub( PluginRepository::class ),
			$monitor,
			null,
			$repo
		);
		$rows_theme_updater->register_themes();
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_actions']['admin_notices'] ?? array() );

		// Multisite hooks network_admin_notices instead of admin_notices.
		$GLOBALS['ran_booster_background_failure_actions'] = array();
		$GLOBALS['ran_booster_package_view_multisite']     = true;
		$rows_network                                      = new ManagedPluginFailureRows(
			$this->createStub( PluginRepository::class ),
			$monitor,
			null,
			$repo
		);
		$rows_network->register_themes();
		self::assertArrayNotHasKey( 'admin_notices', $GLOBALS['ran_booster_background_failure_actions'] );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_actions']['network_admin_notices'] ?? array() );
	}

	public function test_managed_themes_rows_show_active_parent_of_active_and_inactive_wordpress_badges(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$child_theme  = $this->managed_theme( 'child-theme', 'Child Theme' );
		$parent_theme = $this->managed_theme( 'parent-theme', 'Parent Theme' );
		$idle_theme   = $this->managed_theme( 'idle-theme', 'Idle Theme' );

		$GLOBALS['ran_booster_theme_parity_active_stylesheet'] = 'child-theme';
		$GLOBALS['ran_booster_theme_parity_active_template']   = 'parent-theme';

		$packages          = array( $child_theme, $parent_theme, $idle_theme );
		$package_view      = PackagePagePresenter::theme();
		$package_providers = array(
			array(
				'code'                => 'gh',
				'label'               => 'GitHub',
				'deploy'              => true,
				'credential_profiles' => array(),
			),
		);
		$package_activity  = array(
			'items'       => array(),
			'unavailable' => false,
		);
		$messages          = array();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		// Justified WordPress difference: no multi-theme enable/disable bulk actions.
		self::assertStringNotContainsString( 'value="activate-plugins"', $html );
		self::assertStringNotContainsString( 'value="deactivate-plugins"', $html );

		// Active child gets the stable badge and the active accent rows (primary + details = 2).
		self::assertSame( 2, substr_count( $html, 'ran-booster-package-row--wordpress-active' ) );
		self::assertSame( 3, substr_count( $html, '<dl class="ran-booster-repository-detail__facts">' ) );
		self::assertStringNotContainsString( 'ran-booster-package-row__details-grid', $html );
		self::assertMatchesRegularExpression( '/Child Theme[\s\S]*?ran-booster-package-row__wordpress-state">\s*<span class="ran-booster-package-row__state-label">WordPress<\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Active<\/span>/', $html );
		self::assertMatchesRegularExpression( '/Parent Theme[\s\S]*?ran-booster-package-row__wordpress-state">\s*<span class="ran-booster-package-row__state-label">WordPress<\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-informational-intent" data-ran-booster-badge data-ran-booster-badge-intent="informational">Parent of active<\/span>/', $html );
		self::assertMatchesRegularExpression( '/Idle Theme[\s\S]*?ran-booster-package-row__wordpress-state">\s*<span class="ran-booster-package-row__state-label">WordPress<\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Inactive<\/span>/', $html );

		// Standalone active theme (stylesheet === template) reports Active, never Parent of active.
		$GLOBALS['ran_booster_theme_parity_active_stylesheet'] = 'parent-theme';
		$GLOBALS['ran_booster_theme_parity_active_template']   = 'parent-theme';
		$packages = array( $parent_theme );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$solo = (string) ob_get_clean();
		self::assertStringContainsString( '>Active</span>', $solo );
		self::assertStringNotContainsString( 'Parent of active', $solo );
	}

	public function test_edit_theme_summary_uses_active_parent_of_active_and_inactive_wordpress_state(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => true,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);

		$render_edit = static function ( PackagePagePresenter $package_view, Theme|Plugin $package ) use ( $provider_settings ): string {
			self::assertNotSame( '', $package_view->get_type() );
			self::assertNotSame( '', $package->get_identifier() );
			$package_provider_settings = $provider_settings;
			$messages                  = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

			return (string) ob_get_clean();
		};

		$child_theme  = $this->managed_theme( 'child-theme', 'Child Theme' );
		$parent_theme = $this->managed_theme( 'parent-theme', 'Parent Theme' );
		$idle_theme   = $this->managed_theme( 'idle-theme', 'Idle Theme' );

		$GLOBALS['ran_booster_theme_parity_active_stylesheet'] = 'child-theme';
		$GLOBALS['ran_booster_theme_parity_active_template']   = 'parent-theme';
		$GLOBALS['ran_booster_test_capabilities']              = array(
			'manage_options'    => true,
			'switch_themes'     => true,
			'activate_plugins'  => true,
			'activate_plugin'   => true,
			'deactivate_plugin' => true,
		);

		$active_html = $render_edit( PackagePagePresenter::theme(), $child_theme );
		self::assertMatchesRegularExpression( '/WordPress state<\/p>\s*<p class="ran-booster-package-summary__value">Active<\/p>/', $active_html );
		self::assertStringNotContainsString( '>Enabled</p>', $active_html );
		self::assertStringNotContainsString( '>Disabled</p>', $active_html );
		self::assertStringNotContainsString( '>Activate theme</a>', $active_html );
		self::assertStringNotContainsString( '>Deactivate', $active_html );
		self::assertMatchesRegularExpression( '/href="https:\/\/example\.test\/wp-admin\/themes\.php\?search=Child%20Theme"[^>]*>.*?<span>Open WordPress Themes<\/span><\/a>/s', $active_html );

		$parent_html = $render_edit( PackagePagePresenter::theme(), $parent_theme );
		self::assertMatchesRegularExpression( '/WordPress state<\/p>\s*<p class="ran-booster-package-summary__value">Parent of active<\/p>/', $parent_html );
		self::assertStringNotContainsString( '>Enabled</p>', $parent_html );
		self::assertStringNotContainsString( '>Disabled</p>', $parent_html );
		self::assertStringContainsString( '>Activate theme</a>', $parent_html );

		$inactive_html = $render_edit( PackagePagePresenter::theme(), $idle_theme );
		self::assertMatchesRegularExpression( '/WordPress state<\/p>\s*<p class="ran-booster-package-summary__value">Inactive<\/p>/', $inactive_html );
		self::assertStringNotContainsString( '>Enabled</p>', $inactive_html );
		self::assertStringNotContainsString( '>Disabled</p>', $inactive_html );
		self::assertStringContainsString( '>Activate theme</a>', $inactive_html );

		// Standalone active theme (stylesheet === template) reports Active, never Parent of active.
		$GLOBALS['ran_booster_theme_parity_active_stylesheet'] = 'parent-theme';
		$GLOBALS['ran_booster_theme_parity_active_template']   = 'parent-theme';
		$solo_html = $render_edit( PackagePagePresenter::theme(), $parent_theme );
		self::assertMatchesRegularExpression( '/WordPress state<\/p>\s*<p class="ran-booster-package-summary__value">Active<\/p>/', $solo_html );
		self::assertStringNotContainsString( 'Parent of active', $solo_html );

		// Plugins use Active / Inactive WordPress state on Edit Plugin (#779 A).
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example Plugin',
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main', false ) );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );

		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'example/example.php' );
		$enabled_plugin_html                        = $render_edit( PackagePagePresenter::plugin(), $plugin );
		self::assertMatchesRegularExpression( '/WordPress state<\/p>\s*<p class="ran-booster-package-summary__value">Active<\/p>/', $enabled_plugin_html );
		self::assertStringContainsString( '>Deactivate in WordPress</a>', $enabled_plugin_html );
		self::assertStringNotContainsString( '>Activate in WordPress</a>', $enabled_plugin_html );
		self::assertMatchesRegularExpression( '/href="https:\/\/example\.test\/wp-admin\/plugins\.php\?s=Example%20Plugin"[^>]*>.*?<span>Open WordPress Plugins<\/span><\/a>/s', $enabled_plugin_html );

		$GLOBALS['ran_booster_bulk_active_plugins'] = array();
		$disabled_plugin_html                       = $render_edit( PackagePagePresenter::plugin(), $plugin );
		self::assertMatchesRegularExpression( '/WordPress state<\/p>\s*<p class="ran-booster-package-summary__value">Inactive<\/p>/', $disabled_plugin_html );
		self::assertStringContainsString( '>Activate in WordPress</a>', $disabled_plugin_html );
		self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $disabled_plugin_html );
	}

	public function test_theme_forms_and_documentation_use_theme_appropriate_copy_and_placeholders(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => true,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);

		$package_view              = PackagePagePresenter::theme();
		$package_provider_settings = $provider_settings;
		$explicit_provider         = true;
		$open_repository_picker    = false;
		$connect_identifier        = 'my-theme';
		$connect_repository        = 'Owner/my-theme';
		$messages                  = array();
		$connect_choices           = array(
			'choices' => array(
				array(
					'identifier'         => 'my-theme',
					'name'               => 'My Theme',
					'eligible'           => true,
					'reason'             => '',
					'provider'           => '',
					'repository'         => '',
					'suggest_provider'   => '',
					'suggest_repository' => '',
					'working_copy'       => '',
				),
			),
			'managed' => array(),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$theme_create = (string) ob_get_clean();

		self::assertStringContainsString( 'Connect an installed theme', $theme_create );
		self::assertMatchesRegularExpression( '/<option value="my-theme"[^>]* selected="selected">My Theme<\/option>/', $theme_create );
		self::assertStringContainsString( 'Which themes can be connected?', $theme_create );
		self::assertStringContainsString( 'placeholder="example/theme"', $theme_create );
		self::assertStringNotContainsString( 'example/plugin', $theme_create );
		self::assertStringNotContainsString( 'Connect an installed plugin', $theme_create );
		self::assertStringNotContainsString( 'Link an already installed theme', $theme_create );
		self::assertStringContainsString( 'Install New Theme', $theme_create );
		self::assertStringContainsString( 'Install theme', $theme_create );

		// Subdirectory field placeholder switches cleanly by package type.
		$subdirectory_value = '';
		$package_view       = PackagePagePresenter::plugin();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/subdirectory.php';
		$plugin_subdir = (string) ob_get_clean();
		self::assertStringContainsString( 'placeholder="example/plugin"', $plugin_subdir );

		$package_view = PackagePagePresenter::theme();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/subdirectory.php';
		$theme_subdir = (string) ob_get_clean();
		self::assertStringContainsString( 'placeholder="example/theme"', $theme_subdir );

		// Release documentation names both plugin and theme without "(or theme)".
		$controls = ( new \ReflectionClass( ReleaseManagementControls::class ) )->newInstanceWithoutConstructor();
		ob_start();
		$controls->render_documentation_content();
		$docs = (string) ob_get_clean();
		self::assertStringContainsString( 'Connect an installed plugin or Connect an installed theme', $docs );
		self::assertStringNotContainsString( 'Link an already installed', $docs );
		self::assertStringNotContainsString( 'plugin (or theme)', $docs );
	}

	private function register_installed_theme( string $stylesheet, string $version, string $update_uri, ?string $template = null ): void {
		$GLOBALS['ran_booster_wp_theme_stub_data'][ $stylesheet ]     = array(
			'template' => $template ?? $stylesheet,
			'headers'  => array(
				'Name'      => $stylesheet,
				'Version'   => $version,
				'UpdateURI' => $update_uri,
			),
			'exists'   => true,
			'errors'   => false,
		);
		$GLOBALS['ran_booster_theme_parity_installed'][ $stylesheet ] = new \WP_Theme( $stylesheet );
	}

	private function managed_theme( string $stylesheet, string $name ): Theme {
		$GLOBALS['ran_booster_wp_theme_stub_data'][ $stylesheet ] = array(
			'template' => $stylesheet,
			'headers'  => array(
				'Name'    => $name,
				'Version' => '1.0.0',
			),
			'exists'   => true,
			'errors'   => false,
		);
		$theme = Theme::from_wp_theme_object( new \WP_Theme( $stylesheet ) );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/' . $stylesheet, 'R_' . $stylesheet, 'main', false ) );
		$theme->set_source( PackageSource::BRANCH, 1 );
		$theme->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $theme;
	}

	private function booster( string $storage, bool $bitbucket = true ): Booster {
		$container = new CoreContainer();
		$container->bind(
			'RAN\\Storage\\Database',
			new class( $storage ) extends Database {
				public function __construct( private string $storage ) {
				}

				public function require_ready(): void {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'database';
					if ( 'unready' === $this->storage ) {
						throw new DatabaseCompatibilityFailure( 'test_failure' );
					}
				}
			}
		);
		$container->bind(
			'RAN\\Storage\\ThemeRepository',
			new class( $storage ) extends ThemeRepository {
				public function __construct( private string $storage ) {
				}

				/** @return array<string, Theme> */
				public function all_booster_themes(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'inventory';
					if ( 'damaged' === $this->storage ) {
						throw new \InvalidArgumentException( 'Damaged theme row.' );
					}

					return array(
						'managed-theme' => $this->theme( 'managed-theme' ),
						'Unresolved'    => $this->theme( 'unresolved' ),
					);
				}

				private function theme( string $stylesheet ): Theme {
					return ( new class() extends Theme {
						public function with_stylesheet( string $stylesheet ): Theme {
							$this->stylesheet = $stylesheet;

							return $this;
						}
					} )->with_stylesheet( $stylesheet );
				}
			}
		);
		$providers = array( 'gh' => new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		if ( $bitbucket ) {
			$providers['bb'] = new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace' );
		}
		$container->bind(
			ProviderRegistry::class,
			new class( $providers ) {
				/** @param array<string, ProviderMetadata> $providers */
				public function __construct( private array $providers ) {
				}

				/** @return array<string, ProviderMetadata> */
				public function metadata(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'providers';

					return $this->providers;
				}
			}
		);

		return new Booster( $container );
	}

	private function routing_dashboard(): RoutingDashboard {
		$db                = new class() extends Database {
			public function __construct() {
			}

			public function require_ready(): void {
			}
		};
		$provider_settings = new ProviderSettingsPresenter(
			new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader()
		);

		return new RoutingDashboard(
			$db,
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			$provider_settings,
			new TroubleshootingService(
				$this->createStub( LocalTroubleshootingService::class ),
				new ProviderRegistry()
			)
		);
	}

	/** @return array{hook: string, callback: callable, priority: int, accepted_args: int} */
	private function hook( string $name ): array {
		$hook = $this->hook_or_null( $name );
		self::assertNotNull( $hook );

		return $hook;
	}

	/** @return array{hook: string, callback: callable, priority: int, accepted_args: int}|null */
	private function hook_or_null( string $name ): ?array {
		foreach ( $GLOBALS['ran_booster_plugin_row_hooks'] as $hook ) {
			if ( $name === $hook['hook'] ) {
				return $hook;
			}
		}

		return null;
	}
}
