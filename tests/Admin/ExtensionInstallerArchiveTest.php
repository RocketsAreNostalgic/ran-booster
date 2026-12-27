<?php
/**
 * Unit tests for ExtensionInstaller ZIP archive validation and boundary limits.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionInstaller;
use RAN\Tests\Support\ExtensionInstallerTestHarness;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use ZipArchive;

/** Exercises ExtensionInstaller ZIP archive admission, integrity, and expanded-size boundary checks. */
final class ExtensionInstallerArchiveTest extends TestCase {
	use ExtensionInstallerTestHarness;

	private const string PLUGIN_HEADER        = "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n";
	private const string VALIDATE_FAILURE_LOG = '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"failed","package_slug":"example","step":"validate_archive","exception_class":"RuntimeException","exception_code":"0"}';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->set_up_extension_installer_harness( array( 'example/example.php' => array( 'Version' => '1.2.3' ) ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->tear_down_extension_installer_harness();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_valid_structural_boundary_and_invalid_archives(): void {
		$base = array( 'example/example.php' => self::PLUGIN_HEADER );

		// Valid header and paths.
		$this->assert_archive_installed( $this->zip( $base + array( 'example/sub/file.php' => 'content' ) ), 'valid header and paths' );

		// Minimal valid empty ZIP end-of-central-directory record (22 bytes, 0 entries).
		$empty_path = $this->directory . '/empty.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only empty ZIP fixture.
		file_put_contents( $empty_path, "PK\x05\x06" . str_repeat( "\x00", 18 ) );
		$this->assert_archive_rejected( $empty_path, 'empty zip archive' );

		// Archive exceeding maximum entry count.
		$too_many = $base;
		for ( $i = 1; $i <= ArchiveSafety::MAX_ENTRIES; ++$i ) {
			$too_many[ 'example/f' . $i . '.txt' ] = '';
		}
		$this->assert_archive_rejected( $this->zip( $too_many ), 'exceeding maximum entry count' );

		// Inconsistent local and central headers.
		$tampered = $this->zip( $base );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only binary fixture mutation.
		$bytes = file_get_contents( $tampered );
		self::assertIsString( $bytes );
		$local_offset = strpos( $bytes, 'example/example.php' );
		self::assertSame( 30, $local_offset );
		self::assertIsInt( strpos( $bytes, 'example/example.php', $local_offset + 1 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only binary fixture mutation.
		self::assertNotFalse( file_put_contents( $tampered, substr_replace( $bytes, 'example/tamperd.php', $local_offset, strlen( 'example/example.php' ) ) ) );
		$probe = new ZipArchive();
		self::assertTrue( $probe->open( $tampered, ZipArchive::RDONLY ) );
		self::assertTrue( $probe->close() );
		$this->assert_archive_rejected( $tampered, 'inconsistent local and central headers' );

		// Archives adding an unsafe or malformed entry alongside the valid plugin header.
		foreach ( self::invalid_extra_entry_cases() as $label => $case ) {
			$this->assert_archive_rejected( $this->zip( $base + $case[0], $case[1] ?? null ), $label );
		}

		// Archives with a wrong root, mismatched version, or missing plugin header.
		foreach ( array(
			'wrong root'     => array( 'other/example.php' => self::PLUGIN_HEADER ),
			'wrong version'  => array( 'example/example.php' => str_replace( '1.2.3', '1.2.4', self::PLUGIN_HEADER ) ),
			'missing header' => array( 'example/example.php' => '<?php' ),
		) as $label => $entries ) {
			$this->assert_archive_rejected( $this->zip( $entries ), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_expanded_member_total_above_the_old_cap_obeys_the_configured_boundary(): void {
		$compressible = str_repeat( 'a', 80 * 1024 );
		$payload      = str_repeat( 'a', 17 * 1024 * 1024 );
		$archive      = $this->zip(
			array(
				'example/example.php'             => self::PLUGIN_HEADER,
				'example/assets/compressible.txt' => $compressible,
				'example/assets/large.txt'        => $payload,
			),
			array( 'store', 'example/assets/large.txt' )
		);
		$limit        = strlen( self::PLUGIN_HEADER ) + strlen( $compressible ) + strlen( $payload );

		// Keep the compressed ZIP smaller than ($limit - 1) so archive validation enforces the expanded boundary.
		self::assertLessThan( $limit - 1, filesize( $archive ) );
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', $limit );

		$this->assert_archive_installed( $archive, 'exact configured limit' );

		// Add one byte to the compressible member so expanded bytes exceed the configured cap by 1 while compressed bytes stay under it.
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $archive ) );
		self::assertTrue( $zip->addFromString( 'example/assets/compressible.txt', $compressible . 'a' ) );
		self::assertTrue( $zip->close() );
		clearstatcache( true, $archive );
		self::assertLessThan( $limit - 1, filesize( $archive ) );

		$this->assert_archive_rejected( $archive, 'one byte over configured cap' );
	}

	/** @return array<string, array{0: array<string, string>, 1?: array{0: 'external', 1: string, 2: int, 3: int}|array{0: 'encrypt', 1: string, 2: int, 3: string}}> */
	private static function invalid_extra_entry_cases(): array {
		return array(
			'path traversal'         => array( array( 'example/../escape.php' => 'bad' ) ),
			'unsafe control name'    => array( array( "example/control\x07.php" => 'bad' ) ),
			'unsafe reserved name'   => array( array( 'example/con.php' => 'bad' ) ),
			'unsafe trailing dot'    => array( array( 'example/dir./invalid.php' => 'bad' ) ),
			'case-only duplicate'    => array(
				array(
					'example/File.php' => 'first',
					'example/file.php' => 'second',
				),
			),
			'unix symlink entry'     => array( array( 'example/link.php' => 'target' ), array( 'external', 'example/link.php', ZipArchive::OPSYS_UNIX, 0120777 << 16 ) ),
			'unix mode mismatch'     => array( array( 'example/file.php' => 'content' ), array( 'external', 'example/file.php', ZipArchive::OPSYS_UNIX, 0040755 << 16 ) ),
			'unsupported entry os'   => array( array( 'example/file.php' => 'content' ), array( 'external', 'example/file.php', 7, 0 ) ),
			'ntfs reparse entry'     => array( array( 'example/file.php' => 'content' ), array( 'external', 'example/file.php', 10, 0x0400 ) ),
			'encrypted entry'        => array( array( 'example/secret.php' => 'secret' ), array( 'encrypt', 'example/secret.php', ZipArchive::EM_AES_256, 'secret' ) ),
			'high compression ratio' => array( array( 'example/bomb.txt' => str_repeat( 'a', 131072 ) ) ),
		);
	}

	/**
	 * @param array<string, string>                                                                                                           $entries
	 * @param array{0: 'external', 1: string, 2: int, 3: int}|array{0: 'encrypt', 1: string, 2: int, 3: string}|array{0: 'store', 1: string}|null $mutation
	 */
	private function zip( array $entries, ?array $mutation = null ): string {
		$path = $this->directory . '/fixture.zip';
		$zip  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $entries as $name => $content ) {
			if ( ! $zip->addFromString( $name, $content ) ) {
				self::fail( 'Failed to add ZIP fixture entry: ' . $name );
			}
		}
		if ( null !== $mutation ) {
			self::assertTrue(
				match ( $mutation[0] ) {
					'external' => $zip->setExternalAttributesName( $mutation[1], $mutation[2], $mutation[3] ),
					'encrypt'  => $zip->setEncryptionName( $mutation[1], $mutation[2], $mutation[3] ),
					'store'    => $zip->setCompressionName( $mutation[1], ZipArchive::CM_STORE ),
				}
			);
		}
		self::assertTrue( $zip->close() );
		return $path;
	}

	private function install_archive( string $path ): string {
		$this->lock->acquires  = 0;
		$this->executor->calls = 0;
		$this->stop_log_capture();
		$this->start_log_capture();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only fixture bytes for installer download stub.
		$bytes = file_get_contents( $path );
		self::assertIsString( $bytes );
		$sha256 = hash( 'sha256', $bytes );
		$GLOBALS['ran_booster_extension_test_download'] = $bytes;

		$installer = new ExtensionInstaller(
			$this->lock,
			$this->executor,
			static fn (): array => array( self::extension_catalogue_entry( $sha256 ) )
		);

		return $installer->install( 'example' );
	}

	private function assert_archive_installed( string $path, string $label ): void {
		self::assertSame( 'installed', $this->install_archive( $path ), $label );
		self::assertSame( 1, $this->lock->acquires, $label );
		self::assertSame( 1, $this->executor->calls, $label );
		self::assertSame( array(), $this->captured_log_lines(), $label );
		self::assertSame( array(), $this->temp_files(), $label );
	}

	private function assert_archive_rejected( string $path, string $label ): void {
		self::assertSame( 'failed', $this->install_archive( $path ), $label );
		self::assertSame( 0, $this->lock->acquires, $label );
		self::assertSame( 0, $this->executor->calls, $label );
		self::assertSame( array( self::VALIDATE_FAILURE_LOG ), $this->captured_log_lines(), $label );
		self::assertSame( array(), $this->temp_files(), $label );
	}
}
