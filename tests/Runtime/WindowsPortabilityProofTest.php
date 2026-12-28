<?php
/**
 * Real-OS portability proofs for Windows filesystem, archive, secrets, and debug capture contracts (#2121).
 *
 * Runs natively on `windows-latest` in CI and remains portable under Linux/macOS PHPUnit runs.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Runtime;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{After, Before};
use PHPUnit\Framework\TestCase;
use RAN\Admin\{ExtensionInstaller, PortabilityController, ProviderSettingsPresenter};
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCoordinator, PreparedArtifact, ReleaseArtifactCleanupFailure, ReleaseArtifactCustodian, WordPressWorkerWakeup};
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageOperationService;
use RAN\PackageRemoval\{PackageRemovalService, WordPressPackageRemovalGateway};
use RAN\Portability\{BlueprintArchive, BlueprintCredential, BlueprintPackage, BlueprintRepositoryVerifier, BlueprintReviewer, ManagedPackageBlueprintExporter, PackageBlueprint, PortabilityApplicationService};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\{PosixFilesystemProbe, PosixLockedFile, SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult, SecretsStorageUnavailable};
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{AssertsExceptions, TestReleaseArtifactCustody};
use RAN\UpdaterSupport\V1\{ArchiveSafety, PackageDirectory, TemporaryArchive};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionMethod;
use RuntimeException;
use ZipArchive;

/** Verifies Booster's five Windows portability contracts on native OS semantics. */
final class WindowsPortabilityProofTest extends TestCase {

	use AssertsExceptions;

	private const string SEAL_PASSWORD = 'correct-horse-battery-staple-2121';
	private const string PLUGIN_HEADER = "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n";

	private string $workspace;

	#[Before]
	protected function set_up(): void {
		$dir             = self::make_dir( rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-booster-win-proof-' . bin2hex( random_bytes( 8 ) ), true );
		$real            = realpath( $dir );
		$this->workspace = is_string( $real ) ? $real : $dir;
		defined( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ) || define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1048576 );
	}

	#[After]
	protected function tear_down(): void {
		InMemorySiteKeyStore::reset();
		$this->remove_tree( $this->workspace );
	}

	public function test_encrypted_secrets_fail_closed_while_constant_credentials_stay_usable(): void {
		$probe      = new PosixFilesystemProbe();
		$owned_leaf = null;

		self::assertFalse( $probe->probe( 'C:\\ran-booster\\.ran-booster\\0123456789abcdef\\ran-booster-store.json', $owned_leaf ) );
		self::assertNull( $owned_leaf );

		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::assertFalse( $probe->probe( '/var/private/.ran-booster/0123456789abcdef/ran-booster-store.json', $owned_leaf ) );
			self::assertNull( $owned_leaf );

			$provisioner = new SecretsStorageProvisioner();
			foreach ( array( $provisioner->status(), $provisioner->provision() ) as $result ) {
				self::assertSame( SecretsStorageProvisioningResult::UNSUPPORTED, $result->status() );
				self::assertSame( 'local_posix_unavailable', $result->code() );
				self::assertFalse( $result->can_provision_automatically() );
				self::assertNull( $result->candidate_path() );
			}
		}

