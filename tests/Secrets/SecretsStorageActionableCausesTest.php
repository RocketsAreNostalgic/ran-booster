<?php
/**
 * Unit tests for actionable storage setup causes and zero-path location_kind classification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;

require_once __DIR__ . '/SecretsStorageWordPressFunctions.php';

/** Proves actionable storage failure diagnostics, zero-warning ancestor/open_basedir probes, and 3-state location_kind(). */
final class SecretsStorageActionableCausesTest extends TestCase {

	private string $root = '';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		parent::setUp();
		$base = sys_get_temp_dir() . '/ran-booster-causes-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable local fixture directory.
		self::assertTrue( mkdir( $base, 0700, true ) );
		$real = realpath( $base );
		self::assertIsString( $real );
		$this->root = $real;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable WordPress root layout.
		self::assertTrue( mkdir( $this->root . '/site/wp-content/plugins/ran-booster', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary root outside the test fixture tree.
		self::assertTrue( mkdir( $this->root . '/isolated-tmp', 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable wp-config.php fixture.
		self::assertNotFalse( file_put_contents( $this->root . '/site/wp-config.php', "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		if ( '' !== $this->root && is_dir( $this->root ) ) {
			$this->remove_tree( $this->root );
		}
		parent::tearDown();
	}

	public function test_storage_directory_unavailable_detects_open_basedir_exclusion_without_warnings(): void {
		$allowed_root = $this->root . '/site';
		$excluded_dir = $this->root . '/outside-basedir-canary';
		$provisioner  = $this->make_provisioner(
			configured: $excluded_dir . '/ran-booster-store.json',
			open_basedir: $allowed_root
		);

		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert zero PHP warnings under open_basedir exclusion.
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$warnings ): bool {
				$warnings[] = $errno . ':' . $errstr;
				return true;
			}
		);
		try {
			$result = $provisioner->status();
		} finally {
			restore_error_handler();
		}

		self::assertSame( array(), $warnings );
		self::assertSame( 'storage_directory_unavailable', $result->code() );
		self::assertStringContainsString( 'open_basedir', $result->message() );
		self::assertStringNotContainsString( $excluded_dir, $result->message() );
		self::assertStringNotContainsString( $allowed_root, $result->message() );

		$details = $result->diagnostic_details();
		self::assertSame( 'open_basedir_excluded', $details['cause_code'] ?? null );
		self::assertSame( $excluded_dir, $details['component'] ?? null );
		self::assertSame( $allowed_root, $details['open_basedir'] ?? null );
	}

	public function test_storage_directory_unavailable_walks_ancestors_for_missing_symlink_and_non_executable_parents(): void {
		// 1. Missing parent directory (also skipped cleanly above an active open_basedir root).
		$missing_parent = $this->root . '/missing-parent-canary';
		$missing_result = $this->make_provisioner(
			configured: $missing_parent . '/leaf/ran-booster-store.json',
			open_basedir: $this->root
		)->status();
		self::assertSame( 'storage_directory_unavailable', $missing_result->code() );
		self::assertSame( 'missing_parent', $missing_result->diagnostic_details()['cause_code'] ?? null );
		self::assertSame( $missing_parent, $missing_result->diagnostic_details()['component'] ?? null );
		self::assertStringNotContainsString( $missing_parent, $missing_result->message() );

		// 2. Symlinked parent directory (broken symlink target makes leaf invisible).
		$symlink_parent = $this->root . '/symlink-parent-canary';
		self::assertTrue( symlink( $this->root . '/nonexistent-target', $symlink_parent ) );
		$symlink_result = $this->make_provisioner(
			configured: $symlink_parent . '/leaf/ran-booster-store.json',
			validate_pass: true
		)->status();
		self::assertSame( 'storage_directory_unavailable', $symlink_result->code() );
		self::assertSame( 'symlink_parent', $symlink_result->diagnostic_details()['cause_code'] ?? null );
		self::assertSame( $symlink_parent, $symlink_result->diagnostic_details()['component'] ?? null );
		self::assertStringNotContainsString( $symlink_parent, $symlink_result->message() );

		// 3. Non-executable parent directory (0600 prevents traversing to child leaf).
		$locked_parent = $this->root . '/non-exec-parent-canary';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable parent directory.
		self::assertTrue( mkdir( $locked_parent . '/leaf', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove execute bit to verify ancestor traversal diagnostic.
		self::assertTrue( chmod( $locked_parent, 0600 ) );
		try {
			$non_exec_result = $this->make_provisioner(
				configured: $locked_parent . '/leaf/ran-booster-store.json',
				validate_pass: true
			)->status();
			self::assertSame( 'storage_directory_unavailable', $non_exec_result->code() );
			self::assertSame( 'non_executable_parent', $non_exec_result->diagnostic_details()['cause_code'] ?? null );
			self::assertSame( $locked_parent, $non_exec_result->diagnostic_details()['component'] ?? null );
			self::assertStringNotContainsString( $locked_parent, $non_exec_result->message() );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore execute bit for tearDown cleanup.
			chmod( $locked_parent, 0700 );
		}
	}

	public function test_configured_path_unsafe_attaches_failing_rule_and_component_without_leaking_into_message(): void {
		$inside_webroot = $this->root . '/site/private-leak-canary/ran-booster-store.json';
		$result         = $this->make_provisioner(
			configured: $inside_webroot,
			resolver: new PrivateLocationCandidateResolver( $this->root . '/isolated-tmp' )
		)->status();

		self::assertSame( 'configured_path_unsafe', $result->code() );
		self::assertStringNotContainsString( $this->root, $result->message() );
		$details = $result->diagnostic_details();
		self::assertSame( 'configured_path_unsafe', $details['cause_code'] ?? null );
		self::assertSame( 'inside_unsafe_boundary', $details['rule_code'] ?? null );
		self::assertSame( $this->root . '/site', $details['component'] ?? null );
	}

	public function test_ownership_mismatch_attaches_observed_and_expected_uid_without_leaking_uids_in_message(): void {
		$directory = $this->root . '/owned-dir-canary';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable 0700 storage directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$stat = lstat( $directory );
		self::assertIsArray( $stat );
		$observed_uid = $stat['uid'];
		$expected_uid = $observed_uid + 4242;

		$result = $this->make_provisioner(
			configured: $directory . '/ran-booster-store.json',
			effective_uid: $expected_uid,
			validate_pass: true
		)->status();

		self::assertSame( 'storage_directory_unusable', $result->code() );
		self::assertStringContainsString( 'not owned by the PHP process user', $result->message() );
		self::assertStringNotContainsString( (string) $expected_uid, $result->message() );
		self::assertStringNotContainsString( $directory, $result->message() );

		$details = $result->diagnostic_details();
		self::assertSame( 'ownership_mismatch', $details['cause_code'] ?? null );
		self::assertSame( $observed_uid, $details['observed_uid'] ?? null );
		self::assertSame( $expected_uid, $details['expected_uid'] ?? null );
		self::assertSame( $directory, $details['component'] ?? null );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function posix_failure_cases(): array {
		$generic = SecretsStorageUnavailable::REASON_GENERIC;

		return array(
			'flock failure'     => array( $generic, 'flock() failed on /secret-canary/ran-booster-store.json.lock: ENOLCK', 'storage_flock_failed', 'flock_failed' ),
			'open_basedir'      => array( $generic, 'fopen(/secret-canary): open_basedir restriction in effect', 'storage_open_basedir_restricted', 'posix_open_basedir' ),
			'read-only fs'      => array( $generic, 'write failed on /secret-canary: Read-only file system (EROFS)', 'storage_filesystem_read_only', 'posix_read_only' ),
			'disk full'         => array( $generic, 'fwrite(/secret-canary): No space left on device (ENOSPC)', 'storage_disk_full', 'posix_disk_full' ),
			'permission denied' => array( $generic, 'chmod(/secret-canary): Permission denied (EACCES)', 'storage_permission_denied', 'posix_permission_denied' ),
			'posix io error'    => array( $generic, 'fsync(/secret-canary): Input/output error (EIO)', 'storage_posix_error', 'posix_io_error' ),
			'lock unusable'     => array( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, 'Could not lock the encrypted Booster secrets store.', 'storage_lock_unusable', 'flock_failed' ),
		);
	}

	#[DataProvider( 'posix_failure_cases' )]
	public function test_classifies_flock_and_posix_errors_without_echoing_raw_exception_paths(
		string $reason,
		string $exception_message,
		string $expected_code,
		string $expected_cause_code
	): void {
		$directory = $this->root . '/posix-dir';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable 0700 storage directory.
		self::assertTrue( mkdir( $directory, 0700 ) );

		$result = $this->make_provisioner(
			configured: $directory . '/ran-booster-store.json',
			validate_pass: true,
			health_exception: new SecretsStorageUnavailable( $exception_message, $reason )
		)->status();

		self::assertSame( $expected_code, $result->code() );
		self::assertSame( $expected_cause_code, $result->diagnostic_details()['cause_code'] ?? null );
		self::assertStringNotContainsString( '/secret-canary', $result->message() );
	}

	public function test_location_kind_emits_only_closed_three_state_enum(): void {
		$auto_leaf = $this->root . '/.ran-booster/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$custom    = $this->root . '/custom-vault/ran-booster-store.json';
		$wrong_env = '/other-account/.ran-booster/0123456789abcdef0123456789abcdef/ran-booster-store.json';

		self::assertSame(
			SecretsStorageProvisioner::LOCATION_KIND_UNCONFIGURED,
			$this->make_provisioner( configured: null )->location_kind()
		);
		self::assertSame(
			SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT,
			$this->make_provisioner( configured: $auto_leaf )->location_kind()
		);
		self::assertSame(
			SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR,
			$this->make_provisioner( configured: $custom )->location_kind()
		);
		self::assertSame(
			SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR,
			$this->make_provisioner( configured: $wrong_env )->location_kind()
		);
		self::assertSame(
			SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR,
			$this->make_provisioner( configured: false )->location_kind()
		);
	}

	private function make_provisioner(
		string|false|null $configured,
		string $open_basedir = '',
		?int $effective_uid = null,
		bool $validate_pass = false,
		?SecretsStorageUnavailable $health_exception = null,
		?PrivateLocationCandidateResolver $resolver = null
	): SecretsStorageProvisioner {
		$root = $this->root;

		return new class(
			$root,
			$configured,
			$open_basedir,
			$effective_uid,
			$validate_pass,
			$health_exception,
			$resolver ?? new PrivateLocationCandidateResolver( $root . '/isolated-tmp' )
		) extends SecretsStorageProvisioner {
			public function __construct(
				private readonly string $root,
				private readonly string|false|null $configured_value,
				private readonly string $basedir_value,
				private readonly ?int $uid_override,
				private readonly bool $force_validate_pass,
				private readonly ?SecretsStorageUnavailable $health_failure,
				PrivateLocationCandidateResolver $resolver
			) {
				parent::__construct( resolver: $resolver );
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
				return $this->basedir_value;
			}

			protected function effective_uid(): ?int {
				return $this->uid_override ?? parent::effective_uid();
			}

			protected function validate_configured_candidate( string $candidate, bool $operator_configured = false, bool $verified_automatic = false ): bool {
				if ( $this->force_validate_pass ) {
					return true;
				}

				return parent::validate_configured_candidate( $candidate, $operator_configured, $verified_automatic );
			}

			protected function managed_storage_healthy(): bool {
				if ( null !== $this->health_failure ) {
					throw $this->health_failure;
				}

				return false;
			}
		};
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable fixture file/symlink.
			unlink( $path );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Ensure disposable directory is traversable before removal.
		chmod( $path, 0700 );
		$entries = scandir( $path );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					$this->remove_tree( $path . '/' . $entry );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture directory.
		rmdir( $path );
	}
}
