<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\Interaction\AdminInteractionFacade;

final class BootstrapApiMarkerTest extends TestCase {
	/** @return iterable<string, array{string, mixed, string}> */
	public static function conflicting_marker_provider(): iterable {
		foreach (
			array(
				'RAN_BOOSTER_PROVIDER_API_VERSION'    => array( 'Provider', 15 ),
				'RAN_BOOSTER_ADDON_API_VERSION'       => array( 'Add-on', 17 ),
				'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => array( 'Admin Interaction', AdminInteractionFacade::API_VERSION ),
				'RAN_BOOSTER_PORTABILITY_API_VERSION' => array( 'Portability', PortabilityFacade::API_VERSION ),
			) as $marker => list( $api_name, $version )
		) {
			$expected_message = sprintf(
				'RAN Booster %s API %d conflicts with an existing API version marker.',
				$api_name,
				$version
			);

			foreach (
				array(
					'older'          => $version - 1,
					'newer'          => $version + 1,
					'numeric string' => (string) $version,
				) as $case => $value
			) {
				yield $api_name . ' ' . $case => array( $marker, $value, $expected_message );
			}
		}
	}

	#[DataProvider( 'conflicting_marker_provider' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_conflicting_preexisting_marker_stops_bootstrap( string $marker, mixed $value, string $expected_message ): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Exercise the exact runtime configuration marker selected by this fixture.
		define( $marker, $value );
		$GLOBALS['ran_booster_bootstrap_multisite'] = false;

		try {
			require dirname( __DIR__, 2 ) . '/ran-booster.php';
			self::fail( 'Conflicting API version marker must stop bootstrap.' );
		} catch ( LogicException $exception ) {
			self::assertSame( $expected_message, $exception->getMessage() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_matching_early_markers_remain_accepted(): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION );

		require dirname( __DIR__, 2 ) . '/ran-booster.php';

		self::assertSame( 'multisite_unsupported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_matching_single_site_markers_remain_accepted(): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION );
		$GLOBALS['ran_booster_bootstrap_multisite'] = false;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated bootstrap test supplies the WordPress database handle expected during single-site container wiring.
		$GLOBALS['wpdb'] = (object) array(
			'prefix'      => 'wp_',
			'base_prefix' => 'wp_',
			'options'     => 'wp_options',
		);

		require dirname( __DIR__, 2 ) . '/ran-booster.php';

		self::assertSame( 'single_site_supported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
		self::assertSame( PortabilityFacade::API_VERSION, constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' ) );
	}
}
