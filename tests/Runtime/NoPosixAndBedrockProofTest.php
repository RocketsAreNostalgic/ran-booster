<?php
/**
 * Linux/POSIX runtime proofs for disabled posix_* functions and Bedrock relocated WordPress layouts (#2121).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\{PosixFilesystemProbe, PrivateLocationCandidateResolver, SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult, WpConfigSecretsPathWriter};
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};

/**
 * Verifies fail-closed diagnostics when posix_* is disabled and end-to-end Bedrock layout custody.
 */
final class NoPosixAndBedrockProofTest extends TestCase {

	private const array DISABLED_POSIX = array( 'posix_geteuid', 'posix_getegid', 'posix_getgroups', 'posix_getpwuid', 'posix_getgrgid', 'posix_access' );

	private string $root;
	private string $temporary_boundary;
	private string $site_root;
	private string $document_root;
	private string $abspath;
	private string $wp_content_dir;
	private string $wp_plugin_dir;
	private string $wp_config_path;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::markTestSkipped( 'No-posix and Bedrock proofs run on POSIX hosts.' );
		}

		$suffix                   = bin2hex( random_bytes( 8 ) );
		$base                     = rtrim( sys_get_temp_dir(), '/' );
		$this->root               = $base . '/ran-booster-bedrock-proof-' . $suffix;
		$this->temporary_boundary = $base . '/ran-booster-bedrock-tmp-' . $suffix;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated POSIX fixture directories with strict 0700 mode.
		self::assertTrue( mkdir( $this->root, 0700 ) && mkdir( $this->temporary_boundary, 0700 ) );

		$canonical_root = realpath( $this->root );
		self::assertIsString( $canonical_root );
		$this->root           = $canonical_root;
		$this->site_root      = $this->root . '/site';
		$this->document_root  = $this->site_root . '/web';
		$this->abspath        = $this->document_root . '/wp/';
		$this->wp_content_dir = $this->document_root . '/app';
		$this->wp_plugin_dir  = $this->wp_content_dir . '/plugins';
		$this->wp_config_path = $this->document_root . '/wp-config.php';

		$dirs = array( $this->site_root, $this->site_root . '/config', $this->document_root, $this->document_root . '/wp', $this->wp_content_dir, $this->wp_plugin_dir, $this->wp_plugin_dir . '/ran-booster' );
		foreach ( $dirs as $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real Bedrock layout directories with 0700 mode.
			self::assertTrue( mkdir( $directory, 0700 ) );
		}

		$shim = "<?php\nrequire_once dirname( __DIR__ ) . '/vendor/autoload.php';\nrequire_once dirname( __DIR__ ) . '/config/application.php';\nrequire_once ABSPATH . 'wp-settings.php';\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write Bedrock application.php and minimal wp-config.php shim without stock marker.
		self::assertNotFalse( file_put_contents( $this->site_root . '/config/application.php', "<?php\n// Bedrock application configuration.\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write Bedrock minimal wp-config.php shim without stock stop-editing marker.
		self::assertNotFalse( file_put_contents( $this->wp_config_path, $shim ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restrict wp-config.php fixture to owner-only 0600 permissions.
		self::assertTrue( chmod( $this->wp_config_path, 0600 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		InMemorySiteKeyStore::reset();
		foreach ( array( $this->root ?? '', $this->temporary_boundary ?? '' ) as $path ) {
			if ( '' !== $path ) {
				$this->remove_tree( $path );
			}
		}
	}

	public function test_disabled_posix_functions_fail_closed_with_accurate_diagnostics_and_zero_warnings(): void {
		$storage_dir = $this->site_root . '/.ran-booster/0123456789abcdef';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create private 0700 directories for no-posix subprocess proof.
		self::assertTrue( mkdir( $this->site_root . '/.ran-booster', 0700 ) && mkdir( $storage_dir, 0700 ) );

		$probe_script = $this->temporary_boundary . '/no-posix-probe.php';
		$payload      = array(
			'repo_root'    => dirname( __DIR__, 2 ),
			'storage_file' => $storage_dir . '/ran-booster-store.json',
			'probe_target' => $this->site_root . '/.ran-booster/fedcba9876543210/ran-booster-store.json',
			'abspath'      => $this->abspath,
			'tmp_boundary' => $this->temporary_boundary,
			'functions'    => self::DISABLED_POSIX,
		);
		$script       = '<?php declare(strict_types=1);' . "\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals for the isolated no-posix child script.
			. '$config = ' . var_export( $payload, true ) . ";\n"
			. <<<'PHP'
error_reporting( E_ALL );
set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
	if ( 0 === ( error_reporting() & $severity ) ) {
		return false;
	}
	throw new ErrorException( $message, 0, $severity, $file, $line );
} );
require $config['repo_root'] . '/vendor/autoload.php';
require $config['repo_root'] . '/tests/Support/WordPressTestStubs.php';

$disabled = array();
foreach ( $config['functions'] as $function_name ) {
	$disabled[ $function_name ] = function_exists( $function_name );
}
$provisioner = new RAN\Secrets\SecretsStorageProvisioner( resolver: new RAN\Secrets\PrivateLocationCandidateResolver( $config['tmp_boundary'] ) );
$status      = $provisioner->status();
$provision   = $provisioner->provision();
$presented   = ( new RAN\Admin\SecretsStorageSetupPresenter() )->build( $status, 'https://example.test/wp-admin/admin-post.php', $config['abspath'] );

$policies          = RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create();
$constant_material = RAN\Tests\Secrets\SecretsFileTestFactory::create( null, array( 'RAN_BOOSTER_GH_TOKEN' => 'ghp_noposixconstanttoken0123456789abcdef' ), $policies )
	->credential_material( 'gh', RAN\Secrets\SecretsFile::CONSTANT_PROFILE );

$file_secrets = RAN\Tests\Secrets\SecretsFileTestFactory::create( $config['storage_file'], array(), $policies );
$ready_failed = false;
$save_failed  = false;
try { $file_secrets->assert_managed_storage_ready(); } catch ( RAN\Secrets\SecretsStorageUnavailable ) { $ready_failed = true; }
try { $file_secrets->save_credential( 'gh', 'stored', array( 'label' => 'Stored', 'kind' => 'classic', 'configuration' => array() ), implode( '_', array( 'ghp', str_repeat( '0', 36 ) ) ) ); } catch ( RAN\Secrets\SecretsStorageUnavailable ) { $save_failed = true; }

$stat       = lstat( dirname( $config['storage_file'] ) );
$owned      = is_array( $stat ) ? RAN\Secrets\PosixLockedFile::owned_by_process( $stat, false ) : true;
$probe      = new RAN\Secrets\PosixFilesystemProbe();
$owned_leaf = null;
$probed     = $probe->probe( $config['probe_target'], $owned_leaf );
if ( is_array( $owned_leaf ) ) {
	$probe->remove_owned_empty_leaf( $config['probe_target'], $owned_leaf );
}
$leftover = glob( dirname( $config['probe_target'] ) . '/.probe-*' );
echo json_encode(
	array(
		'disabled'  => $disabled,
		'status'    => array( $status->status(), $status->code(), $status->can_provision_automatically() ),
		'provision' => array( $provision->status(), $provision->code() ),
		'presenter' => array( $presented['status'], $presented['reason_code'], $presented['can_provision'] ),
		'message'   => $status->message(),
		'constant'  => $constant_material['secret'] ?? null,
		'guards'    => array( $ready_failed, $save_failed, file_exists( $config['storage_file'] ), $owned, $probed, is_array( $leftover ) ? count( $leftover ) : 0 ),
	),
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated child probe script for disabled posix_* verification.
		self::assertNotFalse( file_put_contents( $probe_script, $script ) );

		$command     = array( PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=1', '-d', 'display_startup_errors=1', '-d', 'disable_functions=' . implode( ',', self::DISABLED_POSIX ), $probe_script );
		$descriptors = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute isolated no-posix PHP subprocess to verify zero warnings/fatals under disable_functions.
		$process = proc_open( $command, $descriptors, $pipes );
		self::assertIsResource( $process );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess stdout and stderr pipes.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess stderr pipe.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), 'Subprocess failed: ' . $stderr . "\n" . $stdout );
		self::assertSame( '', trim( $stderr ), 'Expected zero PHP warnings/notices on stderr.' );

		/** @var array<string, mixed> $result */
		$result = json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( array_fill_keys( self::DISABLED_POSIX, false ), $result['disabled'] );
		self::assertSame( array( SecretsStorageProvisioningResult::UNSUPPORTED, 'local_posix_unavailable', false ), $result['status'] );
		self::assertSame( array( SecretsStorageProvisioningResult::UNSUPPORTED, 'local_posix_unavailable' ), $result['provision'] );
		self::assertSame( array( SecretsStorageProvisioningResult::UNSUPPORTED, 'local_posix_unavailable', false ), $result['presenter'] );
		self::assertStringContainsString( 'POSIX', (string) $result['message'] );
		self::assertSame( 'ghp_noposixconstanttoken0123456789abcdef', $result['constant'] );
		self::assertSame( array( true, true, false, false, true, 0 ), $result['guards'] );
	}

	public function test_bedrock_automatic_wp_config_write_fails_closed_with_manual_guidance(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Snapshot Bedrock wp-config.php bytes before provisioning.
		$original_config = (string) file_get_contents( $this->wp_config_path );
		$provisioner     = $this->bedrock_provisioner( null, null );

		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::SETUP_AVAILABLE, $status->status() );
		self::assertIsString( $status->candidate_path() );
		self::assertStringStartsWith( $this->site_root . '/.ran-booster/', $status->candidate_path() );

		$result = $provisioner->provision();
		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'marker_invalid', $result->code() );
		self::assertIsString( $result->candidate_path() );
		self::assertDirectoryDoesNotExist( dirname( $result->candidate_path() ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify zero byte mutation to Bedrock wp-config.php.
		self::assertSame( $original_config, file_get_contents( $this->wp_config_path ) );
		self::assertFileDoesNotExist( $this->wp_config_path . '.ran-booster.lock' );
		self::assertSame( array(), glob( $this->document_root . '/.ran-booster-wp-config-*' ) );

		$presented = ( new SecretsStorageSetupPresenter() )->build( $result, 'https://example.test/wp-admin/admin-post.php', $this->abspath );
		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $presented['status'] );
		self::assertSame( 'marker_invalid', $presented['reason_code'] );
		self::assertFalse( $presented['can_provision'] );
		self::assertIsString( $presented['manual_preflight'] );
		self::assertNotSame( '', $presented['manual_preflight'] );
		self::assertCount( 1, $presented['directory_commands'] );
		self::assertStringContainsString( 'install -d -m 700', $presented['directory_commands'][0] );
		self::assertIsArray( $presented['config_alternatives'] );
		self::assertStringContainsString( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '", $presented['config_alternatives']['define'] );
		self::assertStringContainsString( 'config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $presented['config_alternatives']['wp_cli'] );
	}

	public function test_bedrock_operator_storage_above_document_root_encrypts_locks_and_passes_diagnostics(): void {
		$storage_dir  = $this->site_root . '/.ran-booster/bedrock-operator';
		$storage_file = $storage_dir . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create operator-provisioned storage directories above Bedrock DOCUMENT_ROOT.
		self::assertTrue( mkdir( $this->site_root . '/.ran-booster', 0700 ) && mkdir( $storage_dir, 0700 ) );

		$policies    = ShippedSecretPolicyCatalog::create();
		$secrets     = SecretsFileTestFactory::create( $storage_file, array(), $policies );
		$provisioner = $this->bedrock_provisioner( $storage_file, $secrets );

		$before = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $before->status() );
		self::assertSame( 'path_configured', $before->code() );

		$token = implode( '_', array( 'ghp', str_repeat( 'b', 36 ) ) );
		$secrets->save_credential(
			'gh',
			'bedrock-pat',
			array(
				'label'         => 'Bedrock deploy token',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$token
		);

		self::assertFileExists( $storage_file );
		self::assertFileExists( $storage_file . '.lock' );
		self::assertSame( 0600, fileperms( $storage_file ) & 0777 );
		self::assertSame( 0600, fileperms( $storage_file . '.lock' ) & 0777 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify ciphertext on disk does not contain plaintext token.
		self::assertStringNotContainsString( $token, (string) file_get_contents( $storage_file ) );

		$material = $secrets->credential_material( 'gh', 'bedrock-pat' );
		self::assertIsArray( $material );
		self::assertSame( $token, $material['secret'] ?? null );

		$secrets->assert_managed_storage_ready();
		$after = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_HEALTHY, $after->status() );
		self::assertSame( 'storage_healthy', $after->code() );
	}

	public function test_bedrock_unsafe_boundaries_reject_web_content_plugin_and_abspath_locations(): void {
		$resolver     = new PrivateLocationCandidateResolver( $this->temporary_boundary );
		$unsafe_roots = array(
			'document_root'  => $this->document_root . '/private-secrets',
			'wp_content_dir' => $this->wp_content_dir . '/private-secrets',
			'wp_plugin_dir'  => $this->wp_plugin_dir . '/private-secrets',
			'abspath'        => $this->document_root . '/wp/private-secrets',
		);

		foreach ( $unsafe_roots as $label => $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real unsafe boundary candidate directory for rejection proof.
			self::assertTrue( mkdir( $directory, 0700 ) );
			$candidate = $directory . '/ran-booster-store.json';
			foreach ( array( true, false ) as $operator_configured ) {
				self::assertFalse( $resolver->validate_configured( $candidate, $this->abspath, $this->wp_content_dir, $this->wp_plugin_dir . '/ran-booster', $this->document_root, $operator_configured, false, array( $this->wp_plugin_dir ) ), 'Boundary must reject ' . $label );
			}
			// Without DOCUMENT_ROOT, inner WordPress boundaries still reject independently while a bare web-root sibling is no longer masked by DOCUMENT_ROOT.
			self::assertSame(
				'document_root' === $label,
				$resolver->validate_configured( $candidate, $this->abspath, $this->wp_content_dir, $this->wp_plugin_dir . '/ran-booster', null, true, false, array( $this->wp_plugin_dir ) ),
				'Independent boundary check without DOCUMENT_ROOT failed for ' . $label
			);
			$status = $this->bedrock_provisioner( $candidate, null )->status();
			self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $status->status(), 'Provisioner must reject ' . $label );
			self::assertSame( 'configured_path_unsafe', $status->code(), 'Expected configured_path_unsafe for ' . $label );
		}
	}

	private function bedrock_provisioner( ?string $configured_path, ?SecretsFile $secrets ): SecretsStorageProvisioner {
		$layout = array(
			'abspath'     => $this->abspath,
			'content_dir' => $this->wp_content_dir,
			'plugins_dir' => $this->wp_plugin_dir,
			'doc_root'    => $this->document_root,
			'wp_config'   => $this->wp_config_path,
		);

		return new class( new PrivateLocationCandidateResolver( $this->temporary_boundary ), new PosixFilesystemProbe(), new WpConfigSecretsPathWriter(), $secrets, $layout, $configured_path ) extends SecretsStorageProvisioner {
			/** @param array{abspath: string, content_dir: string, plugins_dir: string, doc_root: string, wp_config: string} $layout */
			public function __construct( PrivateLocationCandidateResolver $resolver, PosixFilesystemProbe $probe, WpConfigSecretsPathWriter $writer, ?SecretsFile $secrets, private readonly array $layout, private readonly ?string $configured_file ) {
				parent::__construct( $resolver, $probe, $writer, $secrets );
			}

			protected function wordpress_root(): string {
				return $this->layout['abspath'];
			}
			protected function content_directory(): string {
				return $this->layout['content_dir'];
			}
			protected function plugin_directory(): string {
				return $this->layout['plugins_dir'] . '/ran-booster';
			}
			protected function plugins_directory(): string {
				return $this->layout['plugins_dir'];
			}
			protected function document_root(): string {
				return $this->layout['doc_root'];
			}
			protected function included_files(): array {
				return array( $this->layout['wp_config'] );
			}
			protected function configured_path(): ?string {
				return $this->configured_file;
			}
		};
	}

	private function remove_tree( string $path ): void {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return;
		}
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Ensure fixture file is writable before cleanup.
			@chmod( $path, 0600 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated Bedrock fixture file.
			unlink( $path );
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Ensure fixture directory is traversable before cleanup.
		@chmod( $path, 0700 );
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated Bedrock fixture directory.
		rmdir( $path );
	}
}
