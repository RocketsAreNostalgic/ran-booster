<?php
/**
 * Isolated bootstrap tests for Core API version markers and RAN_BOOSTER_VERSION parity.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\Interaction\AdminInteractionFacade;

/** Verifies bootstrap API version marker conflicts, matching marker acceptance, and RAN_BOOSTER_VERSION parity. */
final class BootstrapApiMarkerTest extends TestCase {
	/** @return iterable<string, array{string, mixed, string}> */
	public static function conflicting_marker_provider(): iterable {
		foreach (
			array(
				'RAN_BOOSTER_PROVIDER_API_VERSION'    => array( 'Provider', 17 ),
				'RAN_BOOSTER_ADDON_API_VERSION'       => array( 'Add-on', 18 ),
				'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => array( 'Admin Interaction', AdminInteractionFacade::API_VERSION ),
				'RAN_BOOSTER_PORTABILITY_API_VERSION' => array( 'Portability', PortabilityFacade::API_VERSION ),
			) as $marker => list( $api_name, $version )
		) {
			$expected_message = sprintf( 'RAN Booster %s API %d conflicts with an existing API version marker.', $api_name, $version );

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
		self::prepare_isolated_bootstrap();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Exercise the exact runtime configuration marker selected by this fixture.
		define( $marker, $value );
		$GLOBALS['ran_booster_bootstrap_multisite'] = false;

		try {
			require dirname( __DIR__, 2 ) . '/ran-booster.php';
			self::fail( 'Conflicting API version marker must stop bootstrap.' );
		} catch ( LogicException $exception ) {
			self::assertSame( $expected_message, $exception->getMessage() );
			self::assertSame( self::plugin_header_version(), constant( 'RAN_BOOSTER_VERSION' ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_matching_early_markers_and_version_constant_bootstrap(): void {
		self::prepare_isolated_bootstrap();
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 18 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION );

		require dirname( __DIR__, 2 ) . '/ran-booster.php';

		self::assertSame( 'multisite_unsupported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
		self::assertSame( self::plugin_header_version(), constant( 'RAN_BOOSTER_VERSION' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_matching_single_site_markers_remain_accepted(): void {
		self::prepare_isolated_bootstrap();
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 18 );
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

	public function test_ran_booster_version_header_manifest_and_bootstrap_match(): void {
		$bootstrap      = self::read_repo_file( 'ran-booster.php' );
		$header_version = self::plugin_header_version( $bootstrap );
		$manifest       = json_decode( self::read_repo_file( '.release-please-manifest.json' ), true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $manifest );
		self::assertSame( $header_version, $manifest['.'] ?? null );
		self::assertMatchesRegularExpression(
			"/^\s*define\(\s*'RAN_BOOSTER_VERSION',\s*'" . preg_quote( $header_version, '/' ) . "'\s*\);\s*\/\/.*x-release-please-version/m",
			$bootstrap
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_preexisting_ran_booster_version_constant_is_preserved(): void {
		self::prepare_isolated_bootstrap();
		define( 'RAN_BOOSTER_VERSION', '9.9.9-custom' );

		require dirname( __DIR__, 2 ) . '/ran-booster.php';

		self::assertSame( '9.9.9-custom', constant( 'RAN_BOOSTER_VERSION' ) );
		self::assertSame( 'multisite_unsupported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
	}

	private static function prepare_isolated_bootstrap(): void {
		foreach ( array( 'WPINC', 'ABSPATH', 'RAN_BOOSTER_RUNTIME_MODE', 'RAN_BOOSTER_VERSION' ) as $constant ) {
			self::assertFalse( defined( $constant ) );
		}

		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
	}

	private static function read_repo_file( string $relative_path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bootstrap and manifest bytes for version parity verification.
		$contents = file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative_path );
		self::assertIsString( $contents );

		return $contents;
	}

	private static function plugin_header_version( ?string $bootstrap = null ): string {
		$bootstrap ??= self::read_repo_file( 'ran-booster.php' );
		if ( 1 !== preg_match( '/^\s*\*\s*Version:\s*([^\s]+)\s*$/m', $bootstrap, $header_match ) ) {
			self::fail( 'ran-booster.php must declare a Version plugin header.' );
		}

		return $header_match[1];
	}
}
