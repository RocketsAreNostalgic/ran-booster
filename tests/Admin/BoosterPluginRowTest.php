<?php
/**
 * Process-isolated tests for native Plugins screen Manage, Connect, Export, and extension Settings row action links.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\{Booster, Plugin};
use RAN\Admin\{AdminAddOnRegistry, AdminAddOnTab, AdminTabRegistry, ProviderTabLinks};
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\{ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryProvider};
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\Storage\{Database, DatabaseCompatibilityFailure, PluginRepository};
use ReflectionMethod;

/** Verifies Plugins screen hook registration, lazy reads, capability gating, Connect rules, extension Settings deep-links, and filename encoding. */
final class BoosterPluginRowTest extends TestCase {
	private const string EXPORT     = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-export">Export settings before deleting</a>';
	private const string MANAGE_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins';
	private const string CREATE_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
		require_once __DIR__ . '/BoosterPluginRowRuntimeFunctions.php';
		$this->reset_row_state();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_hook_registration_lazy_reads_capability_gating_and_double_hygiene(): void {
		// admin_init only registers Plugins screen hooks and reads nothing.
		$this->booster( 'ready' )->register_plugin_action_links();
		self::assertSame( array( 'load-plugins.php', 'wp_ajax_search-plugins' ), array_column( $GLOBALS['ran_booster_plugin_row_hooks'], 'hook' ), 'Other admin screens and AJAX requests run neither hook.' );
		self::assertSame( 0, $this->hook( 'wp_ajax_search-plugins' )['priority'], 'Live search renders rows after Core registers its handler.' );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_basename_inputs'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'] );

		// Preparing the Plugins screen reads nothing until a row renders, then shares one read across rows.
		$this->reset_row_state();
		$this->booster( 'ready' )->prepare_plugin_action_links();
		self::assertSame( 4, $this->hook( 'plugin_action_links' )['accepted_args'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'] );
		$this->row( 'hand-built/hand-built.php' );
		$this->row( 'other/other.php' );
		self::assertSame( array( 'database', 'inventory', 'providers' ), $GLOBALS['ran_booster_plugin_row_reads'], 'One inventory read serves every row.' );
		self::assertSame( array( 'update_plugins' ), $GLOBALS['ran_booster_plugin_row_transient_reads'] );

		// Users without manage_options get no hooks and no reads.
		$this->reset_row_state();
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = false;
		$this->booster( 'ready' )->prepare_plugin_action_links();
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_hooks'] );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );

		// Users with manage_options but missing install_plugins or update_plugins get Manage + Export only.
		foreach ( array( 'install_plugins', 'update_plugins' ) as $missing_capability ) {
			$this->reset_row_state();
			$GLOBALS['ran_booster_plugin_row_capabilities'][ $missing_capability ] = false;
			$this->booster( 'ready' )->prepare_plugin_action_links();

			self::assertSame( array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php' ), $missing_capability );
			self::assertSame( array( self::link( self::MANAGE_URL . '&amp;package=managed%2Fmanaged.php', 'Manage with Booster' ) ), $this->row( 'managed/managed.php' ), $missing_capability );
			self::assertSame( array(), $this->row( 'my-plugin/my-plugin.php', 'https://github.com/Owner/my-plugin' ), 'Rule 1 requires ' . $missing_capability . '.' );
			self::assertSame( array(), $this->row( 'private/private.php', 'false' ), 'Rule 2 requires ' . $missing_capability . '.' );
			self::assertSame( array(), $this->row( 'hand-built/hand-built.php' ), 'Rule 3 requires ' . $missing_capability . '.' );
			self::assertSame( array( 'database', 'inventory' ), $GLOBALS['ran_booster_plugin_row_reads'], 'Without ' . $missing_capability . ', providers are never read.' );
			self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'], 'Without ' . $missing_capability . ', update_plugins is never read.' );
		}

		// Plugin row hook doubles leave uninitialized observer globals absent.
		unset( $GLOBALS['ran_booster_plugin_row_hooks'], $GLOBALS['ran_booster_get_test_actions'], $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		\RAN\add_action( 'admin_init', static function (): void {} );
		\RAN\add_filter( 'plugin_action_links', static fn ( mixed $value ): mixed => $value );
		\RAN\current_user_can( 'manage_options' );
		self::assertArrayNotHasKey( 'ran_booster_plugin_row_hooks', $GLOBALS );
		self::assertArrayNotHasKey( 'ran_booster_get_test_actions', $GLOBALS );
		self::assertArrayNotHasKey( 'ran_booster_plugin_row_capability_checks', $GLOBALS );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_storage_failures_manage_links_and_multisite_boundaries(): void {
		// Export link survives database readiness failure and preserves existing links.
		$booster               = $this->booster( 'unready' );
		$booster->booster_path = '/arbitrary/checkout/';
		$booster->prepare_plugin_action_links();
		$existing = array( 'deactivate' => '<a href="https://example.test/keep">Keep existing link</a>' );
		self::assertSame( $existing + array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php', '', $existing ) );
		self::assertSame( array( '/arbitrary/checkout/ran-booster.php' ), $GLOBALS['ran_booster_plugin_row_basename_inputs'] );
		self::assertSame( array(), $this->row( 'managed/managed.php' ), 'An unknown inventory offers no Manage link.' );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', 'false' ), 'An unknown inventory cannot prove a plugin unmanaged.' );

		// Damaged inventory offers no package links while preserving Export.
		$this->reset_row_state();
		$this->booster( 'damaged' )->prepare_plugin_action_links();
		self::assertSame( array(), $this->row( 'managed/managed.php' ) );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', 'false' ) );
		self::assertSame( array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php' ) );

		// Manage with Booster opens the plugin's own settings or falls back to the list on mismatch.
		$this->reset_row_state();
		$this->booster( 'ready' )->prepare_plugin_action_links();
		self::assertSame( array( self::link( self::MANAGE_URL . '&amp;package=managed%2Fmanaged.php', 'Manage with Booster' ) ), $this->row( 'managed/managed.php', 'https://github.com/owner/managed' ) );
		self::assertSame( array( self::link( self::MANAGE_URL, 'Manage with Booster' ) ), $this->row( 'Unresolved/unresolved.php' ), 'A package whose identity does not match its row falls back to the list.' );

		// Multisite links use network admin and offer no Connect or Export.
		$this->reset_row_state();
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$this->booster( 'ready' )->prepare_plugin_action_links();
		self::assertNull( $this->hook_or_null( 'plugin_action_links' ) );
		self::assertSame(
			array( self::link( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&amp;package=managed%2Fmanaged.php', 'Manage with Booster' ) ),
			$this->row( 'managed/managed.php', '', array(), 'network_admin_plugin_action_links' )
		);
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', 'false', array(), 'network_admin_plugin_action_links' ), 'Booster cannot connect plugins on multisite yet.' );
		self::assertSame( array(), $this->row( 'ran-booster/ran-booster.php', '', array(), 'network_admin_plugin_action_links' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_connect_eligibility_provider_narrowing_and_filename_encoding(): void {
		$this->booster( 'ready' )->prepare_plugin_action_links();
		$long_folder = str_repeat( 'a', 101 );

		$eligible = array(
			'Rule 1 provider/repo'   => array( 'my-plugin/my-plugin.php', 'https://github.com/Owner/my-plugin', '1.0.0', 'connect=my-plugin%2Fmy-plugin.php&amp;provider=gh&amp;repository=Owner%2Fmy-plugin' ),
			'Rule 1 dot-prefix repo' => array( 'dot-repo/dot-repo.php', 'https://github.com/github/.github', '1.0.0', 'connect=dot-repo%2Fdot-repo.php&amp;provider=gh&amp;repository=github%2F.github' ),
			'Active Bitbucket ext'   => array( 'bb-plugin/bb-plugin.php', 'https://bitbucket.org/workspace/repo', '1.0.0', 'connect=bb-plugin%2Fbb-plugin.php&amp;provider=bb&amp;repository=workspace%2Frepo' ),
			'Rule 2'                 => array( 'private/private.php', 'false', '1.0.0', 'connect=private%2Fprivate.php' ),
			'Rule 3'                 => array( 'hand-built/hand-built.php', '', '1.0.0', 'connect=hand-built%2Fhand-built.php' ),
			'Rule 3 empty version'   => array( 'no-version/no-version.php', '', '', 'connect=no-version%2Fno-version.php' ),
			'Long folder name'       => array( $long_folder . '/main.php', 'false', '1.0.0', 'connect=' . rawurlencode( $long_folder . '/main.php' ) ),
		);
		foreach ( $eligible as $reason => [$file, $update_uri, $version, $query] ) {
			self::assertSame( array( self::link( self::CREATE_URL . '&amp;' . $query, 'Connect to Booster' ) ), $this->row( $file, $update_uri, array(), 'plugin_action_links', 'all', $version ), $reason );
		}

		$ineligible = array(
			'underscore basename'    => array( 'my-plugin/_bootstrap.php', '', 'all', '1.0.0' ),
			'absent from checked'    => array( 'newly-installed/newly-installed.php', '', 'all', '1.0.0' ),
			'stale checked version'  => array( 'hand-built/hand-built.php', '', 'all', '2.0.0' ),
			'wp.org no_update'       => array( 'akismet/akismet.php', '', 'all', '1.0.0' ),
			'wp.org response'        => array( 'wporg-update/wporg-update.php', '', 'all', '1.0.0' ),
			'no_update false uri'    => array( 'akismet/akismet.php', 'false', 'all', '1.0.0' ),
			'no_update provider uri' => array( 'akismet/akismet.php', 'https://github.com/owner/akismet', 'all', '1.0.0' ),
			'vendor response'        => array( 'vendor-updated/vendor-updated.php', '', 'all', '1.0.0' ),
			'response false uri'     => array( 'vendor-updated/vendor-updated.php', 'false', 'all', '1.0.0' ),
			'response provider uri'  => array( 'vendor-updated/vendor-updated.php', 'https://github.com/owner/vendor', 'all', '1.0.0' ),
			'third-party update uri' => array( 'vendor/vendor.php', 'https://vendor.example/updates', 'all', '1.0.0' ),
			'wp.org update uri'      => array( 'wporg/wporg.php', 'https://wordpress.org/plugins/wporg/', 'all', '1.0.0' ),
			'single-file plugin'     => array( 'hello.php', 'false', 'all', '1.0.0' ),
			'nested plugin path'     => array( 'deep/er/file.php', 'false', 'all', '1.0.0' ),
			'invalid utf8 0x80'      => array( "my-plugin/bad\x80.php", 'false', 'all', '1.0.0' ),
			'invalid utf8 0xFF'      => array( "my-plugin/bad\xFF.php", 'false', 'all', '1.0.0' ),
			'mustuse context'        => array( 'mu-folder/mu.php', 'false', 'mustuse', '1.0.0' ),
			'dropins context'        => array( 'drop/advanced-cache.php', 'false', 'dropins', '1.0.0' ),
		);
		foreach ( $ineligible as $reason => [$file, $update_uri, $context, $version] ) {
			self::assertSame( array(), $this->row( $file, $update_uri, array(), 'plugin_action_links', $context, $version ), $reason );
		}
		self::assertSame( array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php', 'false' ), 'Booster itself.' );

		// Percent and entity filenames preserve exact decoding without aliasing.
		$this->assert_decoded_link( 'my-plugin/m%20ain.php', '', self::MANAGE_URL, 'package', 'my-plugin%2Fm%2520ain.php', 'Manage with Booster' );
		$this->assert_decoded_link( 'my-plugin/main.php', '', self::MANAGE_URL, 'package', 'my-plugin%2Fmain.php', 'Manage with Booster' );
		$this->assert_decoded_link( 'unmanaged/main.php', 'false', self::CREATE_URL, 'connect', 'unmanaged%2Fmain.php', 'Connect to Booster' );
		$this->assert_decoded_link( 'unmanaged/v1.0_main-file.php', 'false', self::CREATE_URL, 'connect', 'unmanaged%2Fv1.0_main-file.php', 'Connect to Booster' );
		foreach ( array( 'unmanaged/m%20ain.php', 'unmanaged/a&amp;b.php', 'unmanaged/a&b.php' ) as $unsupported_file ) {
			self::assertSame( array(), $this->row( $unsupported_file, 'false' ), 'Unsupported plugin filename: ' . $unsupported_file );
		}

		// Inactive Bitbucket extension and missing update_plugins transient narrow the rules.
		$this->reset_row_state();
		$GLOBALS['ran_booster_plugin_row_transients'] = array();
		$this->booster( 'ready', false )->prepare_plugin_action_links();
		self::assertSame( array(), $this->row( 'bb-plugin/bb-plugin.php', 'https://bitbucket.org/workspace/repo' ), 'inactive bitbucket' );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php' ), 'Rule 3 waits for an update check.' );
		self::assertCount( 1, $this->row( 'private/private.php', 'false' ), 'Rule 2 without transient' );
		self::assertCount( 1, $this->row( 'my-plugin/my-plugin.php', 'https://github.com/owner/my-plugin' ), 'Rule 1 without transient' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_listed_extensions_block_connect_and_render_capability_gated_active_settings_links(): void {
		$bitbucket = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$migrator  = 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php';
		$activate  = array(
			'activate' => '<a href="https://example.test/wp-admin/plugins.php?action=activate">Activate</a>',
			'delete'   => '<a href="https://example.test/wp-admin/plugins.php?action=delete">Delete</a>',
		);
		$deact     = array(
			'deactivate' => '<a href="https://example.test/wp-admin/plugins.php?action=deactivate">Deactivate</a>',
		);

		// Inactive listed extensions show native links only, never Connect to Booster or Settings, and perform zero inventory reads.
		$this->booster( 'ready' )->prepare_plugin_action_links();
		foreach ( array(
			array( $bitbucket, 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket' ),
			array( $bitbucket, 'false' ),
			array( $bitbucket, '' ),
			array( $migrator, 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator' ),
			array( $migrator, 'false' ),
			array( 'RAN-Booster-Bitbucket/ran-booster-bitbucket.php', 'false' ),
			array( 'ran-booster-bitbucket/other.php', 'false' ),
			array( 'RAN-Booster-WP-Pusher-Migrator/other.php', 'false' ),
		) as [ $file, $update_uri ] ) {
			self::assertSame( $activate, $this->row( $file, $update_uri, $activate ), 'Inactive extension must never show Connect or Settings: ' . $file );
		}
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'], 'Listed extension rows must not read package storage.' );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'], 'Listed extension rows must not read update_plugins.' );

		// Auto-update column leaves listed extensions untouched without reading inventory.
		self::assertSame( '<span class="auto-update">Native</span>', $this->hook( 'plugin_auto_update_setting_html' )['callback']( '<span class="auto-update">Native</span>', $bitbucket ) );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );

		// Active listed extensions on single-site receive a deep-linked Settings action link and no Connect link, even when storage is unready.
		$this->reset_row_state();
		$GLOBALS['ran_booster_plugin_row_active_plugins'] = array( $bitbucket, $migrator );
		$this->booster( 'unready' )->prepare_plugin_action_links();
		self::assertSame(
			array(
				'settings'   => '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=bb" aria-label="Settings for RAN Booster for Bitbucket Cloud">Settings</a>',
				'deactivate' => $deact['deactivate'],
			),
			$this->row( $bitbucket, 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket', $deact )
		);
		self::assertSame(
			array(
				'settings'   => '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher" aria-label="Settings for RAN Booster Migrator for WP Pusher">Settings</a>',
				'deactivate' => $deact['deactivate'],
			),
			$this->row( $migrator, 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator', $deact )
		);
		self::assertContains( 'admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher', $GLOBALS['ran_booster_plugin_row_admin_url_inputs'] );
		// Preserve an existing settings link without duplicating.
		$custom_settings = array( 'settings' => '<a href="https://example.test/custom">Custom</a>' ) + $deact;
		self::assertSame( $custom_settings, $this->row( $bitbucket, 'false', $custom_settings ) );

		// Users lacking manage_options never receive Settings even if the filter callback is invoked directly.
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = false;
		self::assertSame( $deact, $this->row( $bitbucket, 'false', $deact ) );
		self::assertSame( $deact, $this->row( $migrator, 'false', $deact ) );

		// Multisite network admin gates Settings on network activation and manage_network_options, using network_admin_url().
		$this->reset_row_state();
		$GLOBALS['ran_booster_plugin_row_multisite']                              = true;
		$GLOBALS['ran_booster_plugin_row_active_plugins']                         = array( $bitbucket, $migrator );
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_network_options'] = true;
		$this->booster( 'ready' )->prepare_plugin_action_links();
		// Site-only active (not network-active) omits Settings on network/plugins.php.
		self::assertSame( $activate, $this->row( $bitbucket, 'false', $activate, 'network_admin_plugin_action_links' ) );
		self::assertSame( $activate, $this->row( $migrator, 'false', $activate, 'network_admin_plugin_action_links' ) );

		// Network-active extensions receive network_admin_url() Settings links.
		$GLOBALS['ran_booster_plugin_row_network_active_plugins'] = array( $bitbucket, $migrator );
		self::assertSame(
			array(
				'settings'   => '<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=bb" aria-label="Settings for RAN Booster for Bitbucket Cloud">Settings</a>',
				'deactivate' => $deact['deactivate'],
			),
			$this->row( $bitbucket, 'false', $deact, 'network_admin_plugin_action_links' )
		);
		self::assertSame(
			array(
				'settings'   => '<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher" aria-label="Settings for RAN Booster Migrator for WP Pusher">Settings</a>',
				'deactivate' => $deact['deactivate'],
			),
			$this->row( $migrator, 'false', $deact, 'network_admin_plugin_action_links' )
		);

		// Missing manage_network_options on Multisite omits Settings.
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_network_options'] = false;
		self::assertSame( $deact, $this->row( $bitbucket, 'false', $deact, 'network_admin_plugin_action_links' ) );
		self::assertSame( $deact, $this->row( $migrator, 'false', $deact, 'network_admin_plugin_action_links' ) );

		// Active provider extension whose provider tab failed registration (e.g. API skew) omits Settings cleanly while keeping Connect blocked.
		$this->reset_row_state();
		$GLOBALS['ran_booster_plugin_row_active_plugins'] = array( $bitbucket, $migrator );
		$this->booster( 'ready', false )->prepare_plugin_action_links();
		self::assertSame( $deact, $this->row( $bitbucket, 'false', $deact ), 'Unregistered provider tab must omit Settings link.' );
		self::assertSame(
			array(
				'settings'   => '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher" aria-label="Settings for RAN Booster Migrator for WP Pusher">Settings</a>',
				'deactivate' => $deact['deactivate'],
			),
			$this->row( $migrator, 'false', $deact ),
			'Migrator Settings link remains available when Bitbucket provider tab is absent.'
		);
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'], 'Provider tab verification must perform zero storage reads.' );
	}

	/**
	 * Verify the extension_settings_action_link() / extension_settings_path() AdminAddOnRegistry fallback directly.
	 *
	 * Booster::extension_declarations() currently contains provider and migrator entries only (both covered end-to-end
	 * through filter_plugin_action_links() above), so this test locks in the add-on tab resolution contract directly.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_extension_settings_action_link_helper_deep_links_add_on_tab_fallback(): void {
		$addon_plugin    = 'ran-booster-sample-addon/ran-booster-sample-addon.php';
		$addon_extension = array(
			'id'     => 'ran-booster-sample-addon',
			'title'  => 'RAN Booster Sample Add-on',
			'plugin' => $addon_plugin,
		);
		$add_ons         = new AdminAddOnRegistry( AdminAddOnRegistry::API_VERSION );
		$add_ons->register( new AdminAddOnTab( 'ran-booster-sample-addon', 'sample-tab', 'Sample Add-on', static function (): void {} ) );
		$add_ons->seal();
		$addon_booster = $this->booster( 'unready', true, $add_ons );
		$settings_link = new ReflectionMethod( Booster::class, 'extension_settings_action_link' );

		self::assertNull( $settings_link->invoke( $addon_booster, $addon_extension, $addon_plugin ), 'Inactive add-on tab extension must omit Settings link.' );
		$GLOBALS['ran_booster_plugin_row_active_plugins'] = array( $addon_plugin );
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=sample-tab" aria-label="Settings for RAN Booster Sample Add-on">Settings</a>',
			$settings_link->invoke( $addon_booster, $addon_extension, $addon_plugin )
		);
		self::assertNull(
			$settings_link->invoke(
				$addon_booster,
				array(
					'id'    => 'ran-booster-unregistered',
					'title' => 'Unregistered Add-on',
				),
				$addon_plugin
			),
			'Add-on without a registered tab must omit Settings link.'
		);

		$GLOBALS['ran_booster_plugin_row_multisite']                              = true;
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_network_options'] = true;
		$GLOBALS['ran_booster_plugin_row_network_active_plugins']                 = array( $addon_plugin );
		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=sample-tab" aria-label="Settings for RAN Booster Sample Add-on">Settings</a>',
			$settings_link->invoke( $addon_booster, $addon_extension, $addon_plugin )
		);
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'], 'Add-on tab resolution must perform zero storage reads.' );
	}

	private function assert_decoded_link( string $file, string $update_uri, string $base_url, string $param, string $encoded, string $label ): void {
		$links = $this->row( $file, $update_uri );
		self::assertSame( array( self::link( $base_url . '&amp;' . $param . '=' . $encoded, $label ) ), $links, $file );
		self::assertSame( 1, preg_match( '/href="[^"]*\?([^"]+)"/', (string) $links[0], $match ), $file );
		parse_str( html_entity_decode( $match[1] ?? '', ENT_QUOTES, 'UTF-8' ), $query );
		self::assertSame( $file, $query[ $param ] ?? null, $file );
	}

	private static function link( string $href, string $label ): string {
		return '<a href="' . $href . '">' . $label . '</a>';
	}

	private static function wporg_entry( string $slug, string $version, string $package = '' ): object {
		return (object) array(
			'id'          => 'w.org/plugins/' . $slug,
			'plugin'      => $slug . '/' . $slug . '.php',
			'new_version' => $version,
			'url'         => 'https://wordpress.org/plugins/' . $slug . '/',
			'package'     => $package,
		);
	}

	private function reset_row_state(): void {
		$GLOBALS['ran_booster_plugin_row_hooks']                  = array();
		$GLOBALS['ran_booster_plugin_row_capability_checks']      = array();
		$GLOBALS['ran_booster_plugin_row_capabilities']           = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'update_plugins'  => true,
		);
		$GLOBALS['ran_booster_plugin_row_multisite']              = false;
		$GLOBALS['ran_booster_plugin_row_active_plugins']         = array();
		$GLOBALS['ran_booster_plugin_row_network_active_plugins'] = array();
		$GLOBALS['ran_booster_plugin_row_basename']               = 'ran-booster/ran-booster.php';
		$GLOBALS['ran_booster_plugin_row_basename_inputs']        = array();
		$GLOBALS['ran_booster_plugin_row_admin_url_inputs']       = array();
		$GLOBALS['ran_booster_plugin_row_transient_reads']        = array();
		$GLOBALS['ran_booster_plugin_row_transients']             = array(
			'update_plugins' => (object) array(
				'last_checked' => 1764806400,
				'checked'      => array(
					'hand-built/hand-built.php'         => '1.0.0',
					'no-version/no-version.php'         => '',
					'other/other.php'                   => '1.0.0',
					'my-plugin/_bootstrap.php'          => '1.0.0',
					'akismet/akismet.php'               => '5.0',
					'wporg-update/wporg-update.php'     => '1.0',
					'vendor-updated/vendor-updated.php' => '1.0',
				),
				'response'     => array(
					'vendor-updated/vendor-updated.php' => (object) array(
						'url'     => 'https://vendor.example/v/',
						'package' => 'https://vendor.example/v.zip',
					),
					'wporg-update/wporg-update.php'     => self::wporg_entry( 'wporg-update', '1.1', 'https://downloads.wordpress.org/plugin/wporg-update.1.1.zip' ),
				),
				'no_update'    => array( 'akismet/akismet.php' => self::wporg_entry( 'akismet', '5.0' ) ),
			),
		);
		$GLOBALS['ran_booster_plugin_row_reads']                  = array();

		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * @param array<int|string, string> $links
	 * @return mixed
	 */
	private function row( string $file, string $update_uri = '', array $links = array(), string $filter = 'plugin_action_links', string $context = 'all', ?string $version = '1.0.0' ) {
		$headers = array( 'UpdateURI' => $update_uri ) + ( null !== $version ? array( 'Version' => $version ) : array() );

		return $this->hook( $filter )['callback']( $links, $file, $headers, $context );
	}

	private function booster( string $storage, bool $bitbucket = true, ?AdminAddOnRegistry $add_ons = null ): Booster {
		$container = new CoreContainer();
		$container->bind(
			Database::class,
			new class( $storage ) extends Database {
				public function __construct( private string $storage ) {}

				public function require_ready(): void {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'database';
					if ( 'unready' === $this->storage ) {
						throw new DatabaseCompatibilityFailure( 'test_failure' );
					}
				}
			}
		);
		$container->bind(
			PluginRepository::class,
			new class( $storage ) extends PluginRepository {
				public function __construct( private string $storage ) {}

				public function all_booster_plugins(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'inventory';
					if ( 'damaged' === $this->storage ) {
						throw new \InvalidArgumentException( 'Damaged package row.' );
					}

					return array(
						'managed/managed.php'       => $this->plugin( 'managed/managed.php' ),
						'Unresolved/unresolved.php' => $this->plugin( 'unresolved/unresolved.php' ),
						'my-plugin/m%20ain.php'     => $this->plugin( 'my-plugin/m%20ain.php' ),
						'my-plugin/main.php'        => $this->plugin( 'my-plugin/main.php' ),
					);
				}

				private function plugin( string $file ): Plugin {
					return new class( $file ) extends Plugin {
						public function __construct( string $file = '' ) {
							$this->file = $file;
						}
					};
				}
			}
		);
		$admin_metadata = new ProviderAdminMetadata( array(), array() );
		$providers      = array( 'gh' => new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', $admin_metadata ) );
		if ( $bitbucket ) {
			$providers['bb'] = new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace', $admin_metadata );
		}
		$container->bind(
			ProviderRegistry::class,
			new class( $providers ) {
				/** @param array<string, ProviderMetadata> $providers */
				public function __construct( private array $providers ) {}

				/** @return array<string, ProviderMetadata> */
				public function metadata(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'providers';

					return $this->providers;
				}
			}
		);

		$tab_providers = array();
		foreach ( $providers as $metadata ) {
			$provider = $this->createStub( RepositoryProvider::class );
			$provider->method( 'get_metadata' )->willReturn( $metadata );
			$tab_providers[] = $provider;
		}
		$tab_registry = new AdminTabRegistry( new ProviderRegistry( $tab_providers ) );
		$container->bind(
			ProviderTabLinks::class,
			new ProviderTabLinks( static fn (): AdminTabRegistry => $tab_registry )
		);
		if ( null !== $add_ons ) {
			$container->bind( AdminAddOnRegistry::class, $add_ons );
		}

		return new Booster( $container );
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
