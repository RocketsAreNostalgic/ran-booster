<?php
/**
 * Capacity-check proofs for admitted Branch deployments.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentOutcome};
use RAN\Tests\Support\{AssertsExceptions, TempDirectoryTrait};
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\{BranchFailure, BranchTarget};
use RuntimeException;
use ZipArchive;

/** Verifies AdmittedBranchHostAdapter expanded-byte capacity checks without constructor bypasses. */
final class AdmittedBranchHostAdapterCapacityTest extends TestCase {
	use AssertsExceptions;
	use TempDirectoryTrait;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		self::make_dir( WP_CONTENT_DIR );
		self::make_dir( WP_PLUGIN_DIR );
		unset( $GLOBALS['ran_booster_admitted_disk_free_space'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_admitted_disk_free_space'] );
	}

	public function test_adapter_consumes_package_expanded_byte_fact_without_rescanning_zip(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$source = file_get_contents( __DIR__ . '/../../RAN/Deployment/AdmittedBranchHostAdapter.php' );
		self::assertIsString( $source );
		self::assertStringContainsString( '$artifact->expanded_bytes', $source );
		foreach ( array( 'EXPANDED_RATIO', 'private function expanded_bytes', '->statIndex(' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $source );
		}
	}

	public function test_host_capacity_accepts_exactly_two_copies_plus_ten_percent_overhead(): void {
		$this->with_prepared_artifact(
			function ( PreparedArchive $artifact, BranchTarget $target, int $required ): void {
				$GLOBALS['ran_booster_admitted_disk_free_space'] = array(
					WP_CONTENT_DIR => $required,
					WP_PLUGIN_DIR  => $required,
				);
				AdmittedBranchHostAdapter::assert_artifact_capacity( $artifact, $target );
				$this->addToAssertionCount( 1 );
			}
		);
	}

	public function test_host_capacity_maps_insufficient_destination_space_to_existing_outcome(): void {
		$this->with_prepared_artifact(
			static function ( PreparedArchive $artifact, BranchTarget $target, int $required ): void {
				$GLOBALS['ran_booster_admitted_disk_free_space'] = array(
					WP_CONTENT_DIR => $required,
					WP_PLUGIN_DIR  => $required - 1,
				);

				$failure = self::assert_throws(
					BranchFailure::class,
					static fn () => AdmittedBranchHostAdapter::assert_artifact_capacity( $artifact, $target ),
					'Insufficient destination capacity must fail the admitted host check.'
				);
				self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW, $failure->outcome );
			}
		);
	}

	/** @param callable(PreparedArchive, BranchTarget, int): void $assertion */
	private function with_prepared_artifact( callable $assertion ): void {
		$root   = $this->make_temp_dir( 'ran-booster-capacity-' );
		$source = $root . '/source.zip';
		$zip    = new ZipArchive();
		if ( true !== $zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Unable to create the capacity ZIP fixture.' );
		}
		$zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();

		$directory = $root . '/staging';
		$target    = new BranchTarget( 'plugin', 'example', 'install' );
		$download  = static function ( string $destination, int $maximum_artifact_bytes ) use ( $source ): void {
			if ( $maximum_artifact_bytes < 1 || ! copy( $source, $destination ) ) {
				throw new RuntimeException( 'Unable to copy the capacity ZIP fixture.' );
			}
		};
		$artifact  = PreparedArchive::download_and_validate( str_repeat( 'a', 40 ), $download, $target, $directory, 1048576 );
		$expanded  = $artifact->expanded_bytes;
		$required  = ( $expanded * 2 ) + intdiv( $expanded + 9, 10 );

		try {
			$assertion( $artifact, $target, $required );
		} finally {
			$artifact->cleanup();
		}
	}
}
