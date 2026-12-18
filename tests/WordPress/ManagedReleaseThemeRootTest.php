<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use ReflectionClass;
use ReflectionMethod;

/** Release metadata and Update URI reads find a theme under its own registered root (#1188). */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ManagedReleaseThemeRootTest extends TestCase {
	private string $base;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/ManagedReleaseThemeRootWordPressFunctions.php';
		$this->base = sys_get_temp_dir() . '/ran-booster-release-theme-root-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable default and secondary theme roots.
		mkdir( $this->base . '/secondary/registered', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable default and secondary theme roots.
		mkdir( $this->base . '/themes', 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable theme stylesheet.
		file_put_contents( $this->base . '/secondary/registered/style.css', "/*\nTheme Name: Registered\nUpdate URI: https://updates.example.test/registered/\n*/\n" );
		$GLOBALS['ran_booster_release_theme_roots'] = array(
			''           => $this->base . '/themes/',
			'registered' => $this->base . '/secondary/',
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable test-owned stylesheet.
		unlink( $this->base . '/secondary/registered/style.css' );
		foreach ( array( '/secondary/registered', '/secondary', '/themes', '' ) as $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable test-owned directories.
			rmdir( $this->base . $directory );
		}
	}

	public function test_release_metadata_path_uses_the_theme_own_root_without_a_doubled_separator(): void {
		$registrar = ( new ReflectionClass( ManagedReleaseTargetRegistrar::class ) )->newInstanceWithoutConstructor();
		$path      = ( new ReflectionMethod( $registrar, 'metadata_path' ) )->invoke( $registrar, 'theme', new ManagedReleaseConfiguration( 'registered', 'style.css' ), 'registered' );

		self::assertSame( $this->base . '/secondary/registered/style.css', $path );
	}

	public function test_update_uri_is_read_from_the_theme_own_root(): void {
		$reader = ( new ReflectionClass( ReleaseTrackingReadService::class ) )->newInstanceWithoutConstructor();

		self::assertSame( 'https://updates.example.test/registered', ( new ReflectionMethod( $reader, 'update_uri' ) )->invoke( $reader, 'theme', 'registered' ) );
	}

	public function test_working_copy_auto_update_filter_blocks_registered_working_copy_only(): void {
		$theme = new class() extends \RAN\Theme {
			public function __construct() {
				$this->stylesheet = 'registered';
				$this->name       = 'Registered';
				$this->version    = '1.0.0';
			}
		};
		$theme->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/registered', 'R_registered', 'main' ) );
		$theme->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		$theme->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::AUTOMATIC );
		$theme->set_adoption_token( 'gh:R_registered:11111111-1111-4111-8111-111111111111' );

		$plugins = $this->createStub( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'registered' => $theme ) );
		$store = $this->createStub( \RAN\WordPress\ManagedReleaseStore::class );
		$store->method( 'configuration' )->willReturn( new ManagedReleaseConfiguration( 'registered', 'style.css' ) );
		$database     = new class() {
			public string $last_error = '';
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );

				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );

				return array();
			}
		};
		$source_guard = new \RAN\Storage\RepositorySourceGuard( $database, $this->createStub( \RAN\Storage\Database::class ) );
		$provider     = $this->createStubForIntersectionOfInterfaces(
			array(
				\RAN\RepositoryProvider\RepositoryProvider::class,
				\RAN\RepositoryProvider\RepositoryReleaseSupport::class,
			)
		);
		self::assertInstanceOf( \RAN\RepositoryProvider\RepositoryProvider::class, $provider );
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/example' );
		$providers = new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) );
		$providers->seal();

		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			$this->createStub( \RAN\WordPress\WordPressUpdaterLock::class ),
			$providers,
			$source_guard,
			release_bridge: ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge() )->bridge(
				native_mutation_begin: static fn ( string $type, string $id ): string => $type . ':' . $id,
				native_mutation_complete: static function (): void {
				}
			)
		);
		$registrar->register();
		self::assertNotNull( $registrar->target( 'theme', 'registered' ) );

		$managed_item   = (object) array( 'theme' => 'registered' );
		$unmanaged_item = (object) array( 'theme' => 'other-theme' );

		self::assertTrue( $registrar->block_working_copy_theme_auto_update( true, $managed_item ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable .git marker to verify working-copy auto-update block.
		mkdir( $this->base . '/secondary/registered/.git', 0700 );
		try {
			self::assertFalse( $registrar->block_working_copy_theme_auto_update( true, $managed_item ) );
			self::assertTrue( $registrar->block_working_copy_theme_auto_update( true, $unmanaged_item ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable .git marker after assertion.
			rmdir( $this->base . '/secondary/registered/.git' );
		}
	}
}
