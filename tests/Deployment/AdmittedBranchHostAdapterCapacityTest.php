<?php
/**
 * Capacity-check proofs for admitted Branch deployments.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';

use PHPUnit\Framework\{AssertionFailedError, TestCase};
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentOutcome};
use RAN\WPBranchUpdater\V1\Archive\{ArchiveOffer, PreparedArchive};
use RAN\WPBranchUpdater\V1\Runtime\{AdmittedBranchStageFailure, BranchDeploymentDeclaration};
use RuntimeException;
use Throwable;
use ZipArchive;

/** Verifies AdmittedBranchHostAdapter expanded-byte capacity checks without constructor bypasses. */
final class AdmittedBranchHostAdapterCapacityTest extends TestCase {
	/** @var list<string> */
	private array $directories = array();
	/** @var list<string> */
	private array $files = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->ensure_directory( WP_CONTENT_DIR );
		$this->ensure_directory( WP_PLUGIN_DIR );
		unset( $GLOBALS['ran_booster_admitted_disk_free_space'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_admitted_disk_free_space'] );
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) || is_link( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $file );
			}
		}
		foreach ( array_reverse( $this->directories ) as $directory ) {
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				rmdir( $directory );
			}
		}
	}

	public function test_adapter_consumes_package_expanded_byte_fact_without_rescanning_zip(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$source = file_get_contents( __DIR__ . '/../../RAN/Deployment/AdmittedBranchHostAdapter.php' );
		self::assertIsString( $source );
		self::assertStringContainsString( '$artifact->expanded_bytes()', $source );
		foreach ( array( 'EXPANDED_RATIO', 'private function expanded_bytes', '->statIndex(' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $source );
		}
	}

	public function test_host_capacity_accepts_exactly_two_copies_plus_ten_percent_overhead(): void {
		$this->with_prepared_artifact(
			function ( PreparedArchive $artifact, BranchDeploymentDeclaration $deployment, int $required ): void {
				$GLOBALS['ran_booster_admitted_disk_free_space'] = array(
					WP_CONTENT_DIR => $required,
					WP_PLUGIN_DIR  => $required,
				);
				AdmittedBranchHostAdapter::assert_artifact_capacity( $artifact, $deployment );
				$this->addToAssertionCount( 1 );
			}
		);
	}

	public function test_host_capacity_maps_insufficient_destination_space_to_existing_outcome(): void {
		$this->with_prepared_artifact(
			static function ( PreparedArchive $artifact, BranchDeploymentDeclaration $deployment, int $required ): void {
				$GLOBALS['ran_booster_admitted_disk_free_space'] = array(
					WP_CONTENT_DIR => $required,
					WP_PLUGIN_DIR  => $required - 1,
				);

				$failure = self::assert_throws(
					AdmittedBranchStageFailure::class,
					static fn () => AdmittedBranchHostAdapter::assert_artifact_capacity( $artifact, $deployment ),
					'Insufficient destination capacity must fail the admitted host check.'
				);
				self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW, $failure->outcome_code );
			}
		);
	}

	/** @param callable(PreparedArchive, BranchDeploymentDeclaration, int): void $assertion */
	private function with_prepared_artifact( callable $assertion ): void {
		$source = sys_get_temp_dir() . '/ran-booster-capacity-source-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		$zip    = new ZipArchive();
		if ( true !== $zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Unable to create the capacity ZIP fixture.' );
		}
		$zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$this->files[] = $source;

		$directory           = sys_get_temp_dir() . '/ran-booster-capacity-' . bin2hex( random_bytes( 8 ) );
		$this->directories[] = $directory;
		$deployment          = new BranchDeploymentDeclaration( 'capacity-test', 'plugin', 'example', 'owner/example', 'R_example', 'main', null, 'install' );
		$offer               = new ArchiveOffer(
			'gh',
			'R_example',
			str_repeat( 'a', 40 ),
			static function ( string $destination, int $maximum_artifact_bytes ) use ( $source ): void {
				if ( $maximum_artifact_bytes < 1 || ! copy( $source, $destination ) ) {
					throw new RuntimeException( 'Unable to copy the capacity ZIP fixture.' );
				}
			},
			static function (): void {}
		);
		$artifact            = PreparedArchive::download_and_validate( $offer, $deployment, $directory, 1048576 );
		$expanded            = $artifact->expanded_bytes();
		$required            = ( $expanded * 2 ) + intdiv( $expanded + 9, 10 );

		try {
			$assertion( $artifact, $deployment, $required );
		} finally {
			$artifact->cleanup();
		}
	}

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private static function assert_throws( string $expected_class, callable $callback, string $message ): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught, $message );

		return $caught;
	}

	private function ensure_directory( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		if ( ! is_dir( $path ) && ! mkdir( $path, 0777, true ) && ! is_dir( $path ) ) {
			throw new RuntimeException( 'Unable to create the capacity test directory.' );
		}
	}
}
