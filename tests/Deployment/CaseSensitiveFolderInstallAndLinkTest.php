<?php
/**
 * Case-sensitive folder collision proofs for plugin and theme installs and links (#1512).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
use PHPUnit\Framework\{AssertionFailedError, TestCase};
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use RAN\{Package, PackageOperation, PackageOperationService, PackageSource};
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentAttemptRepository, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentStorageFailure};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PackageStorageFailure, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Storage\StorageTestWpdb;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use Throwable;

/**
 * Regression proofs for issue #1512 across all three case-sensitive folder gaps
 * for both plugins and themes, with exact-case WordPress doubles emulating Linux ext4.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class CaseSensitiveFolderInstallAndLinkTest extends TestCase {

	private string $base;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->base = sys_get_temp_dir() . '/ran-booster-cs-gaps-' . bin2hex( random_bytes( 8 ) );
		foreach ( array( '/wp/wp-admin/includes', '/plugins', '/themes', '/secondary' ) as $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated disposable test filesystem tree.
			mkdir( $this->base . $directory, 0700, true );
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

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->remove_directory( $this->base );
	}

	public function test_fresh_install_refuses_an_unmanaged_mixed_case_plugin_or_theme_folder(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Unmanaged mixed-case plugin folder on disk.
		mkdir( $this->base . '/plugins/My-Plugin', 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Unmanaged mixed-case theme folder in secondary root.
		mkdir( $this->base . '/secondary/My-Theme', 0700 );
		$GLOBALS['ran_booster_cs_theme_roots']['My-Theme'] = $this->base . '/secondary';
		$GLOBALS['ran_booster_cs_theme_roots_map']         = array( 'My-Theme' => '/secondary' );

		foreach ( array(
			'plugin' => array( 'owner/My-Plugin', 'R_plugin', 'my-plugin' ),
			'theme'  => array( 'owner/My-Theme', 'R_theme', 'my-theme' ),
		) as $type => [ $repository, $repository_id, $slug ] ) {
			$adapter     = $this->install_adapter( $type, $repository, $repository_id, $slug );
			$declaration = $adapter->declaration();
			$failure     = self::assert_throws(
				AdmittedBranchStageFailure::class,
				static fn () => $adapter->frozen_target( $declaration, false ),
				'Fresh install must refuse an unmanaged mixed-case destination: ' . $type
			);
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS, $failure->outcome_code, $type );
		}
	}

	public function test_frozen_target_and_service_report_already_managed_for_mixed_case_plugin_and_theme(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Managed mixed-case plugin folder on disk.
		mkdir( $this->base . '/plugins/My-Plugin', 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Managed mixed-case theme folder on disk.
		mkdir( $this->base . '/themes/My-Theme', 0700 );
		$GLOBALS['ran_booster_cs_plugins'] = array( 'My-Plugin/main.php' => $this->plugin_headers( 'My Plugin' ) );
		$GLOBALS['ran_booster_cs_themes']  = array( 'My-Theme' => new \WP_Theme( 'My-Theme' ) );
		$this->seed_managed_row( 1, 'My-Plugin/main.php', 'owner/My-Plugin', 'R_plugin' );
		$this->seed_managed_row( 2, 'My-Theme', 'owner/My-Theme', 'R_theme' );

		foreach ( array(
			'plugin' => array( 'owner/My-Plugin', 'R_plugin', 'my-plugin', 'My-Plugin', 'My-Plugin/main.php' ),
			'theme'  => array( 'owner/My-Theme', 'R_theme', 'my-theme', 'My-Theme', 'My-Theme' ),
		) as $type => [ $repository, $repository_id, $slug, $input_slug, $expected_id ] ) {
			$adapter     = $this->install_adapter( $type, $repository, $repository_id, $slug );
			$declaration = $adapter->declaration();
			$failure     = self::assert_throws(
				AdmittedBranchStageFailure::class,
				static fn () => $adapter->frozen_target( $declaration, false ),
				'Matching managed mixed-case folder must report already_managed: ' . $type
			);
			self::assertSame( DeploymentOutcome::CODE_ALREADY_MANAGED, $failure->outcome_code, $type );

			$coordinator         = new CaseSensitiveTestCoordinator();
			$coordinator->result = array(
				'status'         => 'succeeded',
				'correlation_id' => str_repeat( 'a', 32 ),
				'outcome_code'   => DeploymentOutcome::CODE_ALREADY_MANAGED,
			);
			$result              = $this->execute_install( $this->operation_service( $coordinator ), 'install-' . $type, $repository, $repository_id, $input_slug );
			self::assert_already_managed( $result, $expected_id, $type );
		}
	}

	public function test_linking_a_second_plugin_or_theme_into_a_case_colliding_managed_folder_is_refused(): void {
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

		$service = $this->operation_service( new CaseSensitiveTestCoordinator() );
		/** @var \wpdb $wpdb */
		$wpdb = $GLOBALS['wpdb'];

		// Linking a second plugin or theme into a case-colliding managed folder must be refused.
		foreach ( array(
			array( 'install-plugin', 'owner/My-Plugin', 'R_other_plugin', 'My-Plugin', 'My-Plugin/other.php', 'Linking a second plugin into a case-colliding managed folder must be refused.' ),
			array( 'install-theme', 'owner/My-Theme', 'R_other_theme', 'My-Theme', 'My-Theme', 'Linking a theme whose folder collides in case with a managed theme must be refused.' ),
		) as [ $action, $repository, $repository_id, $slug, $target_id, $message ] ) {
			$failure = self::assert_throws(
				PackageStorageFailure::class,
				fn () => $this->execute_install( $service, $action, $repository, $repository_id, $slug, true, $target_id ),
				$message
			);
			self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id() );
		}

		self::assertCount( 2, $wpdb->rows );

		// Idempotent repeat link of the exact same managed plugin and theme still reports already-managed.
		foreach ( array(
			array( 'install-plugin', 'owner/my-plugin', 'R_plugin', 'my-plugin', 'my-plugin/main.php' ),
			array( 'install-theme', 'owner/my-theme', 'R_theme', 'my-theme', 'my-theme' ),
		) as [ $action, $repository, $repository_id, $slug, $expected_id ] ) {
			$result = $this->execute_install( $service, $action, $repository, $repository_id, $slug, true, $expected_id );
			self::assert_already_managed( $result, $expected_id );
		}
	}

	public function test_repeat_install_of_managed_mixed_case_plugin_or_theme_reports_already_managed(): void {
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

		$coordinator          = new CaseSensitiveTestCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$service              = $this->operation_service( $coordinator );
		$same_repo_cases      = array(
			array( 'install-plugin', 'owner/My-Plugin', 'R_plugin', 'My-Plugin', 'My-Plugin/main.php' ),
			array( 'install-theme', 'owner/My-Theme', 'R_theme', 'My-Theme', 'My-Theme' ),
		);

		// Same repository repeat installs resolve to already-managed for both plugin (including shared folder) and theme.
		foreach ( $same_repo_cases as [ $action, $repository, $repository_id, $slug, $expected_id ] ) {
			self::assert_already_managed( $this->execute_install( $service, $action, $repository, $repository_id, $slug ), $expected_id );
		}

		// Different repository repeat installs refuse with package_already_exists for both plugin and theme.
		foreach ( array(
			array( 'install-plugin', 'owner/other-plugin', 'R_other_plugin', 'My-Plugin' ),
			array( 'install-theme', 'owner/other-theme', 'R_other_theme', 'My-Theme' ),
		) as [ $action, $repository, $repository_id, $slug ] ) {
			$result = $this->execute_install( $service, $action, $repository, $repository_id, $slug );
			self::assertSame( 'failed', $result['status'] );
			self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null );
		}

		// Missing files on disk still fall back to package_already_exists rather than claiming already-managed.
		$GLOBALS['ran_booster_cs_plugins'] = array();
		$GLOBALS['ran_booster_cs_themes']  = array();
		foreach ( $same_repo_cases as [ $action, $repository, $repository_id, $slug ] ) {
			$result = $this->execute_install( $service, $action, $repository, $repository_id, $slug );
			self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null );
		}
	}

	private function install_adapter( string $type, string $repository, string $repository_id, string $slug ): AdmittedBranchHostAdapter {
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

		return new AdmittedBranchHostAdapter(
			$attempt,
			$attempts,
			new PluginRepository(),
			new ThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard(),
			new CaseSensitiveTestUpdaterLock(),
			new WordPressCorePackageExecutor(),
			$this->base . '/maintenance'
		);
	}

	private function operation_service( DeploymentCoordinator $coordinator ): PackageOperationService {
		$plugins      = new PluginRepository();
		$themes       = new ThemeRepository();
		$updater_lock = new CaseSensitiveTestUpdaterLock();

		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $updater_lock ),
			$updater_lock,
			new RepositorySourceGuard()
		);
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

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private static function assert_throws( string $expected_class, callable $callback, string $message ): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught, $message );

		return $caught;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the only test that uses it.
final class CaseSensitiveTestCoordinator extends DeploymentCoordinator {
	/** @var array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string}|null */
	public ?array $result       = null;
	public ?\Throwable $failure = null;

	public function __construct() {}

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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the only test that uses it.
final class CaseSensitiveTestUpdaterLock extends WordPressUpdaterLock {
	public function __construct() {}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		return 'lock-token';
	}

	public function release( string $token ): bool {
		unset( $token );
		return true;
	}
}
