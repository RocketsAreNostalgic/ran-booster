<?php
/**
 * Unit tests for ExtensionInstaller ZIP archive validation and boundary limits.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionInstaller;
use RAN\Tests\Support\ExtensionInstallerTestHarness;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use ZipArchive;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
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

	public function test_archive_validates_header_and_paths(): void {
		$archive = $this->zip(
			array(
				'example/example.php'  => self::PLUGIN_HEADER,
				'example/sub/file.php' => 'content',
			)
		);
		$this->assert_archive_installed( $archive );
	}

	#[DataProvider( 'expanded_boundary_provider' )]
	public function test_expanded_member_total_above_the_old_cap_obeys_the_configured_boundary( int $limit_delta, bool $should_install ): void {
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
		$total        = strlen( self::PLUGIN_HEADER ) + strlen( $compressible ) + strlen( $payload );

		// Keep the compressed ZIP smaller than ($total - 1) so archive validation enforces the expanded boundary.
		self::assertLessThan( $total - 1, filesize( $archive ) );
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', $total + $limit_delta );

		if ( $should_install ) {
			$this->assert_archive_installed( $archive );
			return;
		}
		$this->assert_archive_rejected( $archive );
	}

	/** @return array<string, array{0: int, 1: bool}> */
	public static function expanded_boundary_provider(): array {
		return array(
			'exact configured limit'       => array( 0, true ),
			'one byte over configured cap' => array( -1, false ),
		);
	}

	public function test_rejects_empty_zip_archive(): void {
		$path = $this->directory . '/empty.zip';
		// Minimal valid empty ZIP end-of-central-directory record (22 bytes, 0 entries).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only empty ZIP fixture.
		file_put_contents( $path, "PK\x05\x06" . str_repeat( "\x00", 18 ) );

		$this->assert_archive_rejected( $path );
	}

	public function test_rejects_archive_exceeding_maximum_entry_count(): void {
		$entries = array( 'example/example.php' => self::PLUGIN_HEADER );
		for ( $i = 1; $i <= ArchiveSafety::MAX_ENTRIES; ++$i ) {
			$entries[ 'example/f' . $i . '.txt' ] = '';
		}

		$this->assert_archive_rejected( $this->zip( $entries ) );
	}

	public function test_rejects_archive_with_inconsistent_local_and_central_headers(): void {
		$archive = $this->zip( array( 'example/example.php' => self::PLUGIN_HEADER ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only binary fixture mutation.
		$bytes = file_get_contents( $archive );
		self::assertIsString( $bytes );
		$local_offset = strpos( $bytes, 'example/example.php' );
		self::assertSame( 30, $local_offset );
		self::assertIsInt( strpos( $bytes, 'example/example.php', $local_offset + 1 ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only binary fixture mutation.
		self::assertNotFalse( file_put_contents( $archive, substr_replace( $bytes, 'example/tamperd.php', $local_offset, strlen( 'example/example.php' ) ) ) );

		$probe = new ZipArchive();
		self::assertTrue( $probe->open( $archive, ZipArchive::RDONLY ) );
		self::assertTrue( $probe->close() );

		$this->assert_archive_rejected( $archive );
	}

	/**
	 * @param array<string, string>                                                                               $entries
	 * @param array{0: 'external', 1: string, 2: int, 3: int}|array{0: 'encrypt', 1: string, 2: int, 3: string}|null $mutation
	 */
	#[DataProvider( 'invalid_archive_provider' )]
	public function test_rejects_invalid_archive( array $entries, ?array $mutation = null ): void {
		$this->assert_archive_rejected( $this->zip( $entries, $mutation ) );
	}

	/** @return array<string, array{0: array<string, string>, 1?: array{0: 'external', 1: string, 2: int, 3: int}|array{0: 'encrypt', 1: string, 2: int, 3: string}}> */
	public static function invalid_archive_provider(): array {
		$header = self::PLUGIN_HEADER;
		return array(
			'path traversal'         => array(
				array(
					'example/example.php'   => $header,
					'example/../escape.php' => 'bad',
				),
			),
			'unsafe control name'    => array(
				array(
					'example/example.php'     => $header,
					"example/control\x07.php" => 'bad',
				),
			),
			'unsafe reserved name'   => array(
				array(
					'example/example.php' => $header,
					'example/con.php'     => 'bad',
				),
			),
			'unsafe trailing dot'    => array(
				array(
					'example/example.php'      => $header,
					'example/dir./invalid.php' => 'bad',
				),
			),
			'case-only duplicate'    => array(
				array(
					'example/example.php' => $header,
					'example/File.php'    => 'first',
					'example/file.php'    => 'second',
				),
			),
			'unix symlink entry'     => array(
				array(
					'example/example.php' => $header,
					'example/link.php'    => 'target',
				),
				array( 'external', 'example/link.php', ZipArchive::OPSYS_UNIX, 0120777 << 16 ),
			),
			'unix mode mismatch'     => array(
				array(
					'example/example.php' => $header,
					'example/file.php'    => 'content',
				),
				array( 'external', 'example/file.php', ZipArchive::OPSYS_UNIX, 0040755 << 16 ),
			),
			'unsupported entry os'   => array(
				array(
					'example/example.php' => $header,
					'example/file.php'    => 'content',
				),
				array( 'external', 'example/file.php', 7, 0 ),
			),
			'ntfs reparse entry'     => array(
				array(
					'example/example.php' => $header,
					'example/file.php'    => 'content',
				),
				array( 'external', 'example/file.php', 10, 0x0400 ),
			),
			'encrypted entry'        => array(
				array(
					'example/example.php' => $header,
					'example/secret.php'  => 'secret',
				),
				array( 'encrypt', 'example/secret.php', ZipArchive::EM_AES_256, 'secret' ),
			),
			'high compression ratio' => array(
				array(
					'example/example.php' => $header,
					'example/bomb.txt'    => str_repeat( 'a', 131072 ),
				),
			),
			'wrong root'             => array( array( 'other/example.php' => $header ) ),
			'wrong version'          => array( array( 'example/example.php' => str_replace( '1.2.3', '1.2.4', $header ) ) ),
			'missing header'         => array( array( 'example/example.php' => '<?php' ) ),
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
			self::assertTrue( $zip->addFromString( $name, $content ) );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only fixture bytes for installer download stub.
		$bytes  = file_get_contents( $path );
		$sha256 = hash_file( 'sha256', $path );
		self::assertIsString( $bytes );
		self::assertIsString( $sha256 );
		$GLOBALS['ran_booster_extension_test_download'] = $bytes;

		$installer = new ExtensionInstaller(
			$this->lock,
			$this->executor,
			static fn (): array => array( self::extension_catalogue_entry( $sha256 ) )
		);

		return $installer->install( 'example' );
	}

	private function assert_archive_installed( string $path ): void {
		self::assertSame( 'installed', $this->install_archive( $path ) );
		self::assertSame( 1, $this->lock->acquires );
		self::assertSame( 1, $this->executor->calls );
		self::assertSame( array(), $this->captured_log_lines() );
		self::assertSame( array(), $this->temp_files() );
	}

	private function assert_archive_rejected( string $path ): void {
		self::assertSame( 'failed', $this->install_archive( $path ) );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( array( self::VALIDATE_FAILURE_LOG ), $this->captured_log_lines() );
		self::assertSame( array(), $this->temp_files() );
	}
}
