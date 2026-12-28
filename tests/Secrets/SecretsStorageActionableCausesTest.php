<?php
/**
 * Unit tests for actionable storage setup causes, real open_basedir warning-freedom, and 3-state location_kind.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\EncryptedSecretsStore;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Tests\Support\AssertsExceptions;

require_once __DIR__ . '/SecretsStorageWordPressFunctions.php';

/** Proves real EncryptedSecretsStore POSIX/flock cause propagation, zero unsilenced open_basedir warnings, and 3-state location_kind(). */
final class SecretsStorageActionableCausesTest extends TestCase {
	use AssertsExceptions;

	private string $root          = '';
	private int $validation_calls = 0;

	#[Before]
	protected function set_up_fixture(): void {
		$temp_root = realpath( sys_get_temp_dir() );
		self::assertIsString( $temp_root );
		$this->root = $temp_root . '/ran-booster-causes-' . bin2hex( random_bytes( 6 ) );
		self::make_dir( $this->root . '/site/wp-content/plugins/ran-booster', true );
		self::make_dir( $this->root . '/isolated-tmp' );
		self::write_bytes( $this->root . '/site/wp-config.php', "<?php\n/* That's all, stop editing! Happy publishing. */\n" );
	}

	#[After]
	protected function tear_down_fixture(): void {
		InMemorySiteKeyStore::reset();
		$this->remove_tree( $this->root );
		$this->root             = '';
		$this->validation_calls = 0;
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_open_basedir_emits_zero_unsilenced_warnings_for_location_kind_unsafe_path_and_excluded_dir(): void {
		$allowed_root = $this->root . '/site';
		$excluded_dir = '/ran-booster-outside-basedir-' . bin2hex( random_bytes( 4 ) );
		$basedir      = realpath( dirname( __DIR__, 2 ) ) . PATH_SEPARATOR . dirname( (string) realpath( sys_get_temp_dir() ) );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Exercise real PHP open_basedir enforcement in an isolated process.
		self::assertNotFalse( ini_set( 'open_basedir', $basedir ) );

		$unsilenced     = array();
		$prev_reporting = self::error_reporting_level( E_ALL );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert zero unsilenced PHP warnings under real open_basedir.
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$unsilenced ): bool {
				if ( 0 !== ( self::error_reporting_level() & $errno ) ) {
					$unsilenced[] = $errno . ':' . $errstr;
				}
				return true;
			}
		);
		try {
			self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR, $this->make_provisioner( configured: $excluded_dir . '/ran-booster-store.json' )->location_kind() );

			$this->validation_calls = 0;
			$unsafe_result          = $this->make_provisioner( configured: $allowed_root . '/private-leak/ran-booster-store.json' )->status();
			self::assertSame( 'configured_path_unsafe', $unsafe_result->code() );
			self::assertSame( 'inside_unsafe_boundary', $unsafe_result->diagnostic_details()['rule_code'] ?? null );
			self::assertSame( $allowed_root, $unsafe_result->diagnostic_details()['component'] ?? null );
			self::assertSame( 1, $this->validation_calls );
			self::assertStringNotContainsString( $this->root, $unsafe_result->message() );

