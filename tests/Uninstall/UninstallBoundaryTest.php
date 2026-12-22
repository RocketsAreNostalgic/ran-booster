<?php
/**
 * Tests for the diagnostics shown when uninstall stops.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Uninstall;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class UninstallBoundaryTest extends TestCase {
	#[DataProvider( 'diagnostics' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_safe_uninstall_diagnostic( string $input_message, string $code, string $guidance ): void {
		require __DIR__ . '/UninstallBoundaryFunctions.php';
		class_alias( BoundaryAvailability::class, \RAN\Secrets\SecretsRuntimeAvailability::class );
		class_alias( BoundaryLogger::class, \RAN\Logging\BoosterLogger::class );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress boundary fixture.
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress boundary fixture.
		define( 'WP_UNINSTALL_PLUGIN', 'ran-booster/ran-booster.php' );
		$GLOBALS['ran_booster_boundary_message'] = $input_message;
		try {
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			self::fail( 'The uninstall must stop.' );
		} catch ( \LogicException $result ) {
			self::assertStringContainsString( $code, $result->getMessage() );
			self::assertStringContainsString( $guidance, $result->getMessage() );
			self::assertStringNotContainsString( 'An installation needs recovery', $result->getMessage() );
			self::assertStringNotContainsString( $input_message, $result->getMessage() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_recovery_diagnostics_link_plugins_only_for_authorized_admins(): void {
		require __DIR__ . '/UninstallBoundaryFunctions.php';
		class_alias( BoundaryAvailability::class, \RAN\Secrets\SecretsRuntimeAvailability::class );
		class_alias( BoundaryLogger::class, \RAN\Logging\BoosterLogger::class );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress boundary fixture.
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress boundary fixture.
		define( 'WP_UNINSTALL_PLUGIN', 'ran-booster/ran-booster.php' );

		$cases = array(
			array(
				'Booster has unfinished work that must be resolved before cleanup.',
				'Reactivate Booster in <a href="https://example.test/wp-admin/plugins.php">Plugins</a> if needed and review unfinished deployments before retrying Delete.',
				'Reactivate Booster in Plugins if needed and review unfinished deployments before retrying Delete.',
			),
			array(
				'Booster could not verify recorded work before cleanup.',
				'Reactivate Booster in <a href="https://example.test/wp-admin/plugins.php">Plugins</a>, then review Troubleshooting before retrying Delete.',
				'Reactivate Booster in Plugins, then review Troubleshooting before retrying Delete.',
			),
		);

		foreach ( $cases as $case ) {
			$GLOBALS['ran_booster_boundary_message']      = $case[0];
			$GLOBALS['ran_booster_boundary_capabilities'] = array( 'activate_plugins' => true );
			try {
				require dirname( __DIR__, 2 ) . '/uninstall.php';
				self::fail( 'The uninstall must stop.' );
			} catch ( \LogicException $result ) {
				self::assertStringContainsString( $case[1], $result->getMessage() );
			}

			$GLOBALS['ran_booster_boundary_capabilities'] = array( 'activate_plugins' => false );
			try {
				require dirname( __DIR__, 2 ) . '/uninstall.php';
				self::fail( 'The uninstall must stop.' );
			} catch ( \LogicException $result ) {
				self::assertStringContainsString( $case[2], $result->getMessage() );
				self::assertStringNotContainsString( 'plugins.php', $result->getMessage() );
			}
		}
	}

	/** @return list<array{string, string, string}> */
	public static function diagnostics(): array {
		return array(
			array( 'Booster has unfinished work that must be resolved before cleanup.', 'uninstall_deployments_unfinished', 'unfinished deployments' ),
			array( 'Booster could not verify recorded work before cleanup.', 'uninstall_custody_unverified', 'Troubleshooting' ),
			array( 'secret-path-sensitive-value', 'uninstall_failed', 'Resolve the reported problem' ),
		);
	}
}
