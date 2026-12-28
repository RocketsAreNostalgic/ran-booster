<?php
/**
 * Integrity mismatch rejection and cleanup custody tests for ReleaseArtifactCustodian (#1887).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RuntimeException;

/** Verifies ReleaseArtifactCustodian rejects size and SHA-256 mismatches and cleans both copies. */
#[CoversClass( ReleaseArtifactCustodian::class )]
final class ReleaseArtifactCustodianTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_claim_rejects_size_and_digest_mismatches_and_cleans_source_and_copy(): void {
		require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
		self::assertFalse( defined( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ) );
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1048576 );

		$base    = sys_get_temp_dir() . '/ran-booster-custodian-' . bin2hex( random_bytes( 8 ) );
		$temp    = $base . '/temp';
		$source  = $base . '/source.zip';
		$payload = 'release bytes';
		$length  = strlen( $payload );
		$digest  = hash( 'sha256', $payload );
		$cases   = array(
			'shorter than declared size'       => array( $payload, $length + 4, $digest ),
			'longer than declared size'        => array( $payload . 'extra', $length, $digest ),
			'sha256 mismatch at declared size' => array( 'tampered data', $length, $digest ),
		);

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated custody temp root.
			self::assertTrue( mkdir( $temp, 0700, true ) );
			$GLOBALS['ran_booster_admitted_temp_root'] = $temp . '/';

			foreach ( $cases as $label => list( $bytes, $declared_size, $declared_sha256 ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable provider custody bytes.
				self::assertSame( strlen( $bytes ), file_put_contents( $source, $bytes ), $label );
				$custody = new TestReleaseArtifactCustody( $source, str_repeat( 'a', 40 ), '1.0.0', $declared_size, $declared_sha256 );

				try {
					ReleaseArtifactCustodian::claim( $custody );
					self::fail( "A mismatched custody artifact must fail closed ({$label})." );
				} catch ( RuntimeException $failure ) {
					self::assertNotInstanceOf( ReleaseArtifactCleanupFailure::class, $failure, $label );
					self::assertSame( 'The release artifact could not be transferred to Core.', $failure->getMessage(), $label );
				}

				self::assertFileDoesNotExist( $source, $label );
				self::assertSame( array(), glob( $temp . '/ran-booster-release-*' ), $label );
			}
		} finally {
			$copied_files = glob( $temp . '/ran-booster-release-*/archive.zip' );
			foreach ( array( $source, ...( is_array( $copied_files ) ? $copied_files : array() ) ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test fixture on failure.
					self::assertTrue( unlink( $file ) );
				}
			}
			$copied_dirs = glob( $temp . '/ran-booster-release-*' );
			foreach ( array( ...( is_array( $copied_dirs ) ? $copied_dirs : array() ), $temp, $base ) as $dir ) {
				if ( ! is_link( $dir ) && is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable test directory.
					self::assertTrue( rmdir( $dir ) );
				}
			}
		}
	}
}
