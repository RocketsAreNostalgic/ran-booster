<?php
/**
 * Integrity mismatch rejection and cleanup custody tests for ReleaseArtifactCustodian (#1887).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RuntimeException;

/** Verifies ReleaseArtifactCustodian rejects size and SHA-256 mismatches and cleans both copies. */
#[CoversClass( ReleaseArtifactCustodian::class )]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ReleaseArtifactCustodianTest extends TestCase {
	private string $base;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
		$this->base = sys_get_temp_dir() . '/ran-booster-custodian-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated custody temp root.
		mkdir( $this->base . '/temp', 0700, true );
		if ( ! defined( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ) ) {
			define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1048576 );
		}
		$GLOBALS['ran_booster_admitted_temp_root'] = $this->base . '/temp/';
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_admitted_temp_root'] );
		$copied_files = glob( $this->base . '/temp/ran-booster-release-*/archive.zip' );
		foreach ( array( $this->base . '/source.zip', ...( is_array( $copied_files ) ? $copied_files : array() ) ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test fixture on failure.
				unlink( $file );
			}
		}
		$copied_dirs = glob( $this->base . '/temp/ran-booster-release-*' );
		foreach ( array( ...( is_array( $copied_dirs ) ? $copied_dirs : array() ), $this->base . '/temp', $this->base ) as $dir ) {
			if ( is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable test directory.
				rmdir( $dir );
			}
		}
	}

	#[DataProvider( 'mismatch_cases' )]
	public function test_claim_rejects_size_and_digest_mismatches_and_cleans_source_and_copy( string $payload, int $declared_size, string $declared_sha256 ): void {
		$source = $this->base . '/source.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable provider custody bytes.
		file_put_contents( $source, $payload );
		$custody = new TestReleaseArtifactCustody( $source, str_repeat( 'a', 40 ), '1.0.0', $declared_size, $declared_sha256 );

		try {
			ReleaseArtifactCustodian::claim( $custody );
			self::fail( 'A mismatched custody artifact must fail closed.' );
		} catch ( RuntimeException $failure ) {
			self::assertNotInstanceOf( ReleaseArtifactCleanupFailure::class, $failure );
			self::assertSame( 'The release artifact could not be transferred to Core.', $failure->getMessage() );
		}

		self::assertFileDoesNotExist( $source );
		$remaining = glob( $this->base . '/temp/ran-booster-release-*' );
		self::assertSame( array(), is_array( $remaining ) ? $remaining : array() );
	}

	/** @return iterable<string, array{string, int, string}> */
	public static function mismatch_cases(): iterable {
		$payload = 'release bytes';
		yield 'shorter than declared size' => array( $payload, strlen( $payload ) + 4, hash( 'sha256', $payload ) );
		yield 'longer than declared size' => array( $payload . 'extra', strlen( $payload ), hash( 'sha256', $payload ) );
		yield 'sha256 mismatch at declared size' => array( 'tampered data', strlen( $payload ), hash( 'sha256', $payload ) );
	}
}
