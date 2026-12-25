<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\PluginRepository;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class BoosterPluginRowTest extends TestCase {

	private const EXPORT = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-export">Export settings before deleting</a>';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
		require_once __DIR__ . '/BoosterPluginRowRuntimeFunctions.php';
		$GLOBALS['ran_booster_plugin_row_hooks']             = array();
		$GLOBALS['ran_booster_plugin_row_capability_checks'] = array();
		$GLOBALS['ran_booster_plugin_row_capabilities']      = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'update_plugins'  => true,
		);
		$GLOBALS['ran_booster_plugin_row_multisite']         = false;
		$GLOBALS['ran_booster_plugin_row_basename']          = 'ran-booster/ran-booster.php';
		$GLOBALS['ran_booster_plugin_row_basename_inputs']   = array();
		$GLOBALS['ran_booster_plugin_row_admin_url_inputs']  = array();
		$GLOBALS['ran_booster_plugin_row_transient_reads']   = array();
		$GLOBALS['ran_booster_plugin_row_transients']        = array(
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
						'url'     => 'https://vendor.example/vendor-updated/',
						'package' => 'https://vendor.example/vendor-updated.zip',
					),
					'wporg-update/wporg-update.php'     => (object) array(
						'id'          => 'w.org/plugins/wporg-update',
						'slug'        => 'wporg-update',
						'plugin'      => 'wporg-update/wporg-update.php',
						'new_version' => '1.1',
						'url'         => 'https://wordpress.org/plugins/wporg-update/',
						'package'     => 'https://downloads.wordpress.org/plugin/wporg-update.1.1.zip',
					),
				),
				'no_update'    => array(
					'akismet/akismet.php' => (object) array(
						'id'          => 'w.org/plugins/akismet',
						'slug'        => 'akismet',
						'plugin'      => 'akismet/akismet.php',
						'new_version' => '5.0',
						'url'         => 'https://wordpress.org/plugins/akismet/',
						'package'     => '',
					),
				),
			),
		);
		$GLOBALS['ran_booster_plugin_row_reads']             = array();

		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function test_admin_init_only_registers_plugins_screen_hooks_and_reads_nothing(): void {
		$booster = $this->booster( 'ready' );

		$booster->register_plugin_action_links();

		self::assertSame(
			array( 'load-plugins.php', 'wp_ajax_search-plugins' ),
			array_column( $GLOBALS['ran_booster_plugin_row_hooks'], 'hook' ),
			'Other admin screens and AJAX requests run neither hook.'
		);
		self::assertSame( 0, $this->hook( 'wp_ajax_search-plugins' )['priority'], 'Live search renders rows after Core registers its handler.' );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_basename_inputs'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'] );
	}

	public function test_preparing_the_plugins_screen_reads_nothing_until_a_row_renders(): void {
		$booster = $this->booster( 'ready' );

		$booster->prepare_plugin_action_links();

		$filter = $this->hook( 'plugin_action_links' );
		self::assertSame( 4, $filter['accepted_args'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'] );

		$this->row( 'hand-built/hand-built.php' );
		$this->row( 'other/other.php' );
		self::assertSame( array( 'database', 'inventory', 'providers' ), $GLOBALS['ran_booster_plugin_row_reads'], 'One inventory read serves every row.' );
		self::assertSame( array( 'update_plugins' ), $GLOBALS['ran_booster_plugin_row_transient_reads'] );
	}

	public function test_export_link_survives_a_database_readiness_failure_and_keeps_existing_links(): void {
		$booster               = $this->booster( 'unready' );
		$booster->booster_path = '/arbitrary/checkout/';
		$booster->prepare_plugin_action_links();

		self::assertSame(
			array(
				'deactivate' => '<a href="https://example.test/keep">Keep existing link</a>',
				self::EXPORT,
			),
			$this->row( 'ran-booster/ran-booster.php', '', array( 'deactivate' => '<a href="https://example.test/keep">Keep existing link</a>' ) )
		);
		self::assertSame( array( '/arbitrary/checkout/ran-booster.php' ), $GLOBALS['ran_booster_plugin_row_basename_inputs'] );
		self::assertSame( array(), $this->row( 'managed/managed.php' ), 'An unknown inventory offers no Manage link.' );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', 'false' ), 'An unknown inventory cannot prove a plugin unmanaged.' );
	}

	public function test_a_damaged_inventory_offers_no_package_links(): void {
		$booster = $this->booster( 'damaged' );
		$booster->prepare_plugin_action_links();

		self::assertSame( array(), $this->row( 'managed/managed.php' ) );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', 'false' ) );
		self::assertSame( array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php' ) );
	}

	public function test_users_who_cannot_manage_booster_get_no_links_and_no_reads(): void {
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = false;
		$this->booster( 'ready' )->prepare_plugin_action_links();

		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_hooks'] );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );
	}

	/** @return array<string, array{0: string}> */
	public static function missing_plugin_connect_capability_provider(): array {
		return array(
			'missing install_plugins' => array( 'install_plugins' ),
			'missing update_plugins'  => array( 'update_plugins' ),
		);
	}

	#[DataProvider( 'missing_plugin_connect_capability_provider' )]
	public function test_users_with_manage_options_but_without_connect_capability_get_manage_and_export_but_no_connect( string $missing_capability ): void {
		$GLOBALS['ran_booster_plugin_row_capabilities'][ $missing_capability ] = false;
		$this->booster( 'ready' )->prepare_plugin_action_links();

		self::assertSame( array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php' ) );
		self::assertSame(
			array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=managed%2Fmanaged.php">Manage with Booster</a>' ),
			$this->row( 'managed/managed.php' )
		);
		self::assertSame( array(), $this->row( 'my-plugin/my-plugin.php', 'https://github.com/Owner/my-plugin' ), 'Rule 1 requires ' . $missing_capability . '.' );
		self::assertSame( array(), $this->row( 'private/private.php', 'false' ), 'Rule 2 requires ' . $missing_capability . '.' );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php' ), 'Rule 3 requires ' . $missing_capability . '.' );
		self::assertSame( array( 'database', 'inventory' ), $GLOBALS['ran_booster_plugin_row_reads'], 'Without ' . $missing_capability . ', providers are never read.' );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_transient_reads'], 'Without ' . $missing_capability . ', update_plugins is never read.' );
	}

	public function test_manage_with_booster_opens_the_plugins_own_settings(): void {
		$this->booster( 'ready' )->prepare_plugin_action_links();

		self::assertSame(
			array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=managed%2Fmanaged.php">Manage with Booster</a>' ),
			$this->row( 'managed/managed.php', 'https://github.com/owner/managed' )
		);
		self::assertSame(
			array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins">Manage with Booster</a>' ),
			$this->row( 'Unresolved/unresolved.php' ),
			'A package whose identity does not match its row falls back to the list.'
		);
	}

	public function test_multisite_links_use_the_network_admin_and_offer_no_connect_or_export(): void {
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$this->booster( 'ready' )->prepare_plugin_action_links();

		self::assertNull( $this->hook_or_null( 'plugin_action_links' ) );
		self::assertSame(
			array( '<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&amp;package=managed%2Fmanaged.php">Manage with Booster</a>' ),
			$this->row( 'managed/managed.php', '', array(), 'network_admin_plugin_action_links' )
		);
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', 'false', array(), 'network_admin_plugin_action_links' ), 'Booster cannot connect plugins on multisite yet.' );
		self::assertSame( array(), $this->row( 'ran-booster/ran-booster.php', '', array(), 'network_admin_plugin_action_links' ) );
	}

	public function test_connect_to_booster_follows_each_eligibility_rule(): void {
		$this->booster( 'ready' )->prepare_plugin_action_links();
		$connect = static fn ( string $query ): array => array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;' . $query . '">Connect to Booster</a>' );

		self::assertSame( $connect( 'connect=my-plugin%2Fmy-plugin.php&amp;provider=gh&amp;repository=Owner%2Fmy-plugin' ), $this->row( 'my-plugin/my-plugin.php', 'https://github.com/Owner/my-plugin' ), 'Rule 1 fills in the provider and repository.' );
		self::assertSame( $connect( 'connect=dot-repo%2Fdot-repo.php&amp;provider=gh&amp;repository=github%2F.github' ), $this->row( 'dot-repo/dot-repo.php', 'https://github.com/github/.github' ), 'Rule 1 accepts provider-valid dot-prefixed repository names.' );
		self::assertSame( $connect( 'connect=bb-plugin%2Fbb-plugin.php&amp;provider=bb&amp;repository=workspace%2Frepo' ), $this->row( 'bb-plugin/bb-plugin.php', 'https://bitbucket.org/workspace/repo' ), 'An active Bitbucket extension counts.' );
		self::assertSame( $connect( 'connect=private%2Fprivate.php' ), $this->row( 'private/private.php', 'false' ), 'Rule 2.' );
		self::assertSame( $connect( 'connect=hand-built%2Fhand-built.php' ), $this->row( 'hand-built/hand-built.php' ), 'Rule 3.' );
		self::assertSame( $connect( 'connect=no-version%2Fno-version.php' ), $this->row( 'no-version/no-version.php', '', array(), 'plugin_action_links', 'all', '' ), 'Rule 3 handles an omitted Version header when checked.' );
		self::assertSame( array(), $this->row( 'my-plugin/_bootstrap.php' ), 'Plugin basenames starting with underscore fail PluginFileIdentifier::is_valid().' );

		$long_folder = str_repeat( 'a', 101 );
		self::assertSame( $connect( 'connect=' . rawurlencode( $long_folder . '/main.php' ) ), $this->row( $long_folder . '/main.php', 'false' ), 'Folders over 100 chars within canonical bounds qualify.' );

		self::assertSame( array(), $this->row( 'newly-installed/newly-installed.php' ), 'A plugin absent from checked (e.g. failed HTTP check) gets no Rule 3 link.' );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php', '', array(), 'plugin_action_links', 'all', '2.0.0' ), 'A stale checked version gets no Rule 3 link.' );
		self::assertSame( array(), $this->row( 'akismet/akismet.php' ), 'Listed under WordPress.org no_update never gains a Plugins row Connect link.' );
		self::assertSame( array(), $this->row( 'wporg-update/wporg-update.php' ), 'Listed under WordPress.org response never gains a Plugins row Connect link.' );
		self::assertSame( array(), $this->row( 'akismet/akismet.php', 'false' ), 'Listed under no_update ignores Update URI: false.' );
		self::assertSame( array(), $this->row( 'akismet/akismet.php', 'https://github.com/owner/akismet' ), 'Listed under no_update ignores matching provider Update URI.' );
		self::assertSame( array(), $this->row( 'vendor-updated/vendor-updated.php' ), 'Listed under response.' );
		self::assertSame( array(), $this->row( 'vendor-updated/vendor-updated.php', 'false' ), 'Listed under response ignores Update URI: false.' );
		self::assertSame( array(), $this->row( 'vendor-updated/vendor-updated.php', 'https://github.com/owner/vendor' ), 'Listed under response ignores matching provider Update URI.' );
		self::assertSame( array(), $this->row( 'vendor/vendor.php', 'https://vendor.example/updates' ) );
		self::assertSame( array(), $this->row( 'wporg/wporg.php', 'https://wordpress.org/plugins/wporg/' ) );
		self::assertSame( array(), $this->row( 'hello.php', 'false' ), 'A single-file plugin.' );
		self::assertSame( array(), $this->row( 'deep/er/file.php', 'false' ) );
		self::assertSame( array(), $this->row( "my-plugin/bad\x80.php", 'false' ), 'Invalid UTF-8 filenames never receive Connect.' );
		self::assertSame( array(), $this->row( "my-plugin/bad\xFF.php", 'false' ), 'Invalid UTF-8 filenames never receive Connect.' );
		self::assertSame( array(), $this->row( 'mu-folder/mu.php', 'false', array(), 'plugin_action_links', 'mustuse' ) );
		self::assertSame( array(), $this->row( 'drop/advanced-cache.php', 'false', array(), 'plugin_action_links', 'dropins' ) );
		self::assertSame( array( self::EXPORT ), $this->row( 'ran-booster/ran-booster.php', 'false' ), 'Booster itself.' );
	}

	public function test_an_inactive_bitbucket_extension_and_a_missing_update_record_narrow_the_rules(): void {
		$GLOBALS['ran_booster_plugin_row_transients'] = array();
		$this->booster( 'ready', false )->prepare_plugin_action_links();

		self::assertSame( array(), $this->row( 'bb-plugin/bb-plugin.php', 'https://bitbucket.org/workspace/repo' ) );
		self::assertSame( array(), $this->row( 'hand-built/hand-built.php' ), 'Rule 3 waits for an update check.' );
		self::assertCount( 1, $this->row( 'private/private.php', 'false' ) );
		self::assertCount( 1, $this->row( 'my-plugin/my-plugin.php', 'https://github.com/owner/my-plugin' ) );
	}

	public function test_manage_and_connect_links_preserve_percent_and_entity_filenames_without_aliasing(): void {
		$this->booster( 'ready' )->prepare_plugin_action_links();

		$manage_pairs = array(
			'my-plugin/m%20ain.php' => 'my-plugin%2Fm%2520ain.php',
			'my-plugin/main.php'    => 'my-plugin%2Fmain.php',
		);
		foreach ( $manage_pairs as $file => $encoded ) {
			$links = $this->row( $file );
			self::assertSame(
				array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=' . $encoded . '">Manage with Booster</a>' ),
				$links,
				$file
			);
			self::assertSame( 1, preg_match( '/href="[^"]*\?([^"]+)"/', (string) $links[0], $match ) );
			parse_str( html_entity_decode( $match[1] ?? '', ENT_QUOTES, 'UTF-8' ), $query );
			self::assertSame( $file, $query['package'] ?? null );
		}

		$connect_pairs = array(
			'unmanaged/main.php'           => 'unmanaged%2Fmain.php',
			'unmanaged/v1.0_main-file.php' => 'unmanaged%2Fv1.0_main-file.php',
		);
		foreach ( $connect_pairs as $file => $encoded ) {
			$links = $this->row( $file, 'false' );
			self::assertSame(
				array( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;connect=' . $encoded . '">Connect to Booster</a>' ),
				$links,
				$file
			);
			self::assertSame( 1, preg_match( '/href="[^"]*\?([^"]+)"/', (string) $links[0], $match ) );
			parse_str( html_entity_decode( $match[1] ?? '', ENT_QUOTES, 'UTF-8' ), $query );
			self::assertSame( $file, $query['connect'] ?? null );
		}

		foreach ( array( 'unmanaged/m%20ain.php', 'unmanaged/a&amp;b.php', 'unmanaged/a&b.php' ) as $unsupported_file ) {
			self::assertSame( array(), $this->row( $unsupported_file, 'false' ), 'Unsupported plugin filename must not offer Connect: ' . $unsupported_file );
		}
	}

	/**
	 * @param array<int|string, string> $links
	 * @return mixed
	 */
	private function row( string $file, string $update_uri = '', array $links = array(), string $filter = 'plugin_action_links', string $context = 'all', ?string $version = '1.0.0' ) {
		$headers = array( 'UpdateURI' => $update_uri );
		if ( null !== $version ) {
			$headers['Version'] = $version;
		}

		return $this->hook( $filter )['callback']( $links, $file, $headers, $context );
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
			'RAN\\Storage\\PluginRepository',
			new class( $storage ) extends PluginRepository {
				public function __construct( private string $storage ) {
				}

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
					return ( new class() extends Plugin {
						public function with_file( string $file ): Plugin {
							$this->file = $file;

							return $this;
						}
					} )->with_file( $file );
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

	public function test_plugin_row_hook_doubles_leave_uninitialized_observer_globals_absent(): void {
		unset(
			$GLOBALS['ran_booster_plugin_row_hooks'],
			$GLOBALS['ran_booster_get_test_actions'],
			$GLOBALS['ran_booster_plugin_row_capability_checks']
		);

		$action = static function (): void {};
		$filter = static fn ( mixed $value ): mixed => $value;
		\RAN\add_action( 'admin_init', $action );
		\RAN\add_filter( 'plugin_action_links', $filter );
		\RAN\current_user_can( 'manage_options' );

		self::assertArrayNotHasKey( 'ran_booster_plugin_row_hooks', $GLOBALS );
		self::assertArrayNotHasKey( 'ran_booster_get_test_actions', $GLOBALS );
		self::assertArrayNotHasKey( 'ran_booster_plugin_row_capability_checks', $GLOBALS );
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
