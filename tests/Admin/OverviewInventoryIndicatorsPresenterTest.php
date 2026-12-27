<?php
/**
 * Behavioral contracts for OnboardingPresenter package indicators, working copies, and repository identity attention.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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

/** Verifies OnboardingPresenter package indicator breakdowns, working-copy detection, and repository identity attention. */
final class OverviewInventoryIndicatorsPresenterTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_automatic_unavailable_and_repository_identity_conflicts_sort_critical_first(): void {
		// Automatic, unavailable applies only to Branch + Automatic and fails closed on missing or throwing readiness.
		$plugins = $this->plugins(
			array(
				$this->package_stub( Plugin::class, 'gh', 'owner/rel', '1', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, 'rel-plugin/rel-plugin.php' ),
				$this->package_stub( Plugin::class, 'gh', 'owner/branch', '2', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, 'branch-plugin/branch-plugin.php' ),
			)
		);
		$themes  = $this->themes( array() );
		$both    = array(
			'automatic'             => 1,
			'automatic_unavailable' => 1,
		);
		foreach ( array(
			'unadmitted provider' => array(
				null,
				array(
					'gh' => array(
						'admitted' => false,
						'message'  => 'Unavailable',
					),
				),
				$both,
			),
			'throwing readiness'  => array(
				$this->readiness(
					$plugins,
					$themes,
					static function (): bool {
						throw new RuntimeException( 'Readiness exploded' );
					}
				),
				array(),
				$both,
			),
			'ready site'          => array(
				$this->readiness( $plugins, $themes, static fn (): bool => true, 'https://example.com/wp-json/ran-booster/v1/webhooks/gh' ),
				array(),
				array( 'automatic' => 2 ),
			),
		) as $case => list( $readiness, $provider_facts, $expected ) ) {
			$overview = $this->overview( array( 'gh' ), $plugins, $themes, $readiness, $provider_facts );
			self::assertSame( $expected, $this->segment_counts( $overview, 1 ), $case );
		}

