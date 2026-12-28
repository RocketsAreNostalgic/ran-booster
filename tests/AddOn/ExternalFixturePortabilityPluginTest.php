<?php
/**
 * Integration tests for external Portability API 6 and legacy API 2 fixture plugins.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\AddOn\Portability\PortabilityReviewResult;

/** Verifies external Portability API 6 fixture load orders, soft failure, and legacy API 2 rejection. */
final class ExternalFixturePortabilityPluginTest extends TestCase {

	#[Before]
	protected function set_up(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_external_fixture_addon_actions'], $GLOBALS['ran_booster_fixture_portability_results'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_api_six_contract_across_load_orders_and_old_api_two_bridge(): void {
		self::assertFalse( defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' ) );

		$this->load_fixture();
		$fixture_before_core = $this->registered_callback( 'plugins_loaded' );
		$fixture_before_core();
		self::assertArrayNotHasKey( 'ran_booster_portability_ready', $GLOBALS['ran_booster_external_fixture_addon_actions'] );
		self::assertArrayNotHasKey( 'ran_booster_fixture_portability_results', $GLOBALS );

		$this->load_fixture( 'old-api2-bridge.php' );
		$old_bridge_before_core = $this->registered_callback( 'plugins_loaded' );
		self::assertSame( array( 'plugins_loaded' ), array_keys( $GLOBALS['ran_booster_external_fixture_addon_actions'] ) );
		self::assertArrayNotHasKey( 'ran_booster_fixture_portability_results', $GLOBALS );

		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 6 );

		foreach ( array( $fixture_before_core, 'ran-booster-fixture-portability-addon.php' ) as $fixture ) {
			$this->load_fixture( $fixture );
			$this->run_hook( 'plugins_loaded' );
			$this->run_hook( 'ran_booster_portability_ready', $this->facade() );
			$results = $GLOBALS['ran_booster_fixture_portability_results'] ?? null;
			self::assertIsArray( $results );
			self::assertInstanceOf( PortabilityReviewResult::class, $results[0] );
			self::assertInstanceOf( PortabilityApplyResult::class, $results[1] );
			self::assertTrue( $results[1]->target_verified );
		}

		foreach ( array( $old_bridge_before_core, 'old-api2-bridge.php' ) as $bridge ) {
			$this->load_fixture( $bridge );
			$this->run_hook( 'plugins_loaded' );
			self::assertSame( array( 'plugins_loaded' ), array_keys( $GLOBALS['ran_booster_external_fixture_addon_actions'] ) );
			$facade = $this->createMock( PortabilityFacade::class );
			$facade->expects( self::never() )->method( 'review' );
			$facade->expects( self::never() )->method( 'apply' );
			foreach ( $GLOBALS['ran_booster_external_fixture_addon_actions']['ran_booster_portability_ready'] ?? array() as $callback ) {
				$callback( $facade );
			}
			self::assertArrayNotHasKey( 'ran_booster_fixture_portability_results', $GLOBALS );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'mismatched_core_apis' )]
	public function test_fixture_fails_soft_with_an_exact_version_mismatch( int $core_api ): void {
		self::assertFalse( defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' ) );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $core_api );

		$this->load_fixture();
		$this->run_hook( 'plugins_loaded' );

		self::assertArrayNotHasKey( 'ran_booster_portability_ready', $GLOBALS['ran_booster_external_fixture_addon_actions'] );
		self::assertArrayNotHasKey( 'ran_booster_fixture_portability_results', $GLOBALS );
	}

	/** @return iterable<string, array{int}> */
	public static function mismatched_core_apis(): iterable {
		foreach ( array( 1, 2, 3, 4, 5, 7 ) as $version ) {
			yield "API {$version}" => array( $version );
		}
	}

	private function load_fixture( string|Closure $source = 'ran-booster-fixture-portability-addon.php' ): void {
		$GLOBALS['ran_booster_external_fixture_addon_actions'] = $source instanceof Closure
			? array( 'plugins_loaded' => array( $source ) )
			: array();
		unset( $GLOBALS['ran_booster_fixture_portability_results'] );
		if ( is_string( $source ) ) {
			require dirname( __DIR__ ) . '/fixtures/ran-booster-fixture-portability-addon/' . $source;
		}
	}

	private function registered_callback( string $hook ): Closure {
		$callbacks = $GLOBALS['ran_booster_external_fixture_addon_actions'][ $hook ] ?? array();
		self::assertCount( 1, $callbacks, sprintf( 'The %s callback must be registered once.', $hook ) );
		self::assertInstanceOf( Closure::class, $callbacks[0] );

		return $callbacks[0];
	}

	private function run_hook( string $hook, mixed ...$arguments ): void {
		( $this->registered_callback( $hook ) )( ...$arguments );
	}

	private function facade(): PortabilityFacade {
		return new class() extends PortabilityFacade {
			public function review( PortabilityCandidate $candidate, string $nonce ): PortabilityReviewResult {
				TestCase::assertSame( 'fixture/fixture.php', $candidate->identifier );
				TestCase::assertSame( 'fixture-review-nonce', $nonce );

				return new PortabilityReviewResult( $candidate, PortabilityReviewResult::ADOPT, 'none', 'Ready.', 'v1:' . str_repeat( 'a', 64 ) );
			}

			public function apply( PortabilityCandidate $candidate, string $expected_fingerprint, string $nonce ): PortabilityApplyResult {
				TestCase::assertSame( 'fixture/fixture.php', $candidate->identifier );
				TestCase::assertSame( 'v1:' . str_repeat( 'a', 64 ), $expected_fingerprint );
				TestCase::assertSame( 'fixture-apply-nonce', $nonce );

				return new PortabilityApplyResult( PortabilityApplyResult::ADOPTED, 'none', 'Adopted.', true );
			}

			public function is_package_managed( string $type, string $identifier ): ?bool {
				unset( $type, $identifier );

				return false;
			}
		};
	}
}
