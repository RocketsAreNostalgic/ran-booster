<?php
/**
 * Runtime integration tests for persisted/stale managed offer authority fences, native diagnostics refresh, and read-only check throttling.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseOfferAndRefreshTest extends ManagedReleaseRuntimeTestCase {

	public function test_stale_managed_offers_fail_closed_when_target_registration_fails(): void {
		$plugin  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $plugin ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $plugin );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $theme );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array(
					"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
					"theme\0example-theme"           => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
				)
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				target_factory: static function (): never {
					throw new \RuntimeException( 'target rejected' );
				}
			)
		);
		$registrar->register();
		$incoming = new \WP_Error( 'download_failed', 'Download already failed.' );
		self::assertSame(
			$incoming,
			$registrar->authorize_native_download( $incoming, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		foreach (
			array(
				self::NATIVE_EXTRA,
				array(
					'theme'  => 'example-theme',
					'action' => 'update',
					'type'   => 'theme',
				),
			) as $extra
		) {
			$this->assert_native_authority_error(
				$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra )
			);
			$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
		}
	}

	public function test_stale_offer_fails_closed_after_package_returns_to_branch(): void {
		$release       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$branch        = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		[ $registrar ] = $this->native_plugin_registrar( $release, $branch );

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_registered_release_target_fails_closed_when_abranch_companion_is_recorded(): void {
		$release       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar ] = $this->native_plugin_registrar( $release );
		$this->package(
			'theme',
			'branch-theme',
			'branch-theme',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_branch_managed_target_never_enters_native_release_mutation_fence(): void {
		$branch               = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		[ $registrar, $lock ] = $this->native_plugin_registrar( $branch );
		$incoming             = '/tmp/branch-artifact.zip';

		self::assertSame(
			$incoming,
			$registrar->authorize_native_download( $incoming, $incoming, new \stdClass(), self::NATIVE_EXTRA )
		);
		self::assertSame( $incoming, $registrar->fence_native_mutation( $incoming, self::NATIVE_EXTRA ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_registered_target_fails_closed_when_its_management_row_disappears(): void {
		$release       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar ] = $this->native_plugin_registrar(
			$release,
			static function (): Package {
				throw new PluginNotFound();
			}
		);

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_unmanaged_plugin_and_theme_offers_remain_word_press_owned(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$themes->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();

		foreach (
			array(
				self::NATIVE_EXTRA,
				array(
					'theme'  => 'example-theme',
					'action' => 'update',
					'type'   => 'theme',
				),
			) as $extra
		) {
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
			self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		}
	}

	public function test_managed_offer_fails_closed_when_repository_read_is_uncertain(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new \RuntimeException( 'read failed' ) );
		$registrar = $this->registrar(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_inactive_or_throwing_target_diagnostics_fence_native_update(): void {
		$package                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$facade->replace_diagnostics( array( 'state' => 'inactive' ) );

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$facade->replace_diagnostics( array( 'state' => 'inactive' ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$facade->fail_diagnostics();
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$facade->fail_diagnostics();
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_selected_target_with_unavailable_release_state_still_owns_its_offer(): void {
		$package                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$facade->replace_diagnostics( array( 'state' => 'unavailable' ) );

		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	public function test_persisted_managed_offer_requires_an_active_exact_native_target(): void {
		$package                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, , $target ] = $this->native_plugin_registrar( $package );
		$active                   = (object) array(
			'response'  => array( self::NATIVE_PLUGIN => (object) array() ),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $active )->response );

		$target->replace_diagnostics( array( 'state' => 'inactive' ) );
		$inactive = (object) array(
			'response'  => array( self::NATIVE_PLUGIN => (object) array() ),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);
		$filtered = $registrar->suppress_unauthorized_plugin_offers( $inactive );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$target->fail_diagnostics();
		$throwing = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $throwing )->response );
	}

	public function test_persisted_plugin_and_theme_offers_are_suppressed_without_native_capability(): void {
		$plugin  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $plugin ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $plugin );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $theme );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array(
					"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
					"theme\0example-theme"           => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
				)
			),
			new RuntimeUpdaterLock(),
			$this->metadata_only_registry()
		);
		$registrar->register();
		$plugin_offers = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );
		$theme_offers  = (object) array( 'response' => array( 'example-theme' => (object) array() ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $plugin_offers )->response );
		self::assertArrayNotHasKey( 'example-theme', $registrar->suppress_unauthorized_theme_offers( $theme_offers )->response );
	}

	public function test_persisted_managed_offers_fail_closed_after_source_change_or_repository_failure(): void {
		$branch  = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $branch ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$offers    = (object) array(
			'response'  => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$unavailable = $this->createStub( PluginRepository::class );
		$unavailable->method( 'all_deployment_plugins' )->willThrowException( new \RuntimeException( 'read failed' ) );
		$registrar = $this->registrar(
			$unavailable,
			$themes,
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$offers    = (object) array(
			'response'  => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );
	}

	public function test_absent_offer_costs_no_authority_read_but_present_unauthorized_offer_is_removed(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$reads   = 0;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$reads, $package ): Package {
				++$reads;

				return $package;
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		// No managed release configuration, so the package has no authority and its offer is unauthorized.
		$registrar = $this->registrar( $plugins, $themes, new RuntimeReleaseStore(), new RuntimeUpdaterLock(), $this->release_metadata_registry() );

		$absent = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( 'unmanaged/other.php' => (object) array() ) ) );
		self::assertSame( 0, $reads );
		self::assertArrayHasKey( 'unmanaged/other.php', $absent->response );

		$present = $registrar->suppress_unauthorized_plugin_offers(
			(object) array(
				'response' => array(
					self::NATIVE_PLUGIN   => (object) array(),
					'unmanaged/other.php' => (object) array(),
				),
			)
		);
		self::assertSame( 1, $reads );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $present->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $present->response );
	}

	public function test_repository_failure_suppresses_only_targets_registered_by_core_this_request(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$reads   = 0;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
			static function () use ( &$reads, $package ): array {
				if ( 0 < $reads++ ) {
					throw new \RuntimeException( 'read failed' );
				}

				return array( self::NATIVE_PLUGIN => $package );
			}
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();
		$offers = (object) array(
			'response' => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );

		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
	}

	public function test_repository_failure_still_suppresses_aquarantined_legacy_release_offer(): void {
		$nested  = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			subdirectory: 'packages/example'
		);
		$reads   = 0;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
			static function () use ( &$reads, $nested ): array {
				if ( 0 < $reads++ ) {
					throw new \RuntimeException( 'read failed' );
				}

				return array( self::NATIVE_PLUGIN => $nested );
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();
		$offers = (object) array(
			'response' => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );

		self::assertSame( 'subdirectory_not_supported', $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
	}

	public function test_previously_registered_target_becoming_nested_loses_its_offer_and_native_mutation_authority(): void {
		$registered    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$nested        = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			subdirectory: 'packages/example'
		);
		$live          = $registered;
		[ $registrar ] = $this->native_plugin_registrar(
			$registered,
			static function () use ( &$live ): Package {
				return $live;
			}
		);
		$live          = $nested;
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );

		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $offers )->response );
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	public function test_runtime_release_provider_default_target_accepts_the_named_contract_arguments(): void {
		$providers = $this->release_metadata_registry();
		$provider  = $providers->require_capability( 'gh', \RAN\RepositoryProvider\RepositoryReleaseSupport::class );
		$bridge    = RuntimeReleaseProvider::bridge( $providers );
		$target    = $bridge->create_native_target(
			'gh',
			$provider,
			'plugin',
			new RepositoryReference( 'owner/example', '123456789', false, null ),
			'/tmp/example/example.php',
			'example/example.php',
			'stable',
			'manual'
		);

		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $target );
		self::assertTrue( $target->register() );
	}

	public function test_facade_projects_native_diagnostics_and_refreshes_only_exact_release_revision(): void {
		$package = $this->package(
			'theme',
			'example-theme',
			'example-theme',
			DeploymentPolicy::AUTOMATIC
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $package ) );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store     = new RuntimeReleaseStore(
			array(
				"theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
			)
		);
		$updater   = new RuntimeUpdaterFacade(
			diagnostics: array(
				'state'                => 'ready',
				'code'                 => 'release_available',
				'offered_version'      => '2.0.0',
				'last_check'           => 1_700_000_000,
				'installed_version'    => '1.0.0',
				'version_relationship' => 'newer',
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
				target_factory: static fn ( mixed ...$options ): object => $updater
			),
		);
		$registrar->register();
		$refreshes     = array();
		$answer        = new \stdClass();
		$answer->value = self::scoped_report();
		$lock          = new RuntimeUpdaterLock();
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function ( mixed $value, string $type, string $identifier ) use ( &$refreshes, $answer ): mixed {
				unset( $value );
				$refreshes[] = array( $type, $identifier );
				return $answer->value;
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$this->release_metadata_registry()
		);

		$status = $facade->status( 'theme', 'example-theme' );

		self::assertSame( '123456789', $status->provider_repository_id() );
		self::assertSame( '2.0.0', $status->latest_version() );
		self::assertSame( 'stable', $status->channel() );
		self::assertTrue( $status->update_available() );
		// This fixture's updater emits no observation, so even its success report is not a completed check.
		self::assertSame( 'refresh_unchecked', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		self::assertSame( array( array( 'theme', 'example-theme' ) ), $refreshes );
		$target = $registrar->target( 'theme', 'example-theme' );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $target );
		// The scoped filter resets only its own target, so the whole-type target refresh never runs.
		self::assertSame( 0, $updater->refreshes() );
		// An updater that does not answer, or answers without a report, fails with no type-wide fallback.
		foreach ( array( null, 'yes', array( 'status' => 'succeeded' ), array( 'reason' => 'update_available' ) ) as $unanswered ) {
			$answer->value = $unanswered;
			self::assertSame( 'refresh_failed', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		}
		self::assertCount( 5, $refreshes );
		self::assertFalse( $facade->refresh( 'theme', 'example-theme', 2 )->successful() );
		self::assertCount( 5, $refreshes );
		self::assertSame( 0, $updater->refreshes() );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	/** @return array<string, mixed> A scoped refresh report as the updater's refresh_target_v1 filter answers. */
	private static function scoped_report( string $status = 'succeeded', string $reason = 'update_available' ): array {
		return array(
			'status'                    => $status,
			'reason'                    => $reason,
			'policy'                    => 'manual',
			'relationship'              => null,
			'installed_version'         => '1.0.0',
			'candidate_version'         => null,
			'offered_version'           => null,
			'candidate_validation_code' => null,
			'offered'                   => false,
		);
	}

	/**
	 * A scoped refresh as the updater runs it: it emits its check observation, then answers its report.
	 *
	 * @return \Closure(): array<string, mixed>
	 */
	private static function observed_refresh( ManagedReleaseTargetRegistrar $registrar, string $status = 'succeeded', string $reason = 'no_newer_candidate' ): \Closure {
		return static function () use ( $registrar, $status, $reason ): array {
			$check_id = str_repeat( 'f', 32 );
			$registrar->activity_check_started(
				array(
					'check_id'            => $check_id,
					'network_id'          => 1,
					'blog_id'             => 1,
					'target_type'         => 'plugin',
					'installed_identity'  => self::NATIVE_PLUGIN,
					'provider_code'       => 'github',
					'repository_identity' => '123456789',
					'channel'             => 'stable',
					'binding_hash'        => str_repeat( 'b', 64 ),
				)
			);
			$registrar->activity_check_completed(
				array(
					'check_id'                  => $check_id,
					'status'                    => $status,
					'reason'                    => $reason,
					'relationship'              => null,
					'installed_version'         => '1.0.0',
					'candidate_version'         => null,
					'offered_version'           => null,
					'candidate_validation_code' => null,
					'rejections'                => array(),
					'fault'                     => null,
				)
			);

			return self::scoped_report( $status, $reason );
		};
	}

	/** @return array<string, array{0:string, 1:string, 2:string, 3?:bool}> */
	public static function observed_check_outcomes(): array {
		return array(
			'disabled'      => array( 'skipped', 'policy_disabled', 'refresh_skipped_disabled' ),
			'forced off'    => array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
			'not admitted'  => array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			'rejected'      => array( 'rejected', 'candidate_rejected', 'refresh_rejected' ),
			'failed'        => array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			'rate limited'  => array( 'failed', 'release_list_failed', 'refresh_rate_limited', true ),
			'inspect limit' => array( 'failed', 'candidate_inspection_failed', 'refresh_rate_limited', true ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'observed_check_outcomes' )]
	public function test_refresh_never_reports_success_for_a_check_that_did_not_succeed( string $status, string $reason, string $code, bool $rate_limited = false ): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		// No Activity store: the outcome must not depend on Activity recording.
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $registrar, $status, $reason, $rate_limited ): array {
				$check_id = str_repeat( 'c', 32 );
				$registrar->activity_check_started(
					array(
						'check_id'            => $check_id,
						'network_id'          => 1,
						'blog_id'             => 1,
						'target_type'         => 'plugin',
						'installed_identity'  => self::NATIVE_PLUGIN,
						'provider_code'       => 'github',
						'repository_identity' => '123456789',
						'channel'             => 'stable',
						'binding_hash'        => str_repeat( 'b', 64 ),
					)
				);
				$registrar->activity_check_completed(
					array(
						'check_id'                  => $check_id,
						'status'                    => $status,
						'reason'                    => $reason,
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
						'rejections'                => array(),
						'fault'                     => $rate_limited ? array(
							'reason'      => 'rate_limited',
							'retry_after' => null,
							'http_status' => 429,
						) : null,
					)
				);

				return self::scoped_report( $status, $reason );
			}
		);
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( $rate_limited ? 'rate_limited' : $reason, $result->check_reason() );
	}

	public function test_a_refresh_that_observes_no_check_does_not_reuse_the_previous_outcome(): void {
		$package     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store             = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$updater           = new \stdClass();
		$updater->observed = array( 'skipped', 'policy_disabled' );
		$updater->report   = self::scoped_report( 'skipped', 'policy_disabled' );
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $registrar, $updater ): array {
				if ( null === $updater->observed ) {
					return $updater->report;
				}
				$check_id = str_repeat( 'd', 32 );
				$registrar->activity_check_started(
					array(
						'check_id'            => $check_id,
						'network_id'          => 1,
						'blog_id'             => 1,
						'target_type'         => 'plugin',
						'installed_identity'  => self::NATIVE_PLUGIN,
						'provider_code'       => 'github',
						'repository_identity' => '123456789',
						'channel'             => 'stable',
						'binding_hash'        => str_repeat( 'b', 64 ),
					)
				);
				$registrar->activity_check_completed(
					array(
						'check_id'                  => $check_id,
						'status'                    => $updater->observed[0],
						'reason'                    => $updater->observed[1],
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
						'rejections'                => array(),
						'fault'                     => null,
					)
				);

				return $updater->report;
			}
		);
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		self::assertSame( 'refresh_skipped_disabled', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );

		// A success the updater observed completes the check.
		foreach ( array( 'update_available', 'no_newer_candidate', 'no_candidates' ) as $success ) {
			$updater->observed = array( 'succeeded', $success );
			$updater->report   = self::scoped_report( 'succeeded', $success );
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $success );
		}

		// An unobserved, mismatched or unknown success never reads as a completed check, and the previous outcome is not reused.
		foreach ( array(
			'unobserved' => array( null, 'update_available' ),
			'mismatched' => array( array( 'succeeded', 'no_candidates' ), 'update_available' ),
			'unknown'    => array( array( 'succeeded', 'something_new' ), 'something_new' ),
		) as $case => [ $observed, $reported ] ) {
			$updater->observed = $observed;
			$updater->report   = self::scoped_report( 'succeeded', $reported );
			$unchecked         = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $unchecked->code(), $unchecked->check_reason() ), $case );
		}
		$updater->observed = null;

		// A busy runtime emits no observation; its report is the answer.
		$updater->report = self::scoped_report( 'failed', 'runtime_busy' );
		$busy            = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( 'refresh_check_failed', 'runtime_busy' ), array( $busy->code(), $busy->check_reason() ) );

		// A runtime displaced after observing a success reports the loss, which wins.
		$updater->observed = array( 'succeeded', 'no_newer_candidate' );
		$updater->report   = self::scoped_report( 'failed', 'runtime_liveness_lost' );
		$lost              = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( 'refresh_check_failed', 'runtime_liveness_lost' ), array( $lost->code(), $lost->check_reason() ) );
	}

	/** @return array<string, array{0:DeploymentPolicy, 1:?array<string, mixed>, 2:string, 3:string, 4:bool, 5?:bool}> */
	public static function read_only_check_answers(): array {
		$report = static fn ( string $status, string $reason, ?string $candidate = null ): array => array(
			'status'                    => $status,
			'reason'                    => $reason,
			'policy'                    => 'disabled',
			'relationship'              => null === $candidate ? null : 'newer',
			'installed_version'         => '1.0.0',
			'candidate_version'         => $candidate,
			'candidate_validation_code' => null,
			'offered'                   => false,
		);

		return array(
			'newer release'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'refresh_newer_while_off', 'newer_release_observed', true ),
			'no newer release'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate' ), 'refresh_current_while_off', 'no_newer_candidate', true ),
			'no candidates'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_candidates' ), 'refresh_current_while_off', 'no_candidates', true ),
			'rejected'               => array( DeploymentPolicy::DISABLED, $report( 'rejected', 'candidate_rejected' ), 'refresh_rejected', 'candidate_rejected', true ),
			'failed'                 => array( DeploymentPolicy::DISABLED, $report( 'failed', 'release_list_failed' ), 'refresh_check_failed', 'release_list_failed', true ),
			'rate limited'           => array( DeploymentPolicy::DISABLED, $report( 'failed', 'release_list_failed' ), 'refresh_rate_limited', 'rate_limited', true, true ),
			'inspect limit'          => array( DeploymentPolicy::DISABLED, $report( 'failed', 'candidate_inspection_failed' ), 'refresh_rate_limited', 'rate_limited', true, true ),
			'busy'                   => array( DeploymentPolicy::DISABLED, $report( 'failed', 'runtime_busy' ), 'refresh_check_failed', 'runtime_busy', true ),
			'forced off'             => array( DeploymentPolicy::DISABLED, $report( 'skipped', 'policy_forced_off' ), 'refresh_skipped_forced_off', 'policy_forced_off', true ),
			'older runtime'          => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'offer claimed'          => array( DeploymentPolicy::DISABLED, array_replace( $report( 'succeeded', 'newer_release_observed', '2.0.0' ), array( 'offered' => true ) ), 'release_refreshed', '', false ),
			'not an array'           => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'unobserved claim'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate' ) + array( 'unobserved' => true ), 'refresh_unchecked', 'check_not_observed', true ),
			'bad reason'             => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'Bad Reason' ), 'release_refreshed', '', false ),
			'unknown reason'         => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'something_new' ), 'refresh_unchecked', 'something_new', true ),
			'manual is not asked'    => array( DeploymentPolicy::MANUAL, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
			'automatic is not asked' => array( DeploymentPolicy::AUTOMATIC, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
		);
	}

	/**
	 * @param array<string, mixed>|null $report What the updater's read-only check filter answered.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'read_only_check_answers' )]
	public function test_check_releases_asks_the_read_only_check_only_while_updates_are_off( DeploymentPolicy $policy, ?array $report, string $code, string $check_reason, bool $answered, bool $rate_limited = false ): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar, , $target]                      = $this->native_plugin_registrar( $package, activity: $activity );
		$plugins                                     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store    = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$asked    = 0;
		$native   = 0;
		$identity = array(
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( &$native, $registrar, $identity ): array {
				++$native;
				// The scoped refresh emits its own observation, as a native check does.
				$registrar->activity_check_started( array( 'check_id' => str_repeat( 'f', 32 ) ) + $identity );
				$registrar->activity_check_completed(
					array(
						'check_id'                  => str_repeat( 'f', 32 ),
						'status'                    => 'succeeded',
						'reason'                    => 'no_newer_candidate',
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
						'rejections'                => array(),
						'fault'                     => null,
					)
				);
				return self::scoped_report( 'succeeded', 'no_newer_candidate' );
			}
		);
		$this->stub_filter(
			'ran_wp_release_updater_check_releases_v1',
			static function () use ( &$asked, $registrar, $report, $identity, $rate_limited ): ?array {
				++$asked;
				// The updater emits the same observation actions as a native check.
				if ( null !== $report && ! isset( $report['unobserved'] ) && ! in_array( $report['reason'], array( 'policy_forced_off', 'runtime_busy', 'Bad Reason', 'something_new' ), true ) ) {
					$registrar->activity_check_started( array( 'check_id' => str_repeat( 'e', 32 ) ) + $identity );
					$registrar->activity_check_completed(
						array(
							'check_id'                  => str_repeat( 'e', 32 ),
							'status'                    => $report['status'],
							'reason'                    => $report['reason'],
							'relationship'              => $report['relationship'],
							'installed_version'         => $report['installed_version'],
							'candidate_version'         => $report['candidate_version'],
							'offered_version'           => null,
							'candidate_validation_code' => null,
							'rejections'                => array(),
							'fault'                     => $rate_limited ? array(
								'reason'      => 'rate_limited',
								'retry_after' => null,
								'http_status' => 429,
							) : null,
						)
					);
				}

				return $report;
			}
		);
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

		self::assertSame( $code, $result->code() );
		self::assertSame( $check_reason, $result->check_reason() );
		self::assertSame( DeploymentPolicy::DISABLED === $policy ? 1 : 0, $asked );
		// An answered check never also runs the scoped refresh, so Activity records it once.
		self::assertSame( $answered ? 0 : 1, $native );
		// Check releases never refreshes the whole target, whose refresh clears WordPress's cached
		// update check, nor uses the facade's own cache invalidation on any path.
		self::assertSame( 0, $target->refreshes() );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		if ( 'release_refreshed' === $code ) {
			// Nothing answered, or updates are on: the scoped refresh, never an up-to-date claim.
			self::assertTrue( $result->successful() );
			return;
		}
		self::assertFalse( $result->successful(), 'A check made while updates are off is never a success.' );
		self::assertSame( 'refresh_newer_while_off' === $code ? '2.0.0' : '', $result->detail() );
		if ( 'newer_release_observed' !== $check_reason ) {
			return;
		}
		$completions = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( 'succeeded', $completions[0]['args'][0] );
		self::assertSame( 'newer_release_observed', $completions[0]['args'][1] );
		self::assertSame( 'established', $completions[0]['args'][5] );
		// The Activity facts feed the past-observation row, which is never an offer.
		self::assertSame(
			array(
				'version' => '2.0.0',
				'at'      => '2026-11-13 10:00:00',
			),
			\RAN\Admin\PastReleaseObservation::from_record(
				array(
					'facts'   => $completions[0]['args'][4],
					'sort_at' => '2026-11-13 10:00:00',
				)
			)
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_the_default_read_only_check_calls_the_updater_filter_once_a_minute_per_package(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$report                                 = array(
			'status'            => 'succeeded',
			'reason'            => 'no_newer_candidate',
			'offered'           => false,
			'candidate_version' => null,
		);
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => null,
		);
		$package                                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		[$registrar]                            = $this->native_plugin_registrar( $package );
		$plugins                                = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => ( self::observed_refresh( $registrar ) )() );
		$facade = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
		$state  = &$GLOBALS['ran_booster_read_only_check'];

		// An updater that does not answer, or answers with something that is not a report, is not
		// throttled, and falls back to the scoped refresh.
		$unanswered = array(
			null,
			'yes',
			true,
			array(
				'reason'  => 'no_newer_candidate',
				'offered' => false,
			),
		);
		foreach ( $unanswered as $answer ) {
			$state['answer'] = $answer;
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		}
		self::assertCount( 4, $state['calls'] );
		self::assertSame( array(), $state['transients'] );
		self::assertSame( array( 'ran_wp_release_updater_check_releases_v1', null, 'plugin', self::NATIVE_PLUGIN ), $state['calls'][0] );

		// A failed, unadmitted, unobserved or forced-off check starts no cooldown, so each retry reaches the updater again.
		$retried = array(
			array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			array( 'succeeded', 'no_newer_candidate', 'refresh_unchecked' ),
			array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
		);
		foreach ( $retried as [$status, $reason, $code] ) {
			$state['answer'] = array_replace(
				$report,
				array(
					'status' => $status,
					'reason' => $reason,
				)
			);

			$failed = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			$retry  = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( $code, $failed->code() );
			self::assertSame( $code, $retry->code() );
		}
		self::assertCount( 12, $state['calls'] );
		self::assertSame( array(), $state['transients'] );

		// Each completed check, observed as the updater observes it, starts the cooldown.
		$completed = array(
			array( 'succeeded', 'newer_release_observed', 'newer', '2.0.0', 'refresh_newer_while_off' ),
			array( 'succeeded', 'no_newer_candidate', null, null, 'refresh_current_while_off' ),
			array( 'rejected', 'candidate_rejected', null, null, 'refresh_rejected' ),
		);
		foreach ( $completed as $index => [$status, $reason, $relationship, $candidate, $code] ) {
			$state['transients'] = array();
			$state['answer']     = static function () use ( $registrar, $report, $status, $reason, $relationship, $candidate ): array {
				$check_id = str_repeat( 'e', 32 );
				$registrar->activity_check_started(
					array(
						'check_id'            => $check_id,
						'network_id'          => 1,
						'blog_id'             => 1,
						'target_type'         => 'plugin',
						'installed_identity'  => self::NATIVE_PLUGIN,
						'provider_code'       => 'github',
						'repository_identity' => '123456789',
						'channel'             => 'stable',
						'binding_hash'        => str_repeat( 'b', 64 ),
					)
				);
				$registrar->activity_check_completed(
					array(
						'check_id'                  => $check_id,
						'status'                    => $status,
						'reason'                    => $reason,
						'relationship'              => $relationship,
						'installed_version'         => '1.0.0',
						'candidate_version'         => $candidate,
						'offered_version'           => null,
						'candidate_validation_code' => null,
						'rejections'                => array(),
						'fault'                     => null,
					)
				);

				return array_replace(
					$report,
					array(
						'status'            => $status,
						'reason'            => $reason,
						'candidate_version' => $candidate,
					)
				);
			};

			$first  = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			$second = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

			self::assertSame( $code, $first->code() );
			self::assertCount( 13 + ( 2 * $index ), $state['calls'], 'The second click inside the minute never reaches the updater.' );
			self::assertCount( 1, $state['transients'] );
			self::assertSame( 60, current( $state['transients'] ) );
			self::assertSame( 'refresh_recent', $second->code() );
			self::assertSame( 'cooldown_active', $second->check_reason() );

			// A non-skipped settings save bypasses the standalone cooldown to verify its saved inputs, then keeps the standalone cooldown active.
			$after_save  = $facade->refresh_after_save( 'plugin', self::NATIVE_PLUGIN, 1 );
			$third_click = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

			self::assertSame( $code, $after_save->code() );
			self::assertCount( 14 + ( 2 * $index ), $state['calls'], 'A post-save refresh must bypass the updates-off cooldown and reach the updater.' );
			self::assertSame( 'refresh_recent', $third_click->code() );
			self::assertSame( 'cooldown_active', $third_click->check_reason() );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_the_default_check_releases_asks_the_updater_to_refresh_only_its_target(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$package                                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[$registrar]                            = $this->native_plugin_registrar( $package );
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => self::observed_refresh( $registrar ),
		);
		$plugins                                = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry() );

		self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertSame( array( array( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', self::NATIVE_PLUGIN ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );

		// An older or absent updater leaves the filter unanswered: a failure, never a whole-type check.
		$GLOBALS['ran_booster_read_only_check']['answer'] = null;
		self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertCount( 2, $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	public function test_check_releases_fails_closed_on_a_malformed_refresh_report(): void {
		$package     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$answer = new \stdClass();
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): mixed => $answer->value );
		$facade  = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
		$reports = array(
			'empty reason'        => array_replace( self::scoped_report( 'failed' ), array( 'reason' => '' ) ),
			'empty success'       => array_replace( self::scoped_report(), array( 'reason' => '' ) ),
			'non-identifier'      => self::scoped_report( 'failed', 'Bad Reason' ),
			'unknown status'      => self::scoped_report( 'bogus', 'bogus' ),
			'missing offered'     => array_diff_key( self::scoped_report(), array( 'offered' => true ) ),
			'non-boolean offered' => array_replace( self::scoped_report(), array( 'offered' => 'yes' ) ),
		);

		$directory = sys_get_temp_dir() . '/ran-booster-refresh-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-28T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			foreach ( $reports as $case => $report ) {
				$answer->value = $report;
				self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $case );
			}
			$entries = array_column( $capture->snapshot()['entries'], 'line' );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
		// Each refusal writes one line holding only its code.
		self::assertSame( array_fill( 0, count( $reports ), '[ran-booster] scoped release refresh unanswered {"event":"release_refresh_unanswered"}' ), $entries );
	}

	public function test_a_refused_read_only_answer_never_vouches_for_the_refresh(): void {
		$package     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		// The scoped refresh claims the same success but emits no observation of its own.
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => self::scoped_report( 'succeeded', 'no_newer_candidate' ) );
		// The read-only check is observed, but its answer claims an offer, so it is refused.
		$this->stub_filter( 'ran_wp_release_updater_check_releases_v1', static fn (): array => array_replace( ( self::observed_refresh( $registrar ) )(), array( 'offered' => true ) ) );
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

		self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $result->code(), $result->check_reason() ) );
	}

	public function test_the_vendored_updater_still_registers_the_read_only_check_this_adoption_consumes(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a vendored local source file, not a remote URL.
		$updater_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/WordPress/NativePackageUpdater.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a vendored local source file, not a remote URL.
		$discovery_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/WordPress/ReleaseDiscoveryCoordinator.php' );
		$source           = $updater_source . "\n" . $discovery_source;

		self::assertStringContainsString( "add_filter( 'ran_wp_release_updater_check_releases_v1'", $source );
		foreach ( array( 'status', 'reason', 'policy', 'relationship', 'installed_version', 'candidate_version', 'candidate_validation_code' ) as $key ) {
			self::assertStringContainsString( "'$key'", $source );
		}
		self::assertStringContainsString( '$report[\'offered\']', $source );
		foreach ( array( 'newer_release_observed', 'runtime_busy', 'policy_forced_off', 'runtime_liveness_lost' ) as $reason ) {
			self::assertStringContainsString( "'$reason'", $source );
		}
		// Check releases on an enabled target uses the scoped refresh (#1267).
		self::assertStringContainsString( "add_filter( 'ran_wp_release_updater_refresh_target_v1'", $source );
		self::assertStringContainsString( "'offered_version'", $source );
		// Target refresh evicts only this target's cached offer without deleting the shared site transient.
		if ( 1 !== preg_match( '/public function refresh\(\): bool \{.*?\n\t\}/s', $source, $refresh ) ) {
			self::fail( 'The vendored updater no longer declares refresh().' );
		}
		self::assertSame( 1, substr_count( $refresh[0], 'evict_for_refresh(' ) );
		self::assertSame( 0, substr_count( $source, 'delete_site_transient(' ) );
	}
}