		// Repository identity conflicts and missing repository IDs sort critical first.
		$pkg = fn ( string $provider, string $repo, string $id, PackageSource $source, DeploymentPolicy $policy ): Package => $this->package_stub( Package::class, $provider, $repo, $id, $source, $policy );
		$run = function ( array $packages ): array {
			$repo = $this->createStub( PluginRepository::class );
			$repo->method( 'all_booster_plugins' )->willReturn( $packages );
			return $this->overview( array( 'gh', 'bb' ), $repo, $this->themes( array() ) )['attention'];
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
		self::assertSame( 3, $conflicts['total'], 'identity conflicts total' );
		self::assertSame( array( true, false, false ), array_column( $conflicts['items'], 'critical' ), 'identity conflicts order' );
		self::assertSame( '/gh?panel=repositories#' . RepositoryTableRenderer::anchor( '01' ), $conflicts['items'][0]['url'], 'identity conflict anchor' );
		self::assertSame( 0, $run( array( $pkg( 'gh', 'owner/repo', '1', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ) ) )['total'], 'clean repository' );

		$missing = $run( array( $pkg( 'gh', 'owner/legacy', ' ', PackageSource::BRANCH, DeploymentPolicy::MANUAL ) ) );
		self::assertSame( 'No repository ID', $missing['items'][0]['badge'], 'missing repository id badge' );
		self::assertFalse( $missing['items'][0]['critical'], 'missing repository id criticality' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_package_indicators_classify_working_copies_automatic_unavailable_and_wordpress_state(): void {
		$root = sys_get_temp_dir() . '/ran-booster-overview-wc-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated working-copy fixture.
		mkdir( $root . '/wc-plugin/.git', 0700, true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR.
		define( 'WP_PLUGIN_DIR', $root );
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'rel-plugin/rel-plugin.php' );
		try {
			$plugins   = $this->plugins(
				array(
					$this->package_stub( Plugin::class, 'gh', 'owner/rel', '1', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, 'rel-plugin/rel-plugin.php' ),
					$this->package_stub( Plugin::class, 'gh', 'owner/branch', '2', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, 'branch-plugin/branch-plugin.php' ),
					$this->package_stub( Plugin::class, 'gh', 'owner/wc', '3', PackageSource::BRANCH, DeploymentPolicy::MANUAL, 'wc-plugin/wc-plugin.php' ),
				)
			);
			$themes    = $this->themes( array( $this->package_stub( Theme::class, 'gh', 'owner/disabled', '4', PackageSource::BRANCH, DeploymentPolicy::DISABLED, 'disabled-theme' ) ) );
			$readiness = $this->readiness( $plugins, $themes, static fn (): bool => true, 'http://localhost/wp-json/ran-booster/v1/webhooks/gh' );
			$overview  = $this->overview( array( 'gh' ), $plugins, $themes, $readiness );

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
			foreach ( array( '/wc-plugin/.git', '/wc-plugin', '' ) as $subdir ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
				rmdir( $root . $subdir );
			}
		}
	}

	/**
	 * @param list<string>                                                                                  $providers
	 * @param array<string, array{admitted:bool,message?:?string,source_kind?:?string,source_name?:?string}> $provider_facts
	 * @return array<string, mixed>
	 */
	private function overview( array $providers, PluginRepository $plugins, ThemeRepository $themes, ?WebhookReadiness $readiness = null, array $provider_facts = array() ): array {
		$tabs = array_map(
			static fn ( string $key ): array => array(
				'key'      => $key,
				'label'    => strtoupper( $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => in_array( $key, $providers, true ),
			),
			array_merge( array( 'portability', 'documentation', 'troubleshooting' ), $providers )
		);
		return ( new OnboardingPresenter( $readiness ) )->build_overview( $tabs, '/p', '/t', $plugins, $themes, null, null, $provider_facts );
	}

	/**
	 * @param array<string, mixed> $overview
	 * @return array<string, int>
	 */
	private function segment_counts( array $overview, int $index ): array {
		return array_column( $overview['inventory']['indicators'][ $index ]['segments'], 'count', 'key' );
	}

	/**
	 * @template T of Package
	 * @param class-string<T> $class_name
	 * @return T
	 */
	private function package_stub( string $class_name, string $provider, string $repo, string $repo_id, PackageSource $source, DeploymentPolicy $policy, ?string $identifier = null ): Package {
		$stub = $this->createStub( $class_name );
		$stub->method( 'get_provider_code' )->willReturn( $provider );
		$stub->method( 'get_provider_repository_id' )->willReturn( $repo_id );
		$stub->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $repo, $repo_id, 'main', false, null ) );
		$stub->method( 'get_source' )->willReturn( $source );
		$stub->method( 'get_deployment_policy' )->willReturn( $policy );
		if ( null !== $identifier ) {
			$stub->method( 'get_identifier' )->willReturn( $identifier );
		}
		return $stub;
	}

	/** @param callable(): bool $rest_available */
	private function readiness( PluginRepository $plugins, ThemeRepository $themes, callable $rest_available, ?string $callback_url = null ): WebhookReadiness {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		return new WebhookReadiness( $plugins, $themes, $secrets, $this->createStub( Database::class ), $rest_available, null !== $callback_url ? static fn (): string => $callback_url : null );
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
				return OverviewInventoryIndicatorsPresenterTest::indexed( $this->packages, 'plugin-', $source );
			}
		};
	}

	/** @param list<Theme> $packages */
	private function themes( array $packages ): ThemeRepository {
		return new class( $packages ) extends ThemeRepository {
			/** @param list<Theme> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_themes(): array {
				return OverviewInventoryIndicatorsPresenterTest::indexed( $this->packages, 'theme-', null );
			}
			public function all_deployment_themes( ?PackageSource $source = null ): array {
				return OverviewInventoryIndicatorsPresenterTest::indexed( $this->packages, 'theme-', $source );
			}
		};
	}

	/**
	 * @template T of Package
	 * @param list<T> $packages
	 * @return array<string, T>
	 */
	public static function indexed( array $packages, string $prefix, ?PackageSource $source ): array {
		$result = array();
		foreach ( $packages as $i => $pkg ) {
			if ( null === $source || $pkg->get_source() === $source ) {
				$result[ $prefix . $i ] = $pkg;
			}
		}
		return $result;
	}
}
