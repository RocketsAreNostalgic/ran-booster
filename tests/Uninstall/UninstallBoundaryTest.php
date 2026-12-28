<?php
/**
 * Tests for the diagnostics shown when uninstall stops.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Uninstall;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class UninstallBoundaryTest extends TestCase {
	/** Check safe diagnostics and capability-gated recovery links in one isolated WordPress bootstrap. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_safe_uninstall_diagnostics_and_recovery_links(): void {
		require __DIR__ . '/UninstallBoundaryFunctions.php';
		class_alias( BoundaryAvailability::class, \RAN\Secrets\SecretsRuntimeAvailability::class );
		class_alias( BoundaryLogger::class, \RAN\Logging\BoosterLogger::class );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress boundary fixture.
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress boundary fixture.
		define( 'WP_UNINSTALL_PLUGIN', 'ran-booster/ran-booster.php' );

		$unfinished  = 'Booster has unfinished work that must be resolved before cleanup.';
		$unverified  = 'Booster could not verify recorded work before cleanup.';
		$diagnostics = array(
			array( $unfinished, 'uninstall_deployments_unfinished', 'unfinished deployments' ),
			array( $unverified, 'uninstall_custody_unverified', 'Troubleshooting' ),
			array( 'secret-path-sensitive-value', 'uninstall_failed', 'Resolve the reported problem' ),
		);
		foreach ( $diagnostics as list( $input_message, $code, $guidance ) ) {
			$message = self::uninstall_message( $input_message, can_activate: false );
			self::assertStringContainsString( $code, $message );
			self::assertStringContainsString( $guidance, $message );
			self::assertStringNotContainsString( 'An installation needs recovery', $message );
			self::assertStringNotContainsString( $input_message, $message );
		}

		$recovery_links = array(
			array(
				$unfinished,
				'Reactivate Booster in <a href="https://example.test/wp-admin/plugins.php">Plugins</a> if needed and review unfinished deployments before retrying Delete.',
				'Reactivate Booster in Plugins if needed and review unfinished deployments before retrying Delete.',
			),
			array(
				$unverified,
				'Reactivate Booster in <a href="https://example.test/wp-admin/plugins.php">Plugins</a>, then review Troubleshooting before retrying Delete.',
				'Reactivate Booster in Plugins, then review Troubleshooting before retrying Delete.',
			),
		);

		foreach ( $recovery_links as list( $input_message, $linked, $plain ) ) {
			self::assertStringContainsString( $linked, self::uninstall_message( $input_message, can_activate: true ) );

			$message = self::uninstall_message( $input_message, can_activate: false );
			self::assertStringContainsString( $plain, $message );
			self::assertStringNotContainsString( 'plugins.php', $message );
		}
	}

	/** Give each uninstall a fresh include scope and replace both inputs read by the doubles. */
	private static function uninstall_message( string $input_message, bool $can_activate ): string {
		$GLOBALS['ran_booster_boundary_message']      = $input_message;
		$GLOBALS['ran_booster_boundary_capabilities'] = array( 'activate_plugins' => $can_activate );
		try {
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			self::fail( 'The uninstall must stop.' );
		} catch ( \LogicException $result ) {
			return $result->getMessage();
		}
	}
}
