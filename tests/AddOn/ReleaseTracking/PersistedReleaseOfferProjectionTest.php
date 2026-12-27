<?php

declare(strict_types=1);

namespace RAN\Tests\AddOn\ReleaseTracking;

require_once dirname( __DIR__, 2 ) . '/WordPress/RuntimeReleaseStore.php';
require_once dirname( __DIR__, 2 ) . '/WordPress/RuntimeReleaseProvider.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\WordPress\RuntimeReleaseProvider;
use RAN\Tests\WordPress\RuntimeReleaseStore;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * A Check releases redirect lands on a fresh request whose updater holds no check result, so the
 * status projection reads the offer WordPress persisted (#1643). Each test runs in its own process
 * because it defines the global WordPress transient function.
 */
final class PersistedReleaseOfferProjectionTest extends TestCase {

	private const PLUGIN = 'example/example.php';
	private const THEME  = 'example-theme';

	private int $provider_reads = 0;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fresh_request_projects_persisted_plugin_and_theme_offers_without_remote_reads(): void {
		$this->persist_offers( '3.0.0', '2.0.0' );

		foreach ( array(
			'plugin' => '3.0.0',
			'theme'  => '2.0.0',
		) as $type => $offered ) {
			$status = $this->project( $type, self::unchecked() );

			self::assertSame( $offered, $status->latest_version(), $type );
			self::assertTrue( $status->update_available(), $type );
			self::assertSame( '', $status->failure_code(), $type );
		}
		self::assertSame( 0, $this->provider_reads );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_check_result_from_this_request_takes_precedence_over_the_persisted_offer(): void {
		$this->persist_offers( '3.0.0', '3.0.0' );

		$current = $this->project( 'plugin', new RepositoryReleaseNativeTargetStatus( true, '', 'same', 1_700_000_000 ) );
		self::assertSame( '', $current->latest_version() );
		self::assertFalse( $current->update_available() );

		$older = $this->project( 'theme', new RepositoryReleaseNativeTargetStatus( true, '', 'older', 1_700_000_000 ) );
		self::assertFalse( $older->update_available() );

		$offered = $this->project( 'plugin', new RepositoryReleaseNativeTargetStatus( true, '2.5.0', 'newer', 1_700_000_000 ) );
		self::assertSame( '2.5.0', $offered->latest_version() );
		self::assertTrue( $offered->update_available() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_persisted_offers_that_are_not_newer_are_ignored(): void {
		foreach ( array( '1.0.0', '0.9.0', '' ) as $version ) {
			$this->persist_offers( $version, $version );
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				$status = $this->project( $type, self::unchecked() );

				self::assertSame( '', $status->latest_version(), $type . ' ' . $version );
				self::assertFalse( $status->update_available(), $type . ' ' . $version );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failures_blockers_and_ineligible_packages_never_project_the_persisted_offer(): void {
		$this->persist_offers( '3.0.0', '3.0.0' );
		$unchecked = self::unchecked();
		$cases     = array(
			'native failure'    => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, new RepositoryReleaseNativeTargetStatus( true, failure_code: 'github_updater_check_failed' ) ),
			'registrar failure' => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, $unchecked, registrar_failure: 'release_target_unavailable' ),
			'preflight blocked' => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, new RepositoryReleaseNativeTargetStatus( true, '', '', null, '', 'package_header_missing', 'v3.1.0', '3.1.0' ) ),
			'inactive target'   => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, new RepositoryReleaseNativeTargetStatus( false ) ),
			'no target'         => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, null ),
			'ineligible'        => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, $unchecked, eligible: false ),
			'updates off'       => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, $unchecked, policy: DeploymentPolicy::DISABLED ),
			'incompatible'      => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, $unchecked, subdirectory: 'nested' ),
			'invalid config'    => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, $unchecked, configured: false ),
			'branch source'     => fn ( string $type ): ReleaseTrackingStatus => $this->project( $type, $unchecked, source: PackageSource::BRANCH ),
		);
		foreach ( $cases as $name => $project ) {
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				$status = $project( $type );

				self::assertFalse( $status->update_available(), $name . ' ' . $type );
				self::assertNotSame( '3.0.0', $status->latest_version(), $name . ' ' . $type );
			}
		}
	}

	public function test_candidate_validation_preserves_php_and_wordpress_incompatibility_reasons(): void {
		foreach ( array( 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) as $code ) {
			$native = new RepositoryReleaseNativeTargetStatus(
				true,
				version_relationship: 'newer',
				candidate_code: $code,
				candidate_release_tag: 'v2.0.0',
				candidate_release_version: '2.0.0',
				candidate_package_header_version: '2.0.0'
			);
			$status = $this->project( 'plugin', $native );

			self::assertNotNull( $status->preflight(), $code );
			self::assertSame( $code, $status->preflight()->reason_code() );
		}
	}

	/** The status a selected updater reports before any check has run in this request. */
	private static function unchecked(): RepositoryReleaseNativeTargetStatus {
		return new RepositoryReleaseNativeTargetStatus( true );
	}

	private function persist_offers( string $plugin_version, string $theme_version ): void {
		require_once dirname( __DIR__, 2 ) . '/Admin/ReleaseManagement/PersistedOfferVersionWordPressFunctions.php';
		$GLOBALS['ran_booster_test_site_transients'] = array(
			'update_plugins' => (object) array(
				'response' => array(
					self::PLUGIN => (object) array(
						'plugin'      => self::PLUGIN,
						'new_version' => $plugin_version,
						'package'     => 'plugin-offer',
					),
				),
			),
			'update_themes'  => (object) array(
				'response' => array(
					self::THEME => array(
						'theme'       => self::THEME,
						'new_version' => $theme_version,
						'package'     => 'theme-offer',
					),
				),
			),
		);
	}

	private function project(
		string $type,
		?RepositoryReleaseNativeTargetStatus $native,
		string $registrar_failure = '',
		bool $eligible = true,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL,
		?string $subdirectory = null,
		bool $configured = true,
		PackageSource $source = PackageSource::RELEASE_ASSET
	): ReleaseTrackingStatus {
		require_once dirname( __DIR__, 2 ) . '/WordPress/ManagedReleaseRuntimeWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$identifier = 'plugin' === $type ? self::PLUGIN : self::THEME;
		$root       = 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $identifier );
		$path       = 'plugin' === $type
			? rtrim( $root, '/\\' ) . '/' . $identifier
			: rtrim( $root, '/\\' ) . '/' . $identifier . '/style.css';
		if ( $eligible ) {
			if ( ! is_dir( dirname( $path ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp package header directory.
				mkdir( dirname( $path ), 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated temp header fixture.
			file_put_contents( $path, "<?php\n/*\nUpdate URI: https://github.com/owner/example\n*/\n" );
		} elseif ( is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated temp header fixture to test ineligible path.
			unlink( $path );
		}
		$package = $this->package( $identifier, $policy, $subdirectory, $source );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store     = new RuntimeReleaseStore(
			$configured
				? array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( 'plugin' === $type ? 'example' : self::THEME, 'plugin' === $type ? 'example.php' : 'style.css' ) )
				: array()
		);
		$reads     = function (): never {
			++$this->provider_reads;
			throw new \LogicException( 'Status projection must not read the provider.' );
		};
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider( 'gh', 'https://github.com/', $reads, $reads ) ) );
		$providers->seal();
		$lock      = $this->createStub( WordPressUpdaterLock::class );
		$guard     = new RepositorySourceGuard( new \stdClass(), $this->createStub( Database::class ) );
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers, $guard );
		if ( null !== $native ) {
			( new \ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'targets' ) )->setValue( $registrar, array( $type . "\0" . $identifier => self::target( $native ) ) );
		}
		if ( '' !== $registrar_failure ) {
			( new \ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'failures' ) )->setValue( $registrar, array( $type . "\0" . $identifier => $registrar_failure ) );
		}
		$facade = new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			source_guard: $guard
		);

		return $facade->status( $type, $identifier );
	}

	private static function target( RepositoryReleaseNativeTargetStatus $status ): RepositoryReleaseNativeTarget {
		return new class( $status ) implements RepositoryReleaseNativeTarget {
			public function __construct( private RepositoryReleaseNativeTargetStatus $current ) {
			}

			public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
				unset( $runtime_provider, $repository_identity, $channel );
				return false;
			}

			public function register(): bool {
				return true;
			}

			public function status(): RepositoryReleaseNativeTargetStatus {
				return $this->current;
			}

			public function refresh(): bool {
				throw new \LogicException( 'Status projection must not refresh the target.' );
			}
		};
	}

	private function package( string $identifier, DeploymentPolicy $policy, ?string $subdirectory, PackageSource $source ): Package {
		$package = $this->createStub( \RAN\AbstractPackage::class );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( self::THEME === $identifier ? self::THEME : 'example' );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/example', '123456789', 'main' ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '123456789' );
		$package->method( 'get_version' )->willReturn( '1.0.0' );
		$package->method( 'get_subdirectory' )->willReturn( $subdirectory );

		return $package;
	}
}
