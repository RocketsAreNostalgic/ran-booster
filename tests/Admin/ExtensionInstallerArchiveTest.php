<?php
/**
 * Unit tests for ExtensionInstaller ZIP archive validation and boundary limits.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionInstaller;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use ZipArchive;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ExtensionInstallerArchiveTest extends TestCase {
	use CapturesBoosterLog;

	private const string PLUGIN_HEADER        = "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n";
	private const string VALIDATE_FAILURE_LOG = '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"failed","package_slug":"example","step":"validate_archive","exception_class":"RuntimeException","exception_code":"0"}';

	private string $directory;
	private string $temp_directory;
	private WordPressUpdaterLock $lock;
	private WordPressCorePackageExecutor $executor;
	private int $lock_acquires  = 0;
	private int $executor_calls = 0;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		require_once __DIR__ . '/ExtensionInstallerWordPressFunctions.php';
		$this->start_log_capture();
		$this->directory      = sys_get_temp_dir() . '/ran-ext-unit-' . bin2hex( random_bytes( 8 ) );
		$this->temp_directory = $this->directory . '/tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->directory, 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->temp_directory, 0700 );
		define( 'WP_PLUGIN_DIR', $this->directory );
		$GLOBALS['ran_booster_extension_test_temp_dir']   = $this->temp_directory;
		$GLOBALS['ran_booster_extension_test_temp_paths'] = array();
		$GLOBALS['ran_booster_extension_test_plugins']    = array( 'example/example.php' => array( 'Version' => '1.2.3' ) );

		$this->lock     = new class(
			function (): void {
				++$this->lock_acquires;
			}
		) extends WordPressUpdaterLock {
			public function __construct( private Closure $on_acquire ) {}
			public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
				unset( $owner_operation );
				( $this->on_acquire )();
				return 'token';
			}
			public function release( string $token ): bool {
				return 'token' === $token;
			}
		};
		$this->executor = new class(
			function (): void {
				++$this->executor_calls;
			}
		) extends WordPressCorePackageExecutor {
			public function __construct( private Closure $on_install ) {}
			public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
				if ( '' === $artifact->get_path() || 'example' !== $package_slug || null !== $subdirectory ) {
					throw new RuntimeException( 'Unexpected package target.' );
				}
				( $this->on_install )();
				return CorePackageExecutionResult::succeeded();
			}
		};
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->stop_log_capture();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
				rmdir( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
				unlink( $entry->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
		rmdir( $this->directory );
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

	public function test_empty_zip_archive_reports_empty_rather_than_too_many_entries(): void {
		$path = $this->directory . '/empty.zip';
		// Minimal valid empty ZIP end-of-central-directory record (22 bytes, 0 entries).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only empty ZIP fixture.
		file_put_contents( $path, "PK\x05\x06" . str_repeat( "\x00", 18 ) );

		self::assertSame( 'archive_empty', ArchiveSafety::entry_count_failure( 0 ) );
		$this->assert_archive_rejected( $path );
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
			static fn (): array => array(
				array(
					'id'              => 'example',
					'plugin'          => 'example/example.php',
					'release_version' => '1.2.3',
					'asset_url'       => 'https://github.com/owner/repo/releases/download/v1.2.3/example.zip',
					'asset_sha256'    => $sha256,
					'compatible'      => true,
					'state'           => 'Not installed',
				),
			)
		);

		return $installer->install( 'example' );
	}

	private function assert_archive_installed( string $path ): void {
		self::assertSame( 'installed', $this->install_archive( $path ) );
		self::assertSame( 1, $this->lock_acquires );
		self::assertSame( 1, $this->executor_calls );
		self::assertSame( array(), $this->captured_log_lines() );
		self::assertSame( array(), $this->temp_files() );
	}

	private function assert_archive_rejected( string $path ): void {
		self::assertSame( 'failed', $this->install_archive( $path ) );
		self::assertSame( 0, $this->lock_acquires );
		self::assertSame( 0, $this->executor_calls );
		self::assertSame( array( self::VALIDATE_FAILURE_LOG ), $this->captured_log_lines() );
		self::assertSame( array(), $this->temp_files() );
	}

	/** @return list<string> */
	private function temp_files(): array {
		$files = glob( $this->temp_directory . '/ran-extension-*' );
		self::assertIsArray( $files );
		sort( $files );

		return $files;
	}
}
