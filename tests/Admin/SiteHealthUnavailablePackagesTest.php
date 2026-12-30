<?php
/**
 * Behavioral tests for Booster's exception-only Site Health check for unavailable managed packages (#2801).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies Site Health registration decoupling, status/copy output, capability gating, and storage failure resilience. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class SiteHealthUnavailablePackagesTest extends TestCase {

	#[Before]
	public function set_up_site_health_globals(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
	}

	#[After]
	public function tear_down_site_health_globals(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_healthy_sites_omit_registration_and_direct_callback_returns_good(): void {
		$booster = $this->booster( array(), array() );

		self::assertSame( 'not-an-array', $booster->register_site_health_tests( 'not-an-array' ) );
		$registered = $booster->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $registered );
		self::assertArrayNotHasKey( 'ran_booster_unavailable_packages', $registered['direct'] );
		self::assertArrayNotHasKey( 'ran_booster_storage_site_origin', $registered['direct'] );

		$result = $booster->site_health_unavailable_packages_test();
		self::assertSame( 'good', $result['status'] );
		self::assertSame( 'ran_booster_unavailable_packages', $result['test'] );
		self::assertSame( '', $result['actions'] );
		self::assertSame( 'Security', $result['badge']['label'] );
		self::assertSame( 'blue', $result['badge']['color'] );
	}

	public function test_registers_independently_of_storage_site_origin_mismatch(): void {
		$only_packages = $this->booster( array( self::record( 'broken/broken.php' ) ), array(), false );
		$tests         = $only_packages->register_site_health_tests( array() );
		self::assertIsArray( $tests );
		self::assertArrayHasKey( 'ran_booster_unavailable_packages', $tests['direct'] );
		self::assertArrayNotHasKey( 'ran_booster_storage_site_origin', $tests['direct'] );

		$only_origin  = $this->booster( array(), array(), true );
		$origin_tests = $only_origin->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $origin_tests );
		self::assertArrayHasKey( 'ran_booster_storage_site_origin', $origin_tests['direct'] );
		self::assertArrayNotHasKey( 'ran_booster_unavailable_packages', $origin_tests['direct'] );

		$both       = $this->booster( array( self::record( 'broken/broken.php' ) ), array(), true );
		$both_tests = $both->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $both_tests );
		self::assertArrayHasKey( 'ran_booster_storage_site_origin', $both_tests['direct'] );
		self::assertArrayHasKey( 'ran_booster_unavailable_packages', $both_tests['direct'] );
	}

	public function test_recommended_status_labels_and_capability_gated_action_links(): void {
		$plugins_only = $this->booster( array( self::record( 'a/a.php' ) ), array() )->site_health_unavailable_packages_test();
		self::assertSame( 'recommended', $plugins_only['status'] );
		self::assertSame( '1 RAN Booster managed plugin is missing or unreadable', $plugins_only['label'] );
		self::assertStringContainsString( 'cannot receive updates', $plugins_only['description'] );
		self::assertStringContainsString( 'page=ran-booster-plugins', $plugins_only['actions'] );
		self::assertStringNotContainsString( 'page=ran-booster-themes', $plugins_only['actions'] );

		$themes_only = $this->booster( array(), array( self::record( 'theme-a' ), self::record( 'theme-b' ) ) )->site_health_unavailable_packages_test();
		self::assertSame( 'recommended', $themes_only['status'] );
		self::assertSame( '2 RAN Booster managed themes are missing or unreadable', $themes_only['label'] );
		self::assertStringContainsString( 'page=ran-booster-themes', $themes_only['actions'] );
		self::assertStringNotContainsString( 'page=ran-booster-plugins', $themes_only['actions'] );

		$mixed        = $this->booster( array( self::record( 'a/a.php' ) ), array( self::record( 'theme-a' ), self::record( 'theme-b' ) ) );
		$mixed_result = $mixed->site_health_unavailable_packages_test();
		self::assertSame( 'recommended', $mixed_result['status'] );
		self::assertSame( 'RAN Booster cannot load 1 managed plugin and 2 managed themes', $mixed_result['label'] );
		self::assertStringContainsString( 'page=ran-booster-plugins', $mixed_result['actions'] );
		self::assertStringContainsString( 'page=ran-booster-themes', $mixed_result['actions'] );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => false,
		);
		$plugin_cap_only                          = $mixed->site_health_unavailable_packages_test()['actions'];
		self::assertStringContainsString( 'page=ran-booster-plugins', $plugin_cap_only );
		self::assertStringNotContainsString( 'page=ran-booster-themes', $plugin_cap_only );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => false,
			'update_themes'  => true,
		);
		$theme_cap_only                           = $mixed->site_health_unavailable_packages_test()['actions'];
		self::assertStringContainsString( 'page=ran-booster-themes', $theme_cap_only );
		self::assertStringNotContainsString( 'page=ran-booster-plugins', $theme_cap_only );

		foreach ( array(
			array(
				'manage_options' => true,
				'update_plugins' => false,
				'update_themes'  => false,
			),
			array(
				'manage_options' => false,
				'update_plugins' => true,
				'update_themes'  => true,
			),
		) as $caps ) {
			$GLOBALS['ran_booster_test_capabilities'] = $caps;
			self::assertSame( '', $mixed->site_health_unavailable_packages_test()['actions'] );
		}
	}

	public function test_storage_read_failures_degrade_gracefully_without_fataling(): void {
		$both_failing = $this->booster( PackageStorageFailure::query_failed(), new InvalidArgumentException( 'Corrupt row' ) );
		$registered   = $both_failing->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $registered );
		self::assertArrayNotHasKey( 'ran_booster_unavailable_packages', $registered['direct'] );
		self::assertSame( 'good', $both_failing->site_health_unavailable_packages_test()['status'] );

		$partial       = $this->booster( PackageStorageFailure::query_failed(), array( self::record( 'theme-a' ) ) );
		$partial_tests = $partial->register_site_health_tests( array( 'direct' => array() ) );
		self::assertIsArray( $partial_tests );
		self::assertArrayHasKey( 'ran_booster_unavailable_packages', $partial_tests['direct'] );
		$partial_result = $partial->site_health_unavailable_packages_test();
		self::assertSame( 'recommended', $partial_result['status'] );
		self::assertSame( '1 RAN Booster managed theme is missing or unreadable', $partial_result['label'] );
	}

	/**
	 * @param list<array{identifier:string,repository:string,provider:string,source:string}>|Throwable $plugins
	 * @param list<array{identifier:string,repository:string,provider:string,source:string}>|Throwable $themes
	 */
	private function booster( array|Throwable $plugins, array|Throwable $themes, ?bool $site_origin_mismatch = null ): Booster {
		$container   = new CoreContainer();
		$plugin_repo = $this->createStub( PluginRepository::class );
		$theme_repo  = $this->createStub( ThemeRepository::class );
		if ( $plugins instanceof Throwable ) {
			$plugin_repo->method( 'unavailable_managed_records' )->willThrowException( $plugins );
		} else {
			$plugin_repo->method( 'unavailable_managed_records' )->willReturn( $plugins );
		}
		if ( $themes instanceof Throwable ) {
			$theme_repo->method( 'unavailable_managed_records' )->willThrowException( $themes );
		} else {
			$theme_repo->method( 'unavailable_managed_records' )->willReturn( $themes );
		}
		$container->bind( PluginRepository::class, $plugin_repo );
		$container->bind( ThemeRepository::class, $theme_repo );
		if ( null !== $site_origin_mismatch ) {
			$provisioner = $this->createStub( SecretsStorageProvisioner::class );
			$provisioner->method( 'has_site_origin_mismatch' )->willReturn( $site_origin_mismatch );
			$container->bind( SecretsStorageProvisioner::class, $provisioner );
		}

		return new Booster( $container );
	}

	/** @return array{identifier:string,repository:string,provider:string,source:string} */
	private static function record( string $identifier ): array {
		return array(
			'identifier' => $identifier,
			'repository' => 'org/broken',
			'provider'   => 'gh',
			'source'     => 'release_asset',
		);
	}
}
