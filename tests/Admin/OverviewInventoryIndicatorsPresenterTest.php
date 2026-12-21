<?php
/**
 * Behavioral contracts for OnboardingPresenter package indicators, working copies, and repository identity attention.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OverviewInventoryIndicatorsPresenterTest extends TestCase {
	public function test_automatic_unavailable_applies_only_to_branch_automatic_and_fails_closed_on_missing_or_throwing_readiness(): void {
		$release_auto = $this->plugin_stub( 'rel-plugin/rel-plugin.php', 'owner/rel', '1', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC );
		$branch_auto  = $this->plugin_stub( 'branch-plugin/branch-plugin.php', 'owner/branch', '2', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$tabs         = $this->tabs( array( 'gh' ) );
		$plugins      = $this->plugins( array( $release_auto, $branch_auto ) );
		$themes       = $this->themes( array() );

		$unadmitted = ( new OnboardingPresenter() )->build_overview(
			$tabs,
			'/p',
			'/t',
			$plugins,
			$themes,
			null,
			null,
			array(
				'gh' => array(
					'admitted' => false,
					'message'  => 'Unavailable',
				),
			)
		);
		self::assertSame(
			array(
				'automatic'             => 1,
				'automatic_unavailable' => 1,
			),
			$this->segment_counts( $unadmitted, 1 )
		);

		$throwing_readiness = new WebhookReadiness(
			$plugins,
			$themes,
			$this->createStub( SecretsFile::class ),
			$this->createStub( Database::class ),
			static function (): bool {
				throw new RuntimeException( 'Readiness exploded' );
			}
		);
		$throwing           = ( new OnboardingPresenter( $throwing_readiness ) )->build_overview( $tabs, '/p', '/t', $plugins, $themes, null );
		self::assertSame(
			array(
				'automatic'             => 1,
				'automatic_unavailable' => 1,
			),
			$this->segment_counts( $throwing, 1 )
		);

		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		$ready_readiness = new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$this->createStub( Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		$ready           = ( new OnboardingPresenter( $ready_readiness ) )->build_overview( $tabs, '/p', '/t', $plugins, $themes, null );
		self::assertSame( array( 'automatic' => 2 ), $this->segment_counts( $ready, 1 ) );
	}

	public function test_package_indicators_classify_working_copies_automatic_unavailable_and_wordpress_state(): void {
		$root = sys_get_temp_dir() . '/ran-booster-overview-wc-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated working-copy fixture.
		mkdir( $root . '/wc-plugin/.git', 0700, true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR.
		define( 'WP_PLUGIN_DIR', $root );
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'rel-plugin/rel-plugin.php' );
		try {
			$release_auto   = $this->plugin_stub( 'rel-plugin/rel-plugin.php', 'owner/rel', '1', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC );
			$branch_auto    = $this->plugin_stub( 'branch-plugin/branch-plugin.php', 'owner/branch', '2', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
			$working_copy   = $this->plugin_stub( 'wc-plugin/wc-plugin.php', 'owner/wc', '3', PackageSource::BRANCH, DeploymentPolicy::MANUAL );
			$disabled_theme = $this->createStub( Theme::class );
			$disabled_theme->method( 'get_provider_code' )->willReturn( 'gh' );
			$disabled_theme->method( 'get_provider_repository_id' )->willReturn( '4' );
			$disabled_theme->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/disabled', '4', 'main', false, null ) );
			$disabled_theme->method( 'get_identifier' )->willReturn( 'disabled-theme' );
			$disabled_theme->method( 'get_source' )->willReturn( PackageSource::BRANCH );
			$disabled_theme->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::DISABLED );

			$plugins = $this->plugins( array( $release_auto, $branch_auto, $working_copy ) );
			$themes  = $this->themes( array( $disabled_theme ) );
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'webhook_profiles' )->willReturn( array() );
			$readiness = new WebhookReadiness(
				$plugins,
				$themes,
				$secrets,
				$this->createStub( Database::class ),
				static fn (): bool => true,
				static fn (): string => 'http://localhost/wp-json/ran-booster/v1/webhooks/gh'
			);
			$overview  = ( new OnboardingPresenter( $readiness ) )->build_overview( $this->tabs( array( 'gh' ) ), '/p', '/t', $plugins, $themes, null );

			self::assertSame(
				array(
					'releases'     => 1,
					'branch'       => 2,
					'working_copy' => 1,
				),
				$this->segment_counts( $overview, 0 )
			);
			self::assertSame(
				array(
					'automatic'             => 1,
					'automatic_unavailable' => 1,
					'manual'                => 1,
					'disabled'              => 1,
				),
				$this->segment_counts( $overview, 1 )
			);
			self::assertSame(
				array(
					'active'   => 1,
					'inactive' => 3,
				),
				$this->segment_counts( $overview, 2 )
			);
		} finally {
			unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
			rmdir( $root . '/wc-plugin/.git' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
			rmdir( $root . '/wc-plugin' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
			rmdir( $root );
		}
	}

	public function test_repository_identity_conflicts_and_missing_ids_sort_critical_first(): void {
		$pkg  = function ( string $provider, string $repo, string $id, PackageSource $source, DeploymentPolicy $policy ): Package {
			$stub = $this->createStub( Package::class );
			$stub->method( 'get_provider_code' )->willReturn( $provider );
			$stub->method( 'get_provider_repository_id' )->willReturn( $id );
			$stub->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $repo, $id, 'main', false, null ) );
			$stub->method( 'get_source' )->willReturn( $source );
			$stub->method( 'get_deployment_policy' )->willReturn( $policy );
			return $stub;
		};
		$tabs = $this->tabs( array( 'gh', 'bb' ) );
		$run  = function ( array $packages ) use ( $tabs ): array {
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_booster_plugins' )->willReturn( $packages );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_booster_themes' )->willReturn( array() );
			return ( new OnboardingPresenter() )->build_overview( $tabs, '', '', $plugins, $themes, null )['attention'];
		};

		$conflicts = $run(
			array(
				$pkg( 'gh', '/Owner/Split/', '01', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
				$pkg( 'gh', 'owner/split', '1', PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL ),
				$pkg( 'gh', 'owner/old-name', '7', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
				$pkg( 'gh', 'owner/new-name', '7', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC ),
				$pkg( 'gh', 'owner/fine', 'id ', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
				$pkg( 'gh', 'OWNER/fine/', 'id ', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
				$pkg( 'bb', 'owner/split', '2', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
			)
		);
		self::assertSame( 3, $conflicts['total'] );
		self::assertSame( array( true, false, false ), array_column( $conflicts['items'], 'critical' ) );
		self::assertSame( '/gh?panel=repositories#' . RepositoryTableRenderer::anchor( '01' ), $conflicts['items'][0]['url'] );
		self::assertSame( 0, $run( array( $pkg( 'gh', 'owner/repo', '1', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ) ) )['total'] );

		$missing = $run( array( $pkg( 'gh', 'owner/legacy', ' ', PackageSource::BRANCH, DeploymentPolicy::MANUAL ) ) );
		self::assertSame( 'No repository ID', $missing['items'][0]['badge'] );
		self::assertFalse( $missing['items'][0]['critical'] );
	}

	/**
	 * @param array<string, mixed> $overview
	 * @return array<string, int>
	 */
	private function segment_counts( array $overview, int $index ): array {
		return array_column( $overview['inventory']['indicators'][ $index ]['segments'], 'count', 'key' );
	}

	private function plugin_stub( string $id, string $repo, string $repo_id, PackageSource $source, DeploymentPolicy $policy ): Plugin {
		$stub = $this->createStub( Plugin::class );
		$stub->method( 'get_provider_code' )->willReturn( 'gh' );
		$stub->method( 'get_provider_repository_id' )->willReturn( $repo_id );
		$stub->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', $repo, $repo_id, 'main', false, null ) );
		$stub->method( 'get_identifier' )->willReturn( $id );
		$stub->method( 'get_source' )->willReturn( $source );
		$stub->method( 'get_deployment_policy' )->willReturn( $policy );
		return $stub;
	}

	/**
	 * @param list<string> $providers
	 * @return list<array{key: string, label: string, url: string, active: bool, provider: bool}>
	 */
	private function tabs( array $providers ): array {
		$tabs = array();
		foreach ( array_merge( array( 'portability', 'documentation', 'troubleshooting' ), $providers ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => strtoupper( $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => in_array( $key, $providers, true ),
			);
		}
		return $tabs;
	}

	/** @param list<Plugin> $packages */
	private function plugins( array $packages ): PluginRepository {
		return new class( $packages ) extends PluginRepository {
			/** @param list<Plugin> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_plugins(): array {
				return $this->packages;
			}
			public function all_deployment_plugins( ?PackageSource $source = null ): array {
				$result = array();
				foreach ( $this->packages as $i => $pkg ) {
					if ( null === $source || $pkg->get_source() === $source ) {
						$result[ 'plugin-' . $i ] = $pkg;
					}
				}
				return $result;
			}
		};
	}

	/** @param list<Theme> $packages */
	private function themes( array $packages ): ThemeRepository {
		return new class( $packages ) extends ThemeRepository {
			/** @param list<Theme> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_themes(): array {
				$result = array();
				foreach ( $this->packages as $i => $pkg ) {
					$result[ 'theme-' . $i ] = $pkg;
				}
				return $result;
			}
			public function all_deployment_themes( ?PackageSource $source = null ): array {
				$result = array();
				foreach ( $this->packages as $i => $pkg ) {
					if ( null === $source || $pkg->get_source() === $source ) {
						$result[ 'theme-' . $i ] = $pkg;
					}
				}
				return $result;
			}
		};
	}
}
