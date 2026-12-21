<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionClass;
use RuntimeException;

/** Theme roots, exact managed identity and archive temp paths (#1188). */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AdmittedBranchPathsTest extends TestCase {
	private string $base;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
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
		$adapter = ( new ReflectionClass( AdmittedBranchHostAdapter::class ) )->newInstanceWithoutConstructor();
		$root    = static fn ( string $operation, ?string $installed ): string => ( new \ReflectionMethod( $adapter, 'destination_root' ) )->invoke(
			$adapter,
			new BranchDeploymentDeclaration( '1', 'theme', 'registered', 'owner/registered', 'R_registered', 'main', null, $operation, null, $installed )
		);
		$exists  = static fn ( string $slug ): bool => PackageMutationGuard::install_destination_exists( 'theme', $slug );

		self::assertSame( $this->base . '/secondary', $root( 'update', 'registered' ) );
		self::assertSame( $this->base . '/secondary', $root( 'install', null ) );
		self::assertTrue( $exists( 'registered' ), 'An install must not overwrite a theme in a secondary root.' );
		self::assertFalse( $exists( 'absent' ) );
	}

	public function test_theme_destination_collision_detects_mixed_case_folders_across_default_and_secondary_roots(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable mixed-case theme folders in default and secondary roots.
		mkdir( $this->base . '/themes/Mixed-Default', 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable mixed-case theme folders in default and secondary roots.
		mkdir( $this->base . '/secondary/Mixed-Secondary', 0700 );
		$GLOBALS['ran_booster_paths_theme_roots']['Mixed-Secondary'] = $this->base . '/secondary';
		$scan = new \ReflectionMethod( PackageMutationGuard::class, 'directory_has_colliding_entry' );
		try {
			self::assertTrue( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-default' ) );
			self::assertTrue( (bool) $scan->invoke( null, $this->base . '/themes', 'mixed-default' ) );
			self::assertFalse( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-default-child' ) );

			// Secondary root discovered via get_theme_roots() even when get_theme_root('mixed-secondary') falls back to default root.
			$GLOBALS['ran_booster_paths_theme_roots_map'] = array(
				'Mixed-Secondary' => '/secondary',
			);
			unset( $GLOBALS['wp_theme_directories'] );
			self::assertTrue( PackageMutationGuard::install_destination_exists( 'theme', 'mixed-secondary' ) );

			// Secondary root discovered via $wp_theme_directories even when the entry has no style.css in get_theme_roots().
			$GLOBALS['ran_booster_paths_theme_roots_map'] = '/themes';
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process models WordPress's registered theme directory list.
			$GLOBALS['wp_theme_directories'] = array(
				$this->base . '/themes',
				$this->base . '/secondary',
			);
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
		$database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated process assigns the WordPress database double.
		$GLOBALS['wpdb']                             = $database;
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$token                                       = 'bb:R_shared:11111111-1111-4111-8111-111111111111';
		$plugins                                     = new PathsPluginRepository();
		foreach ( array( 'shared/one.php', 'shared/two.php' ) as $identifier ) {
			$plugins->managed[ $identifier ] = $this->plugin( $identifier, $token );
		}
		$database->management['shared/two.php']      = $token;
		$database->management_rows['shared/two.php'] = array(
			'provider'               => 'bb',
			'provider_repository_id' => 'R_shared',
			'repository'             => 'owner/shared',
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$attempts                                    = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-11-28 00:00:00 UTC' ),
			static fn ( int $length ): string => str_repeat( 'a', $length ),
			$this->createStub( Database::class )
		);
		$attempt                                     = $attempts->admit_and_claim_manual(
			'update',
			'plugin',
			'bb',
			'R_shared',
			new DeploymentRequest( 'owner/shared', null, false, 'main', 'shared', null, DeploymentPolicy::AUTOMATIC, 7, 1048576, 'shared/two.php', $token ),
			'main',
			PackageSource::BRANCH->value,
			1
		);
		$adapter                                     = new AdmittedBranchHostAdapter(
			$attempt,
			$attempts,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			new ProviderRegistry(),
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			new WordPressUpdaterLock(),
			( new ReflectionClass( WordPressCorePackageExecutor::class ) )->newInstanceWithoutConstructor(),
			$this->base . '/maintenance'
		);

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

		$prepared = ReleaseArtifactCustodian::claim( $this->release_custody( $source ) );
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
			$directory = $directories[0];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Replace the freshly created custody directory with a symlink before Core opens archive.zip.
			if ( rmdir( $directory ) && symlink( $replacement, $directory ) ) {
				$swapped = $directory;
			}
		};

		try {
			try {
				ReleaseArtifactCustodian::claim( $this->release_custody( $source ) );
				self::fail( 'A symlink-swapped custody directory must fail closed.' );
			} catch ( ReleaseArtifactCleanupFailure $failure ) {
				self::assertInstanceOf( ReleaseArtifactCleanupFailure::class, $failure );
			}

			self::assertIsString( $swapped );
			self::assertTrue( is_link( $swapped ) );
			self::assertFalse( $destination_open_attempted );
			self::assertFileDoesNotExist( $replacement . '/archive.zip' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local disposable sentinel file.
			self::assertSame( 'keep', file_get_contents( $sentinel ) );
			self::assertFileDoesNotExist( $source );
		} finally {
			unset( $GLOBALS['ran_booster_paths_before_fopen'] );
			if ( is_string( $swapped ) && is_link( $swapped ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable test symlink.
				unlink( $swapped );
			}
			if ( file_exists( $replacement . '/archive.zip' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up leaked copy if the regression guard fails.
				unlink( $replacement . '/archive.zip' );
			}
			if ( file_exists( $sentinel ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable sentinel file.
				unlink( $sentinel );
			}
			if ( is_dir( $replacement ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable replacement directory.
				rmdir( $replacement );
			}
			if ( file_exists( $source ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up provider file if discard did not run.
				unlink( $source );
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
		$method      = new \ReflectionMethod( AdmittedBranchHostAdapter::class, 'assert_local_readiness' );

		$GLOBALS['ran_booster_admitted_temp_root']           = $this->base . '/themes';
		$GLOBALS['ran_booster_admitted_filesystem_method']   = 'ssh2';
		$GLOBALS['ran_booster_admitted_wp_filesystem_ready'] = true;
		$method->invoke( null, $declaration, 1024, true );
		$this->addToAssertionCount( 1 );

		$GLOBALS['ran_booster_admitted_wp_filesystem_ready'] = false;
		try {
			$method->invoke( null, $declaration, 1024, true );
			self::fail( 'Unavailable WP_Filesystem must fail readiness cleanly.' );
		} catch ( \RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure $failure ) {
			self::assertSame( \RAN\Deployment\DeploymentOutcome::CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED, $failure->outcome_code );
		}
	}

	private function release_custody( string $source ): RepositoryReleaseArtifactCustody {
		return new class( $source ) implements RepositoryReleaseArtifactCustody {
			public function __construct( private string $source ) {}
			public function inspect( callable $inspection ): mixed {
				return $inspection( $this->source );
			}
			public function discard(): bool {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The provider discards its own disposable custody file.
				return unlink( $this->source );
			}
			public function resolved_ref(): string {
				return str_repeat( 'a', 40 );
			}
			public function version(): string {
				return '1.0.0';
			}
			public function size(): int {
				return strlen( 'release bytes' );
			}
			public function sha256(): string {
				return hash( 'sha256', 'release bytes' );
			}
		};
	}

	private function plugin( string $identifier, string $token ): Plugin {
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
		$plugin->set_adoption_token( $token );
		$plugin->set_repository( new ManagedRepository( 'bb', 'owner/shared', 'R_shared', 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		return $plugin;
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
