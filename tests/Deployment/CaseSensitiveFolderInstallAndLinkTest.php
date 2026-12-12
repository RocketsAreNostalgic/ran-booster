<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\Database;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Storage\StorageTestWpdb;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionClass;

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
		$GLOBALS['wpdb'] = new StorageTestWpdb();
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

			try {
				$adapter->frozen_target( $declaration, false );
				self::fail( 'Fresh install must refuse an unmanaged mixed-case destination: ' . $type );
			} catch ( AdmittedBranchStageFailure $failure ) {
				self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS, $failure->outcome_code, $type );
			}
		}
	}

	public function test_frozen_target_and_service_report_already_managed_for_mixed_case_plugin_and_theme(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Managed mixed-case plugin folder on disk.
		mkdir( $this->base . '/plugins/My-Plugin', 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Managed mixed-case theme folder on disk.
		mkdir( $this->base . '/themes/My-Theme', 0700 );
		$GLOBALS['ran_booster_cs_plugins'] = array(
			'My-Plugin/main.php' => $this->plugin_headers( 'My Plugin' ),
		);
		$GLOBALS['ran_booster_cs_themes']  = array(
			'My-Theme' => new \WP_Theme( 'My-Theme' ),
		);
		$this->seed_managed_row( 1, 'My-Plugin/main.php', 'owner/My-Plugin', 'R_plugin' );
		$this->seed_managed_row( 2, 'My-Theme', 'owner/My-Theme', 'R_theme' );

		foreach ( array(
			'plugin' => array( 'owner/My-Plugin', 'R_plugin', 'my-plugin', 'My-Plugin/main.php' ),
			'theme'  => array( 'owner/My-Theme', 'R_theme', 'my-theme', 'My-Theme' ),
		) as $type => [ $repository, $repository_id, $slug, $expected_id ] ) {
			$adapter     = $this->install_adapter( $type, $repository, $repository_id, $slug );
			$declaration = $adapter->declaration();

			try {
				$adapter->frozen_target( $declaration, false );
				self::fail( 'Matching managed mixed-case folder must report already_managed: ' . $type );
			} catch ( AdmittedBranchStageFailure $failure ) {
				self::assertSame( DeploymentOutcome::CODE_ALREADY_MANAGED, $failure->outcome_code, $type );
			}

			$coordinator         = new CaseSensitiveTestCoordinator();
			$coordinator->result = array(
				'status'         => 'succeeded',
				'correlation_id' => str_repeat( 'a', 32 ),
				'outcome_code'   => DeploymentOutcome::CODE_ALREADY_MANAGED,
			);
			$service             = $this->operation_service( $coordinator );
			$result              = $service->execute(
				PackageOperation::from_input( 'install-' . $type, $this->install_input( $repository, $repository_id, 'plugin' === $type ? 'My-Plugin' : 'My-Theme' ) )
			);

			self::assertSame( 'already-managed', $result['status'], $type );
			self::assertInstanceOf( Package::class, $result['package'] ?? null, $type );
			self::assertSame( $expected_id, $result['package']->get_identifier(), $type );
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
		/** @var StorageTestWpdb $wpdb */
		$wpdb = $GLOBALS['wpdb'];

		// Linking My-Plugin/other.php when my-plugin/main.php is managed must be refused.
		try {
			$service->execute(
				PackageOperation::from_input(
					'install-plugin',
					$this->install_input(
						'owner/My-Plugin',
						'R_other_plugin',
						'My-Plugin',
						array(
							'dry-run'          => '1',
							'exact_identifier' => '1',
							'file'             => 'My-Plugin/other.php',
						)
					)
				)
			);
			self::fail( 'Linking a second plugin into a case-colliding managed folder must be refused.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id() );
		}

		// Linking My-Theme when my-theme is managed must be refused.
		try {
			$service->execute(
				PackageOperation::from_input(
					'install-theme',
					$this->install_input(
						'owner/My-Theme',
						'R_other_theme',
						'My-Theme',
						array(
							'dry-run'          => '1',
							'exact_identifier' => '1',
							'stylesheet'       => 'My-Theme',
						)
					)
				)
			);
			self::fail( 'Linking a theme whose folder collides in case with a managed theme must be refused.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id() );
		}

		self::assertCount( 2, $wpdb->rows );

		// Idempotent repeat link of the exact same managed plugin and theme still reports already-managed.
		$repeat_plugin = $service->execute(
			PackageOperation::from_input(
				'install-plugin',
				$this->install_input(
					'owner/my-plugin',
					'R_plugin',
					'my-plugin',
					array(
						'dry-run'          => '1',
						'exact_identifier' => '1',
						'file'             => 'my-plugin/main.php',
					)
				)
			)
		);
		$repeat_theme  = $service->execute(
			PackageOperation::from_input(
				'install-theme',
				$this->install_input(
					'owner/my-theme',
					'R_theme',
					'my-theme',
					array(
						'dry-run'          => '1',
						'exact_identifier' => '1',
						'stylesheet'       => 'my-theme',
					)
				)
			)
		);
		self::assertSame( 'already-managed', $repeat_plugin['status'] );
		self::assertInstanceOf( Package::class, $repeat_plugin['package'] ?? null );
		self::assertSame( 'my-plugin/main.php', $repeat_plugin['package']->get_identifier() );
		self::assertSame( 'already-managed', $repeat_theme['status'] );
		self::assertInstanceOf( Package::class, $repeat_theme['package'] ?? null );
		self::assertSame( 'my-theme', $repeat_theme['package']->get_identifier() );
	}

	public function test_repeat_install_of_managed_mixed_case_plugin_or_theme_reports_already_managed(): void {
		$GLOBALS['ran_booster_cs_plugins'] = array(
			'My-Plugin/a.php'    => $this->plugin_headers( 'Sibling Plugin' ),
			'My-Plugin/main.php' => $this->plugin_headers( 'My Plugin' ),
		);
		$GLOBALS['ran_booster_cs_themes']  = array(
			'My-Theme' => new \WP_Theme( 'My-Theme' ),
		);
		$this->seed_managed_row( 1, 'My-Plugin/main.php', 'owner/My-Plugin', 'R_plugin' );
		$this->seed_managed_row( 2, 'My-Theme', 'owner/My-Theme', 'R_theme' );

		// Confirm exact-spelling from_slug() contracts stay intact on case-sensitive hosts.
		try {
			( new PluginRepository() )->from_slug( 'my-plugin' );
			self::fail( 'PluginRepository::from_slug() must remain exact-spelling.' );
		} catch ( PluginNotFound ) {
			$this->addToAssertionCount( 1 );
		}

		$coordinator          = new CaseSensitiveTestCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$service              = $this->operation_service( $coordinator );

		// Same repository repeat installs resolve to already-managed for both plugin (including shared folder) and theme.
		$plugin_result = $service->execute(
			PackageOperation::from_input( 'install-plugin', $this->install_input( 'owner/My-Plugin', 'R_plugin', 'My-Plugin' ) )
		);
		self::assertSame( 'already-managed', $plugin_result['status'] );
		self::assertInstanceOf( Package::class, $plugin_result['package'] ?? null );
		self::assertSame( 'My-Plugin/main.php', $plugin_result['package']->get_identifier() );

		$theme_result = $service->execute(
			PackageOperation::from_input( 'install-theme', $this->install_input( 'owner/My-Theme', 'R_theme', 'My-Theme' ) )
		);
		self::assertSame( 'already-managed', $theme_result['status'] );
		self::assertInstanceOf( Package::class, $theme_result['package'] ?? null );
		self::assertSame( 'My-Theme', $theme_result['package']->get_identifier() );

		// Different repository repeat installs refuse with package_already_exists for both plugin and theme.
		$other_plugin = $service->execute(
			PackageOperation::from_input( 'install-plugin', $this->install_input( 'owner/other-plugin', 'R_other_plugin', 'My-Plugin' ) )
		);
		self::assertSame( 'failed', $other_plugin['status'] );
		self::assertSame( 'package_already_exists', $other_plugin['outcome_code'] ?? null );

		$other_theme = $service->execute(
			PackageOperation::from_input( 'install-theme', $this->install_input( 'owner/other-theme', 'R_other_theme', 'My-Theme' ) )
		);
		self::assertSame( 'failed', $other_theme['status'] );
		self::assertSame( 'package_already_exists', $other_theme['outcome_code'] ?? null );

		// Missing files on disk still fall back to package_already_exists rather than claiming already-managed.
		$GLOBALS['ran_booster_cs_plugins'] = array();
		$GLOBALS['ran_booster_cs_themes']  = array();
		$missing_plugin                    = $service->execute(
			PackageOperation::from_input( 'install-plugin', $this->install_input( 'owner/My-Plugin', 'R_plugin', 'My-Plugin' ) )
		);
		$missing_theme                     = $service->execute(
			PackageOperation::from_input( 'install-theme', $this->install_input( 'owner/My-Theme', 'R_theme', 'My-Theme' ) )
		);
		self::assertSame( 'package_already_exists', $missing_plugin['outcome_code'] ?? null );
		self::assertSame( 'package_already_exists', $missing_theme['outcome_code'] ?? null );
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
			( new ReflectionClass( WordPressCorePackageExecutor::class ) )->newInstanceWithoutConstructor(),
			$this->base . '/maintenance'
		);
	}

	private function operation_service( DeploymentCoordinator $coordinator ): PackageOperationService {
		return new PackageOperationService(
			new PluginRepository(),
			new ThemeRepository(),
			$coordinator,
			( new ReflectionClass( PackageRemovalService::class ) )->newInstanceWithoutConstructor(),
			new CaseSensitiveTestUpdaterLock(),
			new RepositorySourceGuard()
		);
	}

	private function seed_managed_row( int $type, string $identifier, string $repository, string $repository_id ): void {
		/** @var StorageTestWpdb $wpdb */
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

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function install_input( string $repository, string $repository_id, string $slug, array $overrides = array() ): array {
		return array_merge(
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
			$overrides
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