			$excluded_result = $this->make_provisioner( configured: $excluded_dir . '/ran-booster-store.json', validate_pass: true )->status();
			self::assert_status_cause( $excluded_result, 'storage_directory_unavailable', 'open_basedir_excluded', $excluded_dir );
			self::assertSame( $basedir, $excluded_result->diagnostic_details()['open_basedir'] ?? null );
			self::assertStringNotContainsString( $basedir, $excluded_result->message() );
		} finally {
			restore_error_handler();
			self::error_reporting_level( $prev_reporting );
		}

		self::assertSame( array(), $unsilenced );
	}

	public function test_real_open_basedir_rejects_symlink_alias_inside_webroot_and_git_with_zero_warnings(): void {
		$site  = $this->root . '/site';
		$alias = $this->root . '/alias-outside-basedir';
		self::make_dir( $site . '/wp-content/git-vault/.git', true );
		self::assertTrue( symlink( $site . '/wp-content', $alias ) );

		$repo_root = (string) realpath( dirname( __DIR__, 2 ) );
		$basedir   = $repo_root . PATH_SEPARATOR . $site . PATH_SEPARATOR . $this->root . '/isolated-tmp';
		$script    = 'require $argv[1];$r=new RAN\Secrets\PrivateLocationCandidateResolver($argv[2]);$f=null;$ok=$r->validate_configured($argv[3],$argv[4],$argv[4]."/wp-content",$argv[4]."/wp-content/plugins/ran-booster",$argv[4],true,false,array(),$f);echo json_encode(array("ok"=>$ok,"code"=>$f["code"]??null));';
		$cmd       = array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-d', 'open_basedir=' . $basedir, '-r', $script, $repo_root . '/vendor/autoload.php', $this->root . '/isolated-tmp', $alias . '/git-vault/ran-booster-store.json', $site );
		$pipe_spec = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Real open_basedir subprocess proves symlink alias outside basedir text is rejected with 0 unsilenced warnings.
		$proc = proc_open( $cmd, $pipe_spec, $pipes );
		self::assertIsResource( $proc );
		try {
			$stdout = (string) stream_get_contents( $pipes[1] );
			$stderr = (string) stream_get_contents( $pipes[2] );
		} finally {
			foreach ( $pipes as $pipe ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close real open_basedir subprocess pipes.
				fclose( $pipe );
			}
			$exit_code = proc_close( $proc );
		}
		self::assertSame( array( 0, '' ), array( $exit_code, $stderr ) );
		$decoded = json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertFalse( $decoded['ok'] );
		self::assertContains( $decoded['code'], array( 'inside_unsafe_boundary', 'symlink_or_unreadable_component' ) );
	}

	public function test_storage_directory_unavailable_walks_ancestors_for_missing_symlink_and_non_executable_parents(): void {
		$missing_parent = $this->root . '/missing-parent-canary';
		self::assert_status_cause( $this->make_provisioner( configured: $missing_parent . '/leaf/ran-booster-store.json', open_basedir: $this->root )->status(), 'storage_directory_unavailable', 'missing_parent', $missing_parent );

		$symlink_parent = $this->root . '/symlink-parent-canary';
		self::assertTrue( symlink( $this->root . '/nonexistent-target', $symlink_parent ) );
		self::assert_status_cause( $this->make_provisioner( configured: $symlink_parent . '/leaf/ran-booster-store.json', validate_pass: true )->status(), 'storage_directory_unavailable', 'symlink_parent', $symlink_parent );

		$locked_parent = $this->root . '/non-exec-parent-canary';
		self::make_dir( $locked_parent . '/leaf', true );
		self::assertTrue( self::set_mode( $locked_parent, 0600 ) );
		try {
			self::assert_status_cause( $this->make_provisioner( configured: $locked_parent . '/leaf/ran-booster-store.json', validate_pass: true )->status(), 'storage_directory_unavailable', 'non_executable_parent', $locked_parent );
		} finally {
			self::set_mode( $locked_parent, 0700 );
		}
	}

	public function test_ownership_mismatch_attaches_observed_and_expected_uid_without_leaking_uids_in_message(): void {
		$directory = self::make_dir( $this->root . '/owned-dir-canary' );
		$stat      = lstat( $directory );
		self::assertIsArray( $stat );
		$observed_uid = $stat['uid'];
		$expected_uid = $observed_uid + 4242;
		$result       = $this->make_provisioner( configured: $directory . '/ran-booster-store.json', effective_uid: $expected_uid, validate_pass: true )->status();

		self::assert_status_cause( $result, 'storage_directory_unusable', 'ownership_mismatch', $directory );
		self::assertStringContainsString( 'not owned by the PHP process user', $result->message() );
		self::assertStringNotContainsString( (string) $expected_uid, $result->message() );
		self::assertSame( array( $observed_uid, $expected_uid ), array( $result->diagnostic_details()['observed_uid'] ?? null, $result->diagnostic_details()['expected_uid'] ?? null ) );
	}

	/** @return array<string, array{string, string, string}> */
	public static function real_store_write_cause_cases(): array {
		return array(
			'disk full (ENOSPC)'   => array( 'fwrite(/secret-canary): No space left on device (ENOSPC)', 'storage_disk_full', SecretsStorageUnavailable::CAUSE_POSIX_DISK_FULL ),
			'read-only fs (EROFS)' => array( 'rename(/secret-canary): Read-only file system (EROFS)', 'storage_filesystem_read_only', SecretsStorageUnavailable::CAUSE_POSIX_READ_ONLY ),
			'permission (EACCES)'  => array( 'chmod(/secret-canary): Permission denied (EACCES)', 'storage_permission_denied', SecretsStorageUnavailable::CAUSE_POSIX_PERMISSION_DENIED ),
			'open_basedir'         => array( 'fopen(/secret-canary): open_basedir restriction in effect', 'storage_open_basedir_restricted', SecretsStorageUnavailable::CAUSE_POSIX_OPEN_BASEDIR ),
			'posix io error (EIO)' => array( 'fsync(/secret-canary): Input/output error (EIO)', 'storage_posix_error', SecretsStorageUnavailable::CAUSE_POSIX_IO_ERROR ),
		);
	}

	#[DataProvider( 'real_store_write_cause_cases' )]
	public function test_encrypted_secrets_store_propagates_posix_write_causes_into_provisioner_status( string $os_warning, string $expected_code, string $expected_cause_code ): void {
		$store_path    = self::make_dir( $this->root . '/real-store-write' ) . '/ran-booster-store.json';
		$write_failure = static function () use ( $os_warning ): false {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped -- Populate error_get_last() identically to a failing native POSIX syscall.
			@trigger_error( $os_warning, E_USER_WARNING );
			return false;
		};
		$caught        = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn () => EncryptedSecretsStore::replace_ciphertext_at( $store_path, '{"v":1}', self::set_mode( ... ), $write_failure, static fn (): bool => false, static fn (): ?int => function_exists( 'posix_geteuid' ) ? posix_geteuid() : null )
		);

		self::assertSame( $expected_cause_code, $caught->cause_code() );
		self::assertStringNotContainsString( '/secret-canary', $caught->getMessage() );
		$result = $this->make_provisioner( configured: $store_path, validate_pass: true, health_exception: $caught )->status();
		self::assert_status_cause( $result, $expected_code, $expected_cause_code );
		self::assertStringNotContainsString( '/secret-canary', $result->message() );
	}

	public function test_real_secrets_file_propagates_read_eacces_and_flock_failure_causes(): void {
		$store_path = self::make_dir( $this->root . '/real-store-read' ) . '/ran-booster-store.json';
		self::write_bytes( $store_path . '.lock', '', 0600 );
		self::write_bytes( $store_path, 'ciphertext', 0000 );
		$secrets = SecretsFileTestFactory::create( $store_path );
		SecretsFileTestFactory::key_store( $store_path )->load_or_create();

		try {
			$read_failure = self::assert_throws( SecretsStorageUnavailable::class, static fn () => $secrets->has_healthy_managed_storage() );
		} finally {
			self::set_mode( $store_path, 0600 );
		}
		self::assertSame( array( SecretsStorageUnavailable::REASON_FILE_UNUSABLE, SecretsStorageUnavailable::CAUSE_POSIX_PERMISSION_DENIED ), array( $read_failure->reason(), $read_failure->cause_code() ) );
		self::assertStringNotContainsString( $store_path, $read_failure->getMessage() );

		self::assert_status_cause( $this->make_provisioner( configured: $store_path, validate_pass: true, health_exception: $read_failure )->status(), 'storage_file_unusable', SecretsStorageUnavailable::CAUSE_POSIX_PERMISSION_DENIED );
		self::assert_status_cause( $this->make_provisioner( configured: $store_path, validate_pass: true, health_exception: new SecretsStorageUnavailable( 'Could not lock the encrypted Booster secrets store.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, SecretsStorageUnavailable::CAUSE_FLOCK_FAILED ) )->status(), 'storage_flock_failed', SecretsStorageUnavailable::CAUSE_FLOCK_FAILED );
	}

	public function test_location_kind_emits_only_closed_three_state_enum(): void {
		$auto_leaf = $this->root . '/.ran-booster/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_UNCONFIGURED, $this->make_provisioner( configured: null )->location_kind() );
		self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT, $this->make_provisioner( configured: $auto_leaf )->location_kind() );
		self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR, $this->make_provisioner( configured: $this->root . '/custom-vault/ran-booster-store.json' )->location_kind() );
		self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR, $this->make_provisioner( configured: '/other-account/.ran-booster/0123456789abcdef0123456789abcdef/ran-booster-store.json' )->location_kind() );
		self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR, $this->make_provisioner( configured: false )->location_kind() );
	}

	private function make_provisioner( string|false|null $configured, string $open_basedir = '', ?int $effective_uid = null, bool $validate_pass = false, ?SecretsStorageUnavailable $health_exception = null ): SecretsStorageProvisioner {
		return new class( $this->root, $configured, $open_basedir, $effective_uid, $validate_pass, $health_exception, fn (): int => ++$this->validation_calls ) extends SecretsStorageProvisioner {
			/** @param \Closure(): int $on_validate */
			public function __construct( private readonly string $root, private readonly string|false|null $configured_value, private readonly string $basedir_value, private readonly ?int $uid_override, private readonly bool $force_validate_pass, private readonly ?SecretsStorageUnavailable $health_failure, private readonly \Closure $on_validate ) {
				parent::__construct( resolver: new PrivateLocationCandidateResolver( $root . '/isolated-tmp' ) );
			}
			protected function configured_path(): string|false|null {
				return $this->configured_value;
			}
			protected function wordpress_root(): string {
				return $this->root . '/site';
			}
			protected function content_directory(): string {
				return $this->root . '/site/wp-content';
			}
			protected function plugin_directory(): string {
				return $this->root . '/site/wp-content/plugins/ran-booster';
			}
			protected function document_root(): string {
				return $this->root . '/site';
			}
			protected function included_files(): array {
				return array( $this->root . '/site/wp-config.php' );
			}
			protected function open_basedir_setting(): string {
				return '' !== $this->basedir_value ? $this->basedir_value : parent::open_basedir_setting();
			}
			protected function effective_uid(): ?int {
				return $this->uid_override ?? parent::effective_uid();
			}
			protected function validate_configured_candidate( string $candidate, bool $operator_configured = false, bool $verified_automatic = false ): bool {
				( $this->on_validate )();
				return $this->force_validate_pass || parent::validate_configured_candidate( $candidate, $operator_configured, $verified_automatic );
			}
			protected function managed_storage_healthy(): bool {
				if ( null !== $this->health_failure ) {
					throw $this->health_failure;
				}
				return false;
			}
		};
	}

	private static function assert_status_cause( SecretsStorageProvisioningResult $result, string $code, string $cause_code, ?string $component = null ): void {
		$details = $result->diagnostic_details();
		self::assertSame( $code, $result->code() );
		self::assertSame( $cause_code, $details['cause_code'] ?? null );
		if ( null !== $component ) {
			self::assertSame( $component, $details['component'] ?? null );
			self::assertStringNotContainsString( $component, $result->message() );
		}
	}

	private static function error_reporting_level( ?int $level = null ): int {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Manage error_reporting(E_ALL) and read-only @-suppression mask checks during warning capture.
		return error_reporting( $level );
	}

	private static function make_dir( string $path, bool $recursive = false ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable 0700 fixture directory owned by this test.
		self::assertTrue( mkdir( $path, 0700, $recursive ) );
		return $path;
	}

	private static function write_bytes( string $path, string $bytes, ?int $mode = null ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable fixture file owned by this test.
		self::assertNotFalse( file_put_contents( $path, $bytes ) );
		if ( null !== $mode ) {
			self::assertTrue( self::set_mode( $path, $mode ) );
		}
	}

	private static function set_mode( string $path, int $mode ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Apply required POSIX mode on disposable fixture paths.
		return chmod( $path, $mode );
	}

	private function remove_tree( string $path ): void {
		if ( '' === $path || ( ! is_link( $path ) && ! file_exists( $path ) ) ) {
			return;
		}
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable fixture file/symlink.
			unlink( $path );
			return;
		}
		self::set_mode( $path, 0700 );
		foreach ( array_diff( (array) scandir( $path ), array( '.', '..' ) ) as $entry ) {
			$this->remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture directory.
		rmdir( $path );
	}
}
