<?php
/**
 * Theme root, exact managed identity, release custody, and readiness path proofs (#1188).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';

use DateTimeImmutable;
use PHPUnit\Framework\{AssertionFailedError, TestCase};
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use RAN\{ManagedRepository, PackageSource, Plugin, Theme};
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentAttemptRepository, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, PackageMutationGuard, ReleaseArtifactCleanupFailure, ReleaseArtifactCustodian};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Support\{RepositorySourceGuardDatabase, TestReleaseArtifactCustody};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\{AdmittedBranchStageFailure, BranchDeploymentDeclaration};
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use Throwable;

/** Theme roots, exact managed identity and archive temp paths (#1188). */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AdmittedBranchPathsTest extends TestCase {
	private string $base;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';
		$this->base = sys_get_temp_dir() . '/ran-booster-admitted-paths-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable default and secondary theme roots.
		mkdir( $this->base . '/secondary/registered', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable default and secondary theme roots.
		mkdir( $this->base . '/themes', 0700 );
		$GLOBALS['ran_booster_paths_theme_roots'] = array(
			''           => $this->base . '/themes',
			'registered' => $this->base . '/secondary',
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		foreach ( array( '/secondary/registered', '/secondary', '/themes', '' ) as $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable test-owned directories.
			rmdir( $this->base . $directory );
		}
	}

	public function test_theme_destination_and_collision_use_the_theme_own_registered_root(): void {
		$theme = Theme::from_wp_theme_object( new \WP_Theme( 'registered' ) );
		$this->configure_managed_package( $theme, 'registered' );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $theme );

		$update_adapter  = $this->host_adapter( 'update', 'theme', 'registered', 'registered', null, $themes );
		$install_adapter = $this->host_adapter( 'install', 'theme', 'registered', null, null, $themes );

		self::assertSame( $this->base . '/secondary/registered', $update_adapter->target_directory( $update_adapter->declaration() ) );
		self::assertSame( $this->base . '/secondary/registered', $install_adapter->target_directory( $install_adapter->declaration() ) );
		self::assertTrue( PackageMutationGuard::install_destination_exists( 'theme', 'registered' ), 'An install must not overwrite a theme in a secondary root.' );
		self::assertFalse( PackageMutationGuard::install_destination_exists( 'theme', 'absent' ) );
	}

	public function test_theme_destination_collision_detects_mixed_case_folders_across_default_and_secondary_roots(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable mixed-case theme folders in default and secondary roots.
		mkdir( $this->base . '/themes/Mixed-Default', 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable mixed-case theme folders in default and secondary roots.
		mkdir( $this->base . '/secondary/Mixed-Secondary', 0700 );
		$GLOBALS['ran_booster_paths_theme_roots']['Mixed-Secondary'] = $this->base . '/secondary';
		// Irreducible private-method boundary: on case-insensitive filesystems, file_exists() short-circuits root_has_destination_entry() before this scandir() check runs.
		$scan = new \ReflectionMethod( PackageMutationGuard::class, 'directory_has_colliding_entry' );
		try {
			self::assertTrue( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-default' ) );
			self::assertTrue( (bool) $scan->invoke( null, $this->base . '/themes', 'mixed-default' ) );
			self::assertFalse( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-default-child' ) );

			// Secondary root discovered via get_theme_roots() even when get_theme_root('mixed-secondary') falls back to default root.
			$GLOBALS['ran_booster_paths_theme_roots_map'] = array( 'Mixed-Secondary' => '/secondary' );
			unset( $GLOBALS['wp_theme_directories'] );
			self::assertTrue( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-secondary' ) );

			// Secondary root discovered via $wp_theme_directories even when the entry has no style.css in get_theme_roots().
			$GLOBALS['ran_booster_paths_theme_roots_map'] = '/themes';
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process models WordPress's registered theme directory list.
			$GLOBALS['wp_theme_directories'] = array( $this->base . '/themes', $this->base . '/secondary' );
			self::assertTrue( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-secondary' ) );
			self::assertFalse( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-secondary-child' ) );
		} finally {
			unset( $GLOBALS['ran_booster_paths_theme_roots_map'], $GLOBALS['wp_theme_directories'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable mixed-case theme folders.
			rmdir( $this->base . '/themes/Mixed-Default' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable mixed-case theme folders.
			rmdir( $this->base . '/secondary/Mixed-Secondary' );
		}
	}

	public function test_a_managed_plugin_in_a_shared_folder_is_resolved_by_its_exact_identifier(): void {
		$plugins = new PathsPluginRepository();
		foreach ( array( 'shared/one.php', 'shared/two.php' ) as $identifier ) {
			$plugins->managed[ $identifier ] = $this->plugin( $identifier );
		}
		$adapter     = $this->host_adapter( 'update', 'plugin', 'shared', 'shared/two.php', $plugins );
		$declaration = $adapter->declaration();

		self::assertSame( 'shared/two.php', $adapter->frozen_target( $declaration, false )['identifier'] ?? null );
		$adapter->recheck_managed( $declaration );
		// The postcondition reads the exact admitted file, never the folder, where the sibling would be found first.
		self::assertSame( 'shared/two.php', $adapter->installed( $declaration )['identifier'] );
	}

	public function test_release_custody_copies_under_the_word_press_temp_directory_without_a_doubled_separator(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1048576 );
		$GLOBALS['ran_booster_admitted_temp_root'] = $this->base . '/themes/';
		$source                                    = $this->base . '/secondary/registered/release.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable provider custody bytes.
		file_put_contents( $source, 'release bytes' );

		$prepared = ReleaseArtifactCustodian::claim( TestReleaseArtifactCustody::from_path( $source, str_repeat( 'a', 40 ), '1.0.0' ) );
		try {
			self::assertMatchesRegularExpression( '#\A' . preg_quote( $this->base, '#' ) . '/themes/ran-booster-release-[0-9a-f]{32}/archive\.zip\z#D', $prepared->get_path() );
		} finally {
			$prepared->cleanup();
		}
	}

	public function test_release_custody_rejects_symlink_swapped_directory_before_opening_destination_copy(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1048576 );
		$temp_root                  = $this->base . '/themes';
		$replacement                = $this->base . '/replacement';
		$sentinel                   = $replacement . '/sentinel.txt';
		$source                     = $this->base . '/secondary/registered/release.zip';
		$swapped                    = null;
		$destination_open_attempted = false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable replacement target outside the Core custody directory.
		mkdir( $replacement, 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Sentinel verifies the replacement target stays untouched.
		file_put_contents( $sentinel, 'keep' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable provider custody bytes.
		file_put_contents( $source, 'release bytes' );

		$GLOBALS['ran_booster_admitted_temp_root'] = $temp_root;
		$GLOBALS['ran_booster_paths_before_fopen'] = static function ( string $filename, string $mode ) use ( $source, $temp_root, $replacement, &$swapped, &$destination_open_attempted ): void {
			if ( 'x+b' === $mode ) {
				$destination_open_attempted = true;
				return;
			}
			if ( $source !== $filename || 'rb' !== $mode ) {
				return;
			}
			$directories = glob( $temp_root . '/ran-booster-release-*' );
			if ( ! is_array( $directories ) || 1 !== count( $directories ) ) {
				return;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Replace the freshly created custody directory with a symlink before Core opens archive.zip.
			if ( rmdir( $directories[0] ) && symlink( $replacement, $directories[0] ) ) {
				$swapped = $directories[0];
			}
		};

		try {
			self::assert_throws(
				ReleaseArtifactCleanupFailure::class,
				static fn () => ReleaseArtifactCustodian::claim( TestReleaseArtifactCustody::from_path( $source, str_repeat( 'a', 40 ), '1.0.0' ) ),
				'A symlink-swapped custody directory must fail closed.'
			);

			self::assertIsString( $swapped );
			self::assertTrue( is_link( $swapped ) );
			self::assertFalse( $destination_open_attempted );
			self::assertFileDoesNotExist( $replacement . '/archive.zip' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local disposable sentinel file.
			self::assertSame( 'keep', file_get_contents( $sentinel ) );
			self::assertFileDoesNotExist( $source );
		} finally {
			unset( $GLOBALS['ran_booster_paths_before_fopen'] );
			foreach ( array_filter( array( $swapped, $replacement . '/archive.zip', $sentinel, $source ) ) as $path ) {
				if ( is_link( $path ) || file_exists( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test files and symlinks.
					unlink( $path );
				}
			}
			if ( is_dir( $replacement ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable replacement directory.
				rmdir( $replacement );
			}
		}
	}

	public function test_local_readiness_accepts_non_direct_wp_filesystem_when_initialized_and_rejects_unavailable(): void {
		$wp_includes = ABSPATH . 'wp-admin/includes';
		if ( ! is_dir( $wp_includes ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Stub WordPress file.php include for readiness test.
			mkdir( $wp_includes, 0700, true );
		}
		if ( ! file_exists( $wp_includes . '/file.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Stub WordPress file.php include for readiness test.
			file_put_contents( $wp_includes . '/file.php', "<?php\n" );
		}
		$declaration = new BranchDeploymentDeclaration( '1', 'theme', 'registered', 'owner/registered', 'R_registered', 'main', null, 'install', null, null );

		$GLOBALS['ran_booster_admitted_temp_root']           = $this->base . '/themes';
		$GLOBALS['ran_booster_admitted_filesystem_method']   = 'ssh2';
		$GLOBALS['ran_booster_admitted_wp_filesystem_ready'] = true;
		AdmittedBranchHostAdapter::assert_local_readiness( $declaration, 1024, true );
		$this->addToAssertionCount( 1 );

		$GLOBALS['ran_booster_admitted_wp_filesystem_ready'] = false;

		$failure = self::assert_throws(
			AdmittedBranchStageFailure::class,
			static fn () => AdmittedBranchHostAdapter::assert_local_readiness( $declaration, 1024, true ),
			'Unavailable WP_Filesystem must fail readiness cleanly.'
		);
		self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED, $failure->outcome_code );
	}

	private function host_adapter(
		string $operation,
		string $package_type,
		string $slug,
		?string $installed_identifier = null,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): AdmittedBranchHostAdapter {
		$repository      = 'owner/' . $slug;
		$repository_id   = 'R_' . $slug;
		$token           = null === $installed_identifier ? null : self::token_for( $slug );
		$source_revision = null === $installed_identifier ? 0 : 1;
		$database        = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated process assigns the WordPress database double.
		$GLOBALS['wpdb']                             = $database;
		$GLOBALS['ran_booster_storage_test_options'] = array();
		if ( null !== $installed_identifier && null !== $token ) {
			$database->management[ $installed_identifier ]      = $token;
			$database->management_rows[ $installed_identifier ] = array(
				'provider'               => 'bb',
				'provider_repository_id' => $repository_id,
				'repository'             => $repository,
				'branch'                 => 'main',
				'private'                => 0,
				'credential_id'          => null,
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => 'branch',
				'source_revision'        => $source_revision,
			);
		}
		$attempts = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-11-28 00:00:00 UTC' ),
			static fn ( int $length ): string => str_repeat( 'a', $length ),
			$this->createStub( Database::class )
		);
		$attempt  = $attempts->admit_and_claim_manual(
			$operation,
			$package_type,
			'bb',
			$repository_id,
			new DeploymentRequest( $repository, null, false, 'main', $slug, null, DeploymentPolicy::AUTOMATIC, 7, 1048576, $installed_identifier, $token ),
			'main',
			PackageSource::BRANCH->value,
			$source_revision
		);

		return new AdmittedBranchHostAdapter(
			$attempt,
			$attempts,
			$plugins ?? $this->createStub( PluginRepository::class ),
			$themes ?? $this->createStub( ThemeRepository::class ),
			new ProviderRegistry(),
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			new WordPressUpdaterLock(),
			new WordPressCorePackageExecutor(),
			$this->base . '/maintenance'
		);
	}

	private function configure_managed_package( Plugin|Theme $package, string $slug ): void {
		$package->set_adoption_token( self::token_for( $slug ) );
		$package->set_repository( new ManagedRepository( 'bb', 'owner/' . $slug, 'R_' . $slug, 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$package->set_source( PackageSource::BRANCH, 1 );
	}

	private function plugin( string $identifier ): Plugin {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => 'Shared',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Shared',
				'AuthorName'  => '',
			)
		);
		$this->configure_managed_package( $plugin, 'shared' );
		return $plugin;
	}

	private static function token_for( string $slug ): string {
		return 'bb:R_' . $slug . ':11111111-1111-4111-8111-111111111111';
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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This lane-local collaborator stays beside the only test that uses it.
final class PathsPluginRepository extends PluginRepository {
	/** @var array<string, Plugin> */
	public array $managed = array();

	public function __construct() {}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Every managed plugin shares one folder; the source filter does not apply.
	public function all_deployment_plugins( ?PackageSource $source = null ): array {
		return $this->managed;
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		return $this->managed[ (string) $file ] ?? throw new RuntimeException( 'Missing managed plugin.' );
	}

	public function from_slug( string $slug ): Plugin {
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_slug() === $slug ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing installed plugin.' );
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		return $this->managed[ $file ] ?? throw new RuntimeException( 'Missing installed plugin.' );
	}
}
