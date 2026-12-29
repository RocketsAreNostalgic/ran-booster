<?php
/**
 * Unit tests verifying Phase 4.4 archive entry path validation precedes ZIP extraction.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\TempDirectoryTrait;

/** Verifies Phase 4.4 core archive extraction rejects unsafe entry paths before unpacking. */
final class Phase44ArchiveExtractionTest extends TestCase {
	use TempDirectoryTrait;

	public function test_native_archive_entry_validation_precedes_extraction(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the actual opt-in harness without launching its WordPress/MySQL process.
		$source = file_get_contents( dirname( __DIR__ ) . '/Integration/phase-4.4-core-disposable-harness.php' );
		self::assertIsString( $source );
		$start = strpos( $source, 'function ran_booster_phase44_extract_core(' );
		$end   = strpos( $source, 'function ran_booster_phase44_config(' );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Evaluate only the bounded extraction function from this repository's own harness, avoiding its destructive launcher.
		eval( substr( $source, $start, $end - $start ) );
		$root = $this->make_temp_dir( 'ran-phase44-archive-' );
		foreach ( array( null, 'other.php', 'ran-booster/../escape.php', 'ran-booster/back\\slash.php' ) as $invalid ) {
			$zip = new \ZipArchive();
			self::assertTrue( $zip->open( $root . '/input.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) && $zip->addFromString( 'ran-booster/ran-booster.php', '<?php' ) );
			if ( null !== $invalid ) {
				self::assertTrue( $zip->addFromString( $invalid, '<?php' ) );
			}
			self::assertTrue( $zip->close() );
			try {
				\ran_booster_phase44_extract_core( $root . '/input.zip', $root . '/output' ); // @phpstan-ignore function.notFound (This exact function was evaluated from the harness above without executing its destructive launcher.)
				self::assertNull( $invalid, 'Unsafe native ZIP entry reached extraction.' );
				self::assertFileExists( $root . '/output/ran-booster/ran-booster.php' );
				self::remove_tree( $root . '/output' );
			} catch ( \RuntimeException $error ) {
				self::assertNotNull( $invalid );
				self::assertSame( 'Core ZIP path is unsafe.', $error->getMessage() );
				self::assertDirectoryDoesNotExist( $root . '/output' );
			}
		}
	}
}
