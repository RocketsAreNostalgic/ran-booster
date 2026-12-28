<?php
/**
 * Case-sensitive folder collision proofs for plugin and theme installs and links (#1512).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{Package, PackageOperation, PackageOperationService, PackageSource};
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentAttemptRepository, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentStorageFailure};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PackageStorageFailure, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Storage\StorageTestWpdb;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use Throwable;

/**
 * Regression proofs for issue #1512 across all three case-sensitive folder gaps
 * for both plugins and themes, with exact-case WordPress doubles emulating Linux ext4.
 */
final class CaseSensitiveFolderInstallAndLinkTest extends TestCase {

	use AssertsExceptions;

	private string $base;

	#[Before]
	protected function prepare_fixture(): void {
		$this->base = sys_get_temp_dir() . '/ran-booster-cs-gaps-' . bin2hex( random_bytes( 8 ) );
		foreach ( array( '/wp/wp-admin/includes', '/plugins', '/themes', '/secondary' ) as $directory ) {
			$this->make_dir( $directory, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Minimal WordPress include stub for PluginRepository.
		file_put_contents( $this->base . '/wp/wp-admin/includes/plugin.php', "<?php\n" );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress paths under the disposable test root.
		define( 'ABSPATH', $this->base . '/wp/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress paths under the disposable test root.
		define( 'WP_CONTENT_DIR', $this->base );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress paths under the disposable test root.
		define( 'WP_PLUGIN_DIR', $this->base . '/plugins' );

		require_once dirname( __DIR__ ) . '/Storage/StorageTestEnvironment.php';
		require_once __DIR__ . '/CaseSensitiveFolderWordPressFunctions.php';

		$this->reset_scenario_state();
	}

	#[After]
	protected function clean_fixture(): void {
		unset( $GLOBALS['wpdb'] );
		$this->remove_directory( $this->base );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fresh_install_and_already_managed_enforce_mixed_case_folder_boundaries(): void {
		// 1. Fresh install refuses an unmanaged mixed-case plugin or theme folder.
		$this->make_dir( '/plugins/My-Plugin' );
		$this->make_dir( '/secondary/My-Theme' );
		$GLOBALS['ran_booster_cs_theme_roots']['My-Theme'] = $this->base . '/secondary';
		$GLOBALS['ran_booster_cs_theme_roots_map']         = array( 'My-Theme' => '/secondary' );

		foreach ( array(
			'plugin' => array( 'owner/My-Plugin', 'R_plugin', 'my-plugin' ),
			'theme'  => array( 'owner/My-Theme', 'R_theme', 'my-theme' ),
		) as $type => [ $repository, $repository_id, $slug ] ) {
			$this->assert_install_target_fails(
				$type,
				$repository,
				$repository_id,
				$slug,
				DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS,
				'Fresh install must refuse an unmanaged mixed-case destination: ' . $type
			);
		}

		// 2. Frozen target and service report already-managed for mixed-case plugin and theme.
		$this->remove_directory( $this->base . '/secondary/My-Theme' );
		$this->reset_scenario_state();

		$this->make_dir( '/themes/My-Theme' );
		$GLOBALS['ran_booster_cs_plugins'] = array( 'My-Plugin/main.php' => $this->plugin_headers( 'My Plugin' ) );
		$GLOBALS['ran_booster_cs_themes']  = array( 'My-Theme' => new \WP_Theme( 'My-Theme' ) );
		$this->seed_managed_row( 1, 'My-Plugin/main.php', 'owner/My-Plugin', 'R_plugin' );
		$this->seed_managed_row( 2, 'My-Theme', 'owner/My-Theme', 'R_theme' );

		foreach ( array(
			'plugin' => array( 'owner/My-Plugin', 'R_plugin', 'my-plugin', 'My-Plugin', 'My-Plugin/main.php' ),
			'theme'  => array( 'owner/My-Theme', 'R_theme', 'my-theme', 'My-Theme', 'My-Theme' ),
		) as $type => [ $repository, $repository_id, $slug, $input_slug, $expected_id ] ) {
			$this->assert_install_target_fails(
				$type,
				$repository,
				$repository_id,
				$slug,
				DeploymentOutcome::CODE_ALREADY_MANAGED,
				'Matching managed mixed-case folder must report already_managed: ' . $type
			);

			$coordinator = $this->coordinator(
				result: array(
					'status'         => 'succeeded',
					'correlation_id' => str_repeat( 'a', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_ALREADY_MANAGED,
				)
			);
			$result      = $this->execute_install( $this->operation_service( $coordinator ), 'install-' . $type, $repository, $repository_id, $input_slug );
			self::assert_already_managed( $result, $expected_id, $type );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_linking_and_repeat_install_enforce_mixed_case_folder_boundaries(): void {
		// 1. Linking a second plugin or theme into a case-colliding managed folder is refused.
		$GLOBALS['ran_booster_cs_plugins'] = array(
			'my-plugin/main.php'  => $this->plugin_headers( 'Main Plugin' ),
			'My-Plugin/other.php' => $this->plugin_headers( 'Other Plugin' ),
		);
		$GLOBALS['ran_booster_cs_themes']  = array(
			'my-theme' => new \WP_Theme( 'my-theme' ),
			'My-Theme' => new \WP_Theme( 'My-Theme' ),
		);
		$this->seed_managed_row( 1, 'my-plugin/main.php', 'owner/my-plugin', 'R_plugin' );
		$this->seed_managed_row( 2, 'my-theme', 'owner/my-theme', 'R_theme' );

		$service = $this->operation_service( $this->coordinator() );
		/** @var \wpdb $wpdb */
		$wpdb = $GLOBALS['wpdb'];

		foreach ( array(
			'plugin case-colliding link' => array( 'install-plugin', 'owner/My-Plugin', 'R_other_plugin', 'My-Plugin', 'My-Plugin/other.php', 'Linking a second plugin into a case-colliding managed folder must be refused.' ),
			'theme case-colliding link'  => array( 'install-theme', 'owner/My-Theme', 'R_other_theme', 'My-Theme', 'My-Theme', 'Linking a theme whose folder collides in case with a managed theme must be refused.' ),
		) as $label => [ $action, $repository, $repository_id, $slug, $target_id, $message ] ) {
			$failure = self::assert_throws(
				PackageStorageFailure::class,
				fn () => $this->execute_install( $service, $action, $repository, $repository_id, $slug, true, $target_id ),
				$message
			);
			self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id(), $label );
		}

		self::assertCount( 2, $wpdb->rows );

		// Idempotent repeat link of the exact same managed plugin and theme still reports already-managed.
		foreach ( array(
			'plugin repeat link' => array( 'install-plugin', 'owner/my-plugin', 'R_plugin', 'my-plugin', 'my-plugin/main.php' ),
			'theme repeat link'  => array( 'install-theme', 'owner/my-theme', 'R_theme', 'my-theme', 'my-theme' ),
		) as $label => [ $action, $repository, $repository_id, $slug, $expected_id ] ) {
			$result = $this->execute_install( $service, $action, $repository, $repository_id, $slug, true, $expected_id );
			self::assert_already_managed( $result, $expected_id, $label );
		}

		// 2. Repeat install of managed mixed-case plugin or theme reports already-managed.
		$this->reset_scenario_state();
		$GLOBALS['ran_booster_cs_plugins'] = array(
			'My-Plugin/a.php'    => $this->plugin_headers( 'Sibling Plugin' ),
			'My-Plugin/main.php' => $this->plugin_headers( 'My Plugin' ),
		);
		$GLOBALS['ran_booster_cs_themes']  = array( 'My-Theme' => new \WP_Theme( 'My-Theme' ) );
		$this->seed_managed_row( 1, 'My-Plugin/main.php', 'owner/My-Plugin', 'R_plugin' );
		$this->seed_managed_row( 2, 'My-Theme', 'owner/My-Theme', 'R_theme' );

		// Confirm exact-spelling from_slug() contracts stay intact on case-sensitive hosts.
		self::assert_throws(
			PluginNotFound::class,
			static fn () => ( new PluginRepository() )->from_slug( 'my-plugin' ),
			'PluginRepository::from_slug() must remain exact-spelling.'
		);

		$repeat_service  = $this->operation_service( $this->coordinator( failure: DeploymentStorageFailure::folder_managed() ) );
		$same_repo_cases = array(
			'plugin repeat install' => array( 'install-plugin', 'owner/My-Plugin', 'R_plugin', 'My-Plugin', 'My-Plugin/main.php' ),
			'theme repeat install'  => array( 'install-theme', 'owner/My-Theme', 'R_theme', 'My-Theme', 'My-Theme' ),
		);

		// Same repository repeat installs resolve to already-managed for both plugin (including shared folder) and theme.
		foreach ( $same_repo_cases as $label => [ $action, $repository, $repository_id, $slug, $expected_id ] ) {
			self::assert_already_managed( $this->execute_install( $repeat_service, $action, $repository, $repository_id, $slug ), $expected_id, $label );
		}

		// Different repository repeat installs refuse with package_already_exists for both plugin and theme.
		foreach ( array(
			'plugin different repo' => array( 'install-plugin', 'owner/other-plugin', 'R_other_plugin', 'My-Plugin' ),
			'theme different repo'  => array( 'install-theme', 'owner/other-theme', 'R_other_theme', 'My-Theme' ),
		) as $label => [ $action, $repository, $repository_id, $slug ] ) {
			$result = $this->execute_install( $repeat_service, $action, $repository, $repository_id, $slug );
			self::assertSame( 'failed', $result['status'], $label );
			self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null, $label );
		}

		// Missing files on disk still fall back to package_already_exists rather than claiming already-managed.
		$GLOBALS['ran_booster_cs_plugins'] = array();
		$GLOBALS['ran_booster_cs_themes']  = array();
		foreach ( $same_repo_cases as $label => [ $action, $repository, $repository_id, $slug ] ) {
			$result = $this->execute_install( $repeat_service, $action, $repository, $repository_id, $slug );
			self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null, $label . ' (missing files)' );
		}
	}

	private function reset_scenario_state(): void {
		$GLOBALS['ran_booster_storage_test_options']          = array();
		$GLOBALS['ran_booster_storage_test_schema_unset']     = false;
		$GLOBALS['ran_booster_attempt_cache_deletes']         = array();
		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array();
		$GLOBALS['ran_booster_cs_plugins']                    = array();
		$GLOBALS['ran_booster_cs_themes']                     = array();
		$GLOBALS['ran_booster_wp_theme_stub_data']            = array();
		$GLOBALS['ran_booster_cs_theme_roots']                = array( '' => $this->base . '/themes' );
		$GLOBALS['ran_booster_cs_theme_roots_map']            = '/themes';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the database global with the isolated storage double for this process.
		$GLOBALS['wpdb'] = StorageTestWpdb::create();
	}

	private function make_dir( string $relative, bool $recursive = false ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated disposable test filesystem tree.
		mkdir( $this->base . $relative, 0700, $recursive );
	}

	private function assert_install_target_fails(
		string $type,
		string $repository,
		string $repository_id,
		string $slug,
		string $expected_outcome,
		string $message
	): void {
		$attempt_db = new AttemptRepositoryDatabase();
		$attempts   = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-05 00:00:00 UTC' ),
			static fn ( int $length ): string => str_repeat( 'a', $length ),
			$this->createStub( Database::class )
		);
		$attempt    = $attempts->admit_and_claim_manual(
			'install',
			$type,
			'gh',
			$repository_id,
			new DeploymentRequest( $repository, null, false, 'main', $slug, null, DeploymentPolicy::MANUAL, 7, 1048576 ),
			'main',
			PackageSource::BRANCH->value,
			0
		);
		$adapter    = new AdmittedBranchHostAdapter(
			$attempt,
			$attempts,
			new PluginRepository(),
			new ThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard(),
			$this->updater_lock()
		);
		$adapter->target();
		$failure = self::assert_throws( BranchFailure::class, static fn () => $adapter->read_target( 'locked' ), $message );
		self::assertSame( $expected_outcome, $failure->outcome, $type );
	}

	private function operation_service( DeploymentCoordinator $coordinator ): PackageOperationService {
		$plugins      = new PluginRepository();
		$themes       = new ThemeRepository();
		$updater_lock = $this->updater_lock();

		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $updater_lock ),
			$updater_lock,
			new RepositorySourceGuard()
		);
	}

	/**
	 * @param array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string}|null $result
	 */
	private function coordinator( ?array $result = null, ?Throwable $failure = null ): DeploymentCoordinator {
		return new class( $result, $failure ) extends DeploymentCoordinator {
			/**
			 * @param array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string}|null $result
			 */
			public function __construct(
				private ?array $result,
				private ?Throwable $failure
			) {
			}

			public function execute_manual( PackageOperation $operation ): array {
				unset( $operation );
				if ( null !== $this->failure ) {
					throw $this->failure;
				}

				return $this->result ?? array(
					'status'         => 'succeeded',
					'correlation_id' => str_repeat( 'a', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
				);
			}
		};
	}

	private function updater_lock(): WordPressUpdaterLock {
		return new class() extends WordPressUpdaterLock {
			public function __construct() {
			}

			public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
				unset( $owner_operation );
				return 'lock-token';
			}

			public function release( string $token ): bool {
				unset( $token );
				return true;
			}
		};
	}

	/** @return array<string, mixed> */
	private function execute_install(
		PackageOperationService $service,
		string $action,
		string $repository,
		string $repository_id,
		string $slug,
		bool $connect_existing = false,
		?string $link_identifier = null
	): array {
		return $service->execute(
			PackageOperation::from_input(
				$action,
				array(
					'provider'                            => 'gh',
					'repository'                          => $repository,
					'branch'                              => 'main',
					'provider_repository_id'              => $repository_id,
					'provider_repository_identity_source' => 'picker',
					'package_slug'                        => $slug,
					'deployment_policy'                   => DeploymentPolicy::MANUAL->value,
					'private'                             => '0',
				),
				$connect_existing,
				$link_identifier
			)
		);
	}

	private function seed_managed_row( int $type, string $identifier, string $repository, string $repository_id ): void {
		/** @var \wpdb $wpdb */
		$wpdb         = $GLOBALS['wpdb'];
		$wpdb->rows[] = array(
			'id'                     => count( $wpdb->rows ) + 1,
			'package'                => $identifier,
			'repository'             => $repository,
			'branch'                 => 'main',
			'package_type'           => $type,
			'provider'               => 'gh',
			'provider_repository_id' => $repository_id,
			'adoption_token'         => 'gh:' . $repository_id . ':11111111-1111-4111-8111-111111111111',
			'private'                => 0,
			'deployment_policy'      => DeploymentPolicy::MANUAL->value,
			'subdirectory'           => '',
			'credential_id'          => '',
			'source'                 => PackageSource::BRANCH->value,
			'source_revision'        => 1,
		);
	}

	/** @return array{Name:string,PluginURI:string,Version:string,Description:string,Author:string,AuthorURI:string,TextDomain:string,DomainPath:string,Network:bool,Title:string,AuthorName:string} */
	private function plugin_headers( string $name ): array {
		return array(
			'Name'        => $name,
			'PluginURI'   => 'https://example.test',
			'Version'     => '1.0.0',
			'Description' => 'Fixture plugin.',
			'Author'      => 'Example',
			'AuthorURI'   => 'https://example.test',
			'TextDomain'  => 'example',
			'DomainPath'  => '',
			'Network'     => false,
			'Title'       => $name,
			'AuthorName'  => 'Example',
		);
	}

	/** @param array<string, mixed> $result */
	private static function assert_already_managed( array $result, string $expected_id, string $message = '' ): void {
		self::assertSame( 'already-managed', $result['status'], $message );
		self::assertInstanceOf( Package::class, $result['package'] ?? null, $message );
		self::assertSame( $expected_id, $result['package']->get_identifier(), $message );
	}

	private function remove_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$entries = scandir( $directory );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $directory . '/' . $entry;
				if ( is_dir( $path ) && ! is_link( $path ) ) {
					$this->remove_directory( $path );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable test fixture files.
					unlink( $path );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable test fixture directories.
		rmdir( $directory );
	}
}
