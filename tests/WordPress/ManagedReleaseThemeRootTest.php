<?php
/**
 * Theme-root resolution proofs for managed release metadata, Update URI, and working-copy guards (#1188).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, PackageSource, Theme};
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\{ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryProvider, RepositoryReleaseSupport};
use RAN\Storage\{Database, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Support\{FakeProtocol13ReleaseBridge, RepositorySourceGuardDatabase};
use RAN\WordPress\{ManagedReleaseConfiguration, ManagedReleaseStore, ManagedReleaseTargetRegistrar, WordPressUpdaterLock};
use ReflectionClass;
use ReflectionMethod;

/** Release metadata, Update URI reads, and working-copy auto-update guards find a theme under its own registered root (#1188). */
final class ManagedReleaseThemeRootTest extends TestCase {
	private string $base;

	#[Before]
	protected function prepare_fixture(): void {
		require_once __DIR__ . '/ManagedReleaseThemeRootWordPressFunctions.php';
		$this->base = sys_get_temp_dir() . '/ran-booster-release-theme-root-' . bin2hex( random_bytes( 8 ) );
		$this->make_dir( '/secondary/registered', true );
		$this->make_dir( '/themes' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable theme stylesheet.
		file_put_contents( $this->base . '/secondary/registered/style.css', "/*\nTheme Name: Registered\nUpdate URI: https://updates.example.test/registered/\n*/\n" );
		$GLOBALS['ran_booster_release_theme_roots'] = array(
			''           => $this->base . '/themes/',
			'registered' => $this->base . '/secondary/',
		);
	}

	#[After]
	protected function clean_fixture(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable test-owned stylesheet.
		unlink( $this->base . '/secondary/registered/style.css' );
		foreach ( array( '/secondary/registered', '/secondary', '/themes', '' ) as $directory ) {
			$this->remove_dir( $directory );
		}
		unset( $GLOBALS['ran_booster_release_theme_roots'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registered_theme_root_drives_metadata_update_uri_and_working_copy_auto_update_guard(): void {
		// 1. Release metadata path uses the theme's own root without a doubled separator.
		$reflection_registrar = ( new ReflectionClass( ManagedReleaseTargetRegistrar::class ) )->newInstanceWithoutConstructor();
		$path                 = ( new ReflectionMethod( $reflection_registrar, 'metadata_path' ) )->invoke( $reflection_registrar, 'theme', new ManagedReleaseConfiguration( 'registered', 'style.css' ), 'registered' );
		self::assertSame( $this->base . '/secondary/registered/style.css', $path );

		// 2. Update URI is read from the theme's own root.
		$reader = ( new ReflectionClass( ReleaseTrackingReadService::class ) )->newInstanceWithoutConstructor();
		self::assertSame( 'https://updates.example.test/registered', ( new ReflectionMethod( $reader, 'update_uri' ) )->invoke( $reader, 'theme', 'registered' ) );

		// 3. Working-copy auto-update filter blocks the registered working copy only.
		$theme = new class() extends Theme {
			public function __construct() {
				$this->stylesheet = 'registered';
				$this->name       = 'Registered';
				$this->version    = '1.0.0';
			}
		};
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/registered', 'R_registered', 'main' ) );
		$theme->set_source( PackageSource::RELEASE_ASSET, 1 );
		$theme->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$theme->set_adoption_token( 'gh:R_registered:11111111-1111-4111-8111-111111111111' );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'registered' => $theme ) );
		$store = $this->createStub( ManagedReleaseStore::class );
		$store->method( 'configuration' )->willReturn( new ManagedReleaseConfiguration( 'registered', 'style.css' ) );

		$source_guard = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		$provider     = $this->createStubForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				RepositoryReleaseSupport::class,
			)
		);
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/example' );
		$providers = new ProviderRegistry( array( $provider ) );
		$providers->seal();

		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			$source_guard,
			release_bridge: ( new FakeProtocol13ReleaseBridge() )->bridge(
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
		$this->make_dir( '/secondary/registered/.git' );
		try {
			self::assertFalse( $registrar->block_working_copy_theme_auto_update( true, $managed_item ) );
			self::assertTrue( $registrar->block_working_copy_theme_auto_update( true, $unmanaged_item ) );
		} finally {
			$this->remove_dir( '/secondary/registered/.git' );
		}
	}

	private function make_dir( string $relative, bool $recursive = false ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable theme-root fixture directory.
		mkdir( $this->base . $relative, 0700, $recursive );
	}

	private function remove_dir( string $relative ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable test-owned directories.
		rmdir( $this->base . $relative );
	}
}