		$policies = ShippedSecretPolicyCatalog::create();
		$token    = 'ghp_' . str_repeat( 'e', 36 );
		$secrets  = SecretsFileTestFactory::create( null, array( 'RAN_BOOSTER_GH_TOKEN' => $token ), $policies );
		$material = $secrets->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE );
		self::assertIsArray( $material );
		self::assertSame( 'constant', $material['source'] ?? null );
		self::assertSame( $token, $material['secret'] ?? null );

		if ( 'Windows' === PHP_OS_FAMILY ) {
			$store_path = $this->workspace . DIRECTORY_SEPARATOR . 'ran-booster-store.json';
			$metadata   = array(
				'label'         => 'Stored',
				'kind'          => 'classic',
				'configuration' => array(),
			);
			self::assert_throws( SecretsStorageUnavailable::class, static fn () => SecretsFileTestFactory::create( $store_path, array(), $policies )->save_credential( 'gh', 'stored', $metadata, implode( '_', array( 'ghp', str_repeat( '0', 36 ) ) ) ) );
			self::assertFileDoesNotExist( $store_path );
		}
	}

	public function test_transporter_blueprint_staging_exports_public_and_fails_closed_for_credentials(): void {
		$package      = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'R_example', 'owner/example', 'main', null );
		$public       = new PackageBlueprint( array( $package ) );
		$package_ref  = array(
			'type'       => 'plugin',
			'identifier' => 'example/example.php',
		);
		$credentialed = new PackageBlueprint( array( $package ), array( new BlueprintCredential( 'gh', 'Deploy token', 'pat', array(), 'example-blueprint-secret-value', array( $package_ref ) ) ) );
		$archive      = new BlueprintArchive();
		$controller   = $this->portability_controller( $archive );
		$stage_method = new ReflectionMethod( $controller, 'staged_export_bytes' );
		$staging_glob = rtrim( (string) realpath( sys_get_temp_dir() ), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-booster-blueprint-*';

		foreach ( array( array( 'public-blueprint.zip', $public, null ), array( 'sealed-blueprint.zip', $credentialed, self::SEAL_PASSWORD ) ) as [ $file, $blueprint, $password ] ) {
			$zip = $this->workspace . DIRECTORY_SEPARATOR . $file;
			$archive->write_to( $zip, $blueprint, $password );
			self::assertSame( $blueprint->canonical_json(), $archive->read_from( $zip, $password )->canonical_json() );
		}

		$step  = 'temp_dir';
		$bytes = $stage_method->invokeArgs( $controller, ( 'Windows' === PHP_OS_FAMILY ) ? array( $public, null, &$step ) : array( $public, null, &$step, true ) );
		self::assertIsString( $bytes );
		self::assertStringStartsWith( 'PK', $bytes );
		self::assertSame( $public->canonical_json(), $archive->read_from( self::write_file( $this->workspace . DIRECTORY_SEPARATOR . 'staged-public.zip', $bytes ), null )->canonical_json() );
		self::assert_no_matches( $staging_glob );

		if ( 'Windows' === PHP_OS_FAMILY ) {
			$cred_step = 'temp_dir';
			self::assert_throws( InvalidArgumentException::class, static fn () => $stage_method->invokeArgs( $controller, array( $credentialed, self::SEAL_PASSWORD, &$cred_step ) ) );
			self::assert_no_matches( $staging_glob );
		}
	}

	public function test_release_and_extension_archive_custody_handles_permissions_hashing_and_cleanup(): void {
		$zip_src  = $this->write_zip(
			'release-source.zip',
			array(
				'example/example.php' => self::PLUGIN_HEADER,
				'example/readme.txt'  => 'Release payload',
			)
		);
		$prepared = ReleaseArtifactCustodian::claim( TestReleaseArtifactCustody::from_path( $zip_src, str_repeat( 'a', 40 ), '1.2.3' ) );
		$copied   = $prepared->get_path();
		self::assertFileDoesNotExist( $zip_src );
		self::assertFileExists( $copied );
		$prepared->assert_unchanged();
		$prepared->cleanup();
		self::assertFileDoesNotExist( $copied );
		self::assertDirectoryDoesNotExist( dirname( $copied ) );
		$bad_src = self::write_file( $this->workspace . DIRECTORY_SEPARATOR . 'mismatch.zip', 'mismatch-payload' );
		self::assertNotInstanceOf( ReleaseArtifactCleanupFailure::class, self::assert_throws( RuntimeException::class, static fn () => ReleaseArtifactCustodian::claim( new TestReleaseArtifactCustody( $bad_src, str_repeat( 'b', 40 ), '1.2.3', strlen( 'mismatch-payload' ), str_repeat( '0', 64 ) ) ) ) );
		self::assertFileDoesNotExist( $bad_src );
		list( $installer, $validate_method, $extension ) = self::extension_validator();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test fixture archive bytes.
		$archive_bytes  = (string) file_get_contents( $this->write_zip( 'extension-source.zip', array( 'example/example.php' => self::PLUGIN_HEADER ) ) );
		$archive_sha256 = hash( 'sha256', $archive_bytes );
		$allocated_path = $this->workspace . DIRECTORY_SEPARATOR . 'ext-temp-' . bin2hex( random_bytes( 6 ) ) . '.zip';

		self::assertSame(
			$archive_sha256,
			TemporaryArchive::with_archive(
				static function () use ( $allocated_path ): string {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Allocate an empty file matching wp_tempnam() custody contract.
					self::assertTrue( touch( $allocated_path ) );
					return $allocated_path;
				},
				static function ( string $path ) use ( $archive_bytes ): void {
					self::chmod_path( $path, 0600 );
					self::write_file( $path, $archive_bytes );
				},
				static function ( string $path, string $digest ) use ( $installer, $validate_method, $extension ): string {
					$identity = PreparedArtifact::regular_file_identity( $path );
					self::assertIsArray( $identity );
					$artifact = new PreparedArtifact( $path, $extension['id'], $extension['release_version'], $digest, $identity['device'], $identity['inode'], $identity['size'], $identity['permissions'], $identity['links'] );
					$artifact->assert_unchanged();
					$validate_method->invoke( $installer, $path, $extension, 1048576 );
					return $digest;
				},
				1048576,
				$archive_sha256
			)
		);
		self::assertFileDoesNotExist( $allocated_path );
		$readonly_dir = self::make_dir( $this->workspace . DIRECTORY_SEPARATOR . 'readonly-copy' );
		$readonly     = self::write_file( $readonly_dir . DIRECTORY_SEPARATOR . 'archive.zip', 'locked' );
		self::assertTrue( self::chmod_path( $readonly, 0444 ) );
		self::assertTrue( ( new ReflectionMethod( ReleaseArtifactCustodian::class, 'remove_copy' ) )->invoke( null, $readonly, $readonly_dir ) );
		self::assertFileDoesNotExist( $readonly );
		self::assertDirectoryDoesNotExist( $readonly_dir );
	}

	public function test_temporary_debug_capture_cleans_up_staging_files_and_deletes_cleanly(): void {
		$capture = new TemporaryDebugCapture( $this->workspace . DIRECTORY_SEPARATOR . 'ran-booster-store.json', static fn (): int => 1770000000 );

		self::assertSame( 'active', $capture->start()['state'] );
		self::assert_no_matches( $this->workspace . DIRECTORY_SEPARATOR . '.ran-booster-debug-*' );
		self::assertTrue( $capture->append( 'windows portability proof line' ) );
		$snapshot = $capture->snapshot();
		self::assertSame( 'active', $snapshot['state'] );
		self::assertCount( 1, $snapshot['entries'] );
		self::assertSame( 'windows portability proof line', $snapshot['entries'][0]['line'] ?? null );
		self::assertSame( 'retained', $capture->stop()['state'] );
		self::assertTrue( $capture->delete() );
		self::assertFileDoesNotExist( $this->workspace . DIRECTORY_SEPARATOR . 'ran-booster-debug.php' );
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
	}

	public function test_path_and_archive_boundaries_enforce_drive_separator_case_and_reserved_rules(): void {
		self::assertSame( 'C:/Sites/wp-content/plugins', PosixLockedFile::normalize_path( 'C:\\Sites\\wp-content\\plugins\\' ) );
		self::assertFalse( PosixLockedFile::is_absolute_canonical_path( 'C:\\Sites\\ran-booster-store.json' ) );
		self::assertFalse( PosixLockedFile::has_symlink_component( self::write_file( $this->workspace . DIRECTORY_SEPARATOR . 'boundary.txt', 'ok' ) ) );

		self::assertSame( 'path_unsafe_character', ArchiveSafety::path_failure( 'C:\\example\\example.php' ) );
		self::assertSame( 'path_unsafe_character', ArchiveSafety::path_failure( 'example\\example.php' ) );
		self::assertTrue( PackageDirectory::names_collide( 'MyPlugin', 'myplugin' ) );
		self::assertFalse( PackageDirectory::names_collide( 'MyPlugin', 'other-plugin' ) );
		self::assertFalse( PackageDirectory::is_valid_name( 'con.php' ) );
		self::assertFalse( PackageDirectory::is_valid_name( 'nul' ) );
		self::assertTrue( PackageDirectory::is_valid_name( 'my-plugin' ) );
		self::assertSame( 'component_reserved_name', ArchiveSafety::path_failure( 'example/con.php' ) );
		self::assertSame( 'component_reserved_name', ArchiveSafety::path_failure( 'example/nul' ) );

		list( $installer, $validate_method, $extension ) = self::extension_validator();
		$cases = array(
			'case-collision' => array( array( 'example/ReadMe.txt', 'example/readme.txt' ), 'Duplicate release archive entry.' ),
			'reserved-con'   => array( array( 'example/con.php' ), 'Invalid release archive path.' ),
			'reserved-nul'   => array( array( 'example/nul' ), 'Invalid release archive path.' ),
		);

		foreach ( $cases as $label => [ $extra_paths, $expected_message ] ) {
			$zip_path = $this->write_zip( $label . '.zip', array( 'example/example.php' => self::PLUGIN_HEADER ) + array_fill_keys( $extra_paths, 'payload' ) );
			self::assertSame( $expected_message, self::assert_throws( RuntimeException::class, static fn () => $validate_method->invoke( $installer, $zip_path, $extension, 1048576 ) )->getMessage() );
		}
	}

	/** @return array{0: ExtensionInstaller, 1: ReflectionMethod, 2: array{id: string, plugin: string, release_version: string, asset_url: string, asset_sha256: string, compatible: bool, state: string}} */
	private static function extension_validator(): array {
		$installer = new ExtensionInstaller( new WordPressUpdaterLock(), new WordPressCorePackageExecutor(), static fn (): array => array() );
		return array(
			$installer,
			new ReflectionMethod( $installer, 'validate_archive' ),
			array(
				'id'              => 'example',
				'plugin'          => 'example/example.php',
				'release_version' => '1.2.3',
				'asset_url'       => 'https://example.test/example.zip',
				'asset_sha256'    => str_repeat( 'c', 64 ),
				'compatible'      => true,
				'state'           => 'Not installed',
			),
		);
	}

	private function portability_controller( BlueprintArchive $archive ): PortabilityController {
		$plugins     = $this->createStub( PluginRepository::class );
		$themes      = $this->createStub( ThemeRepository::class );
		$secrets     = new SecretsFile( null, array() );
		$providers   = new ProviderRegistry();
		$attempts    = new DeploymentAttemptRepository();
		$lock        = new WordPressUpdaterLock();
		$coordinator = new DeploymentCoordinator( $attempts, $plugins, $themes, $providers, new WordPressWorkerWakeup( $attempts ), $this->workspace . DIRECTORY_SEPARATOR . '.maintenance', $lock );
		$removals    = new PackageRemovalService( $plugins, $themes, new WordPressPackageRemovalGateway(), $attempts, $lock );
		$operations  = new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock );
		return new PortabilityController( new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ), $archive, new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $providers, $secrets ), $operations, $secrets ), new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() ) );
	}

	/** @param array<string, string> $entries */
	private function write_zip( string $filename, array $entries ): string {
		$path = $this->workspace . DIRECTORY_SEPARATOR . $filename;
		$zip  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $entries as $name => $content ) {
			self::assertTrue( $zip->addFromString( $name, $content ) );
		}
		self::assertTrue( $zip->close() );
		return $path;
	}

	private static function assert_no_matches( string $pattern ): void {
		$matches = glob( $pattern );
		self::assertSame( array(), is_array( $matches ) ? $matches : array() );
	}

	private static function make_dir( string $path, bool $recursive = false ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated test fixture directory for native OS proofs.
		self::assertTrue( mkdir( $path, 0700, $recursive ) );
		return $path;
	}

	private static function write_file( string $path, string $contents ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist isolated test fixture bytes on native OS filesystem.
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
		return $path;
	}

	private static function chmod_path( string $path, int $mode ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Adjust isolated test fixture permissions on native OS filesystem.
		return chmod( $path, $mode );
	}

	private function remove_tree( string $path ): void {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return;
		}
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			is_link( $path ) || self::chmod_path( $path, 0600 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated test fixture file.
			unlink( $path );
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( $path . DIRECTORY_SEPARATOR . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated test fixture directory.
		rmdir( $path );
	}
}
