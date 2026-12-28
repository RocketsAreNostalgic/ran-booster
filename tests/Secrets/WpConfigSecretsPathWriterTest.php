<?php
/**
 * Atomic, inode-verified wp-config.php secrets path writer tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Native local filesystem behavior is the subject of these tests.

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\WpConfigPathWriteException;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Tests\Support\AssertsExceptions;

/** Verifies wp-config.php insertion, retargeting, removal, provenance, locking, and rollback invariants. */
#[CoversClass( WpConfigSecretsPathWriter::class )]
#[CoversClass( WpConfigPathWriteException::class )]
final class WpConfigSecretsPathWriterTest extends TestCase {
	use AssertsExceptions;

	private const STOP_MARKER  = "/* That's all, stop editing! Happy publishing. */\n";
	private const OWNED_MARKER = "/* RAN Booster encrypted secrets storage. */\n";

	private string $directory;
	private string $config_path;
	private string $sidecar_path;

	#[Before]
	protected function set_up_fixture(): void {
		$this->directory    = sys_get_temp_dir() . '/ran-booster-wp-config-' . bin2hex( random_bytes( 8 ) );
		$this->config_path  = $this->directory . '/wp-config.php';
		$this->sidecar_path = $this->directory . '/private/secrets.json';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->write_config( $this->valid_config() );
	}

	#[After]
	protected function tear_down_fixture(): void {
		$this->remove_tree( $this->directory );
	}

	public function test_it_adds_the_fixed_definition_invalidates_opcache_and_refuses_repeat_write(): void {
		$this->set_config_mode( 0640 );
		$lock_path = $this->config_path . '.ran-booster.lock';
		$writer    = new class( $lock_path ) extends WpConfigSecretsPathWriter {
			/** @var array<string, mixed> */
			public array $checks = array();
			/** @var list<string> */
			public array $invalidated = array();

			public function __construct( private readonly string $lock_path ) {}

			protected function before_final_config_check( string $config_path ): void {
				unset( $config_path );
				$this->checks['exists'] = is_file( $this->lock_path );
				$this->checks['owner']  = fileowner( $this->lock_path );
				$this->checks['perms']  = fileperms( $this->lock_path ) & 0777;
			}

			protected function invalidate_opcode_cache( string $config_path ): void {
				$this->invalidated[] = $config_path;
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );
		$expected = "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n"
			. self::owned_block( $this->sidecar_path )
			. self::STOP_MARKER;

		self::assertSame( 0640, fileperms( $this->config_path ) & 0777 );
		self::assertTrue( $writer->checks['exists'] ?? false );
		self::assertSame( fileowner( $this->config_path ), $writer->checks['owner'] ?? null );
		self::assertSame( 0600, $writer->checks['perms'] ?? null );
		self::assertFileDoesNotExist( $lock_path );
		self::assertSame( array( $this->config_path ), $writer->invalidated );
		self::assertSame( $expected, $this->read_config() );
		self::assertSame( array(), $this->temporary_files() );

		$this->assert_refused(
			'constant_exists',
			fn () => $writer->write( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( $expected, $this->read_config() );
		self::assertSame( array( $this->config_path ), $writer->invalidated );
	}

	public function test_acquire_verified_lock_retries_when_a_concurrent_writer_unlinks_the_lock(): void {
		$lock_path = $this->config_path . '.ran-booster.lock';
		$writer    = new class( $lock_path, self::unlink_path( ... ) ) extends WpConfigSecretsPathWriter {
			public int $acquire_attempts = 0;

			/** @param Closure(string): void $unlink */
			public function __construct(
				private readonly string $lock_path,
				private readonly Closure $unlink
			) {}

			protected function acquire_lock( mixed $lock ): bool {
				++$this->acquire_attempts;
				if ( 1 === $this->acquire_attempts && is_file( $this->lock_path ) ) {
					( $this->unlink )( $this->lock_path );
				}

				return parent::acquire_lock( $lock );
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );

		self::assertSame( 2, $writer->acquire_attempts );
		self::assertFileDoesNotExist( $lock_path );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_config() );
	}

	public function test_it_preserves_cr_lf_line_endings_and_round_trips_escaped_path(): void {
		$config  = str_replace( "\n", "\r\n", $this->valid_config() );
		$sidecar = $this->directory . "/private/agency's\\directory/secrets.json";
		$this->write_config( $config );
		$writer = new WpConfigSecretsPathWriter();

		$writer->write( $this->config_path, $sidecar );
		$written = $this->read_config();
		self::assertStringNotContainsString( "\n", str_replace( "\r\n", '', $written ) );
		self::assertStringContainsString( "agency\\'s\\\\directory' );\r\n", $written );
		self::assertNotEmpty( token_get_all( $written, TOKEN_PARSE ) );

		self::assertTrue( $writer->remove_owned_definition( $this->config_path, $sidecar ) );
		self::assertSame( $config, $this->read_config() );
	}

	public function test_it_preflights_removes_and_idempotently_skips_only_the_owned_definition(): void {
		$this->set_config_mode( 0640 );
		$original = $this->read_config();
		$owner    = fileowner( $this->config_path );
		$group    = filegroup( $this->config_path );
		$writer   = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		$written = $this->read_config();

		self::assertTrue( $writer->assert_owned_definition_removable( $this->config_path, $this->sidecar_path ) );
		self::assertTrue( $writer->has_owned_definition( $this->config_path, $this->sidecar_path ) );
		self::assertSame( $written, $this->read_config() );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );

		self::assertTrue( $writer->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		self::assertSame( $original, $this->read_config() );
		$this->assert_preserved_metadata( 0640, $owner, $group );

		self::assertFalse( $writer->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		self::assertSame( $original, $this->read_config() );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_it_atomically_retargets_only_the_owned_definition_and_preserves_metadata(): void {
		$replacement = $this->directory . '/private/previous/secrets.json';
		$this->set_config_mode( 0640 );
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		$owner = fileowner( $this->config_path );
		$group = filegroup( $this->config_path );

		self::assertTrue( $writer->retarget_owned_definition( $this->config_path, $this->sidecar_path, $replacement ) );
		$written = $this->read_config();

		self::assertStringNotContainsString( self::define_line( dirname( $this->sidecar_path ) ), $written );
		self::assertStringContainsString( dirname( $replacement ), $written );
		$this->assert_preserved_metadata( 0640, $owner, $group );
	}

	public function test_retarget_leaves_manual_definition_untouched(): void {
		$config = "<?php\n" . self::define_line( dirname( $this->sidecar_path ) ) . self::STOP_MARKER;
		$this->write_config( $config );

		self::assertFalse(
			( new WpConfigSecretsPathWriter() )->retarget_owned_definition(
				$this->config_path,
				$this->sidecar_path,
				$this->directory . '/private/previous/secrets.json'
			)
		);
		self::assertSame( $config, $this->read_config() );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
	}

	#[DataProvider( 'operator_provenance_cases' )]
	public function test_operator_provenance_requires_a_direct_matching_definition( string $source, string $expected ): void {
		$directory = dirname( $this->sidecar_path );
		$this->write_config( "<?php\n" . str_replace( '@directory', sprintf( "'%s'", addcslashes( $directory, "\\'" ) ), $source ) );
		self::assertSame( $expected, ( new WpConfigSecretsPathWriter() )->storage_path_provenance( $this->config_path, $directory ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function operator_provenance_cases(): iterable {
		$definition  = "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', @directory );";
		$debug_guard = "if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }";

		yield 'leading strict types' => array( 'declare( strict_types = 1 ); ' . $definition, 'manual' );
		yield 'strict types then import' => array( "declare(strict_types=1); require 'extra.php'; " . $definition, 'unknown' );
		yield 'normal configuration' => array( "define( 'WP_DEBUG', false ); \$table_prefix = 'wp_'; " . $definition, 'manual' );
		yield 'stock wp-config debug guard' => array( $debug_guard . $definition, 'manual' );
		yield 'double-quoted debug guard' => array( str_replace( "'WP_DEBUG'", '"WP_DEBUG"', $debug_guard ) . $definition, 'manual' );
		yield 'custom debug guard' => array( str_replace( 'false );', 'false ); require "extra.php";', $debug_guard ) . $definition, 'unknown' );
		yield 'direct const' => array( 'const RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = @directory;', 'manual' );
		yield 'unrelated later import' => array( $definition . " require 'extra.php';", 'manual' );
		yield 'imported only' => array( "require 'extra.php';", 'unknown' );
		yield 'import before matching literal' => array( "require 'extra.php'; " . $definition, 'unknown' );
		yield 'computed configuration' => array( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', getenv( 'STORAGE_DIR' ) );", 'unknown' );
		yield 'conditional literal' => array( 'if ( false ) { ' . $definition . ' }', 'unknown' );
		yield 'reachable literal differs' => array( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/different' );", 'unknown' );
		yield 'operator comment mentioning storage' => array( "// The deployment team maintains the RAN Booster encrypted secrets storage directory.\n", 'unknown' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_storage_marker_read_requires_a_verifiable_inode(): void {
		require __DIR__ . '/ZeroInodeStatFunctions.php';
		$this->assert_refused(
			'config_file_invalid',
			fn () => ( new WpConfigSecretsPathWriter() )->storage_path_provenance( $this->config_path, dirname( $this->sidecar_path ) )
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_deploy_owned_read_access_does_not_grant_write_or_removal_authority(): void {
		require __DIR__ . '/fixtures/shared-host-functions.php';
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		self::assertTrue( $writer->has_owned_definition( $this->config_path, $this->sidecar_path ) );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path'     => $this->config_path,
			'uid'      => posix_geteuid() + 10000,
			'gid'      => posix_getegid(),
			'writable' => true,
		);

		self::assertSame( 'automatic', $writer->storage_path_provenance( $this->config_path, dirname( $this->sidecar_path ) ) );
		$this->assert_refused( 'config_owner_invalid', fn () => $writer->write( $this->config_path, $this->sidecar_path ) );
		$this->assert_refused( 'config_owner_invalid', fn () => $writer->assert_owned_definition_removable( $this->config_path, $this->sidecar_path ) );
		$this->assert_refused( 'config_owner_invalid', fn () => $writer->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		$this->assert_refused( 'config_owner_invalid', fn () => $writer->retarget_owned_definition( $this->config_path, $this->sidecar_path, $this->directory . '/other/secrets.json' ) );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_removal_leaves_amanual_matching_definition_untouched(): void {
		$config = "<?php\n" . self::define_line( dirname( $this->sidecar_path ) ) . self::STOP_MARKER;
		$this->write_config( $config );
		$this->set_config_mode( 0400 );

		self::assertFalse( ( new WpConfigSecretsPathWriter() )->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		self::assertSame( $config, $this->read_config() );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
	}

	public function test_removal_leaves_amismatched_owned_definition_untouched(): void {
		$config = "<?php\n" . self::OWNED_MARKER . self::define_line( '/manually/changed' ) . "\n" . self::STOP_MARKER;
		$this->write_config( $config );

		self::assertFalse( ( new WpConfigSecretsPathWriter() )->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		self::assertSame( $config, $this->read_config() );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
	}

	public function test_removal_refuses_duplicate_matching_owned_definitions(): void {
		$block  = self::owned_block( $this->sidecar_path );
		$config = "<?php\n" . $block . $block . self::STOP_MARKER;
		$this->write_config( $config );

		$this->assert_refused(
			'owned_definition_ambiguous',
			fn () => ( new WpConfigSecretsPathWriter() )->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( $config, $this->read_config() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function unsafe_path_provider(): iterable {
		yield 'relative config' => array( 'wp-config.php', '/private/secrets.json' );
		yield 'relative sidecar' => array( '/tmp/wp-config.php', 'private/secrets.json' );
		yield 'parent segment' => array( '/tmp/wp-config.php', '/private/../secrets.json' );
		yield 'current segment' => array( '/tmp/wp-config.php', '/private/./secrets.json' );
		yield 'duplicate separator' => array( '/tmp/wp-config.php', '/private//secrets.json' );
		yield 'line break' => array( '/tmp/wp-config.php', "/private/secrets\n.json" );
		yield 'directory value' => array( '/tmp/wp-config.php', '/private/' );
	}

	#[DataProvider( 'unsafe_path_provider' )]
	public function test_it_refuses_unsafe_paths( string $config_path, string $sidecar_path ): void {
		$expected = '/tmp/wp-config.php' === $config_path ? 'sidecar_path_invalid' : 'config_path_invalid';
		$this->assert_refused(
			$expected,
			static fn () => ( new WpConfigSecretsPathWriter() )->write( $config_path, $sidecar_path )
		);
	}

	/** @return iterable<string, array{string, string}> */
	public static function invalid_config_provider(): iterable {
		yield 'missing marker' => array( "<?php\n\ndefine( 'DB_NAME', 'example' );\n", 'marker_invalid' );
		yield 'duplicate marker' => array( "<?php\n" . self::STOP_MARKER . self::STOP_MARKER, 'marker_invalid' );
		yield 'bad PHP' => array( "<?php\nif (\n" . self::STOP_MARKER, 'config_parse_failed' );
		yield 'mixed line endings' => array(
			"<?php\r\ndefine( 'DB_NAME', 'example' );\n/* That's all, stop editing! Happy publishing. */\r\n",
			'line_endings_unsupported',
		);

		$constant_cases = array(
			'existing single quoted define'               => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );",
			'existing double quoted define'               => 'define("RAN_BOOSTER_ENCRYPTED_SECRETS_DIR", "/old/path");',
			'existing const declaration'                  => "const RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';",
			'existing fully qualified define'             => "\\define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );",
			'existing uppercase fully qualified define'   => "\\DEFINE( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );",
			'existing define with intervening comments'   => "define /* note */ ( /** doc */ 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );",
			'existing fully qualified define with intervening comments' => "\\define /* note */ ( /* inner */ 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );",
			'existing const with intervening comment'     => "const /* note */ RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';",
			'existing const with intervening doc comment' => "const /** doc */ RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';",
			'existing multi-constant declaration'         => "const RAN_BOOSTER_OTHER = 1, RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';",
			'existing multi-constant declaration with nested array and comment' => "const RAN_BOOSTER_OTHER = array( 1, 2 ), /* note */ RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';",
			'existing namespace-relative define'          => "namespace\\define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );",
		);
		foreach ( $constant_cases as $label => $declaration ) {
			yield $label => array( "<?php\n" . $declaration . "\n" . self::STOP_MARKER, 'constant_exists' );
		}
	}

	#[DataProvider( 'invalid_config_provider' )]
	public function test_it_refuses_ambiguous_malformed_or_previously_configured_files( string $config, string $reason ): void {
		$this->write_config( $config );
		$original = $this->read_config();
		$this->assert_refused(
			$reason,
			fn () => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( $original, $this->read_config() );
	}

	public function test_it_refuses_asymlinked_config(): void {
		$target = $this->directory . '/actual-config.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move the actual fixture inode to exercise replacement/symlink race handling.
		self::assertTrue( rename( $this->config_path, $target ) );
		self::assertTrue( symlink( $target, $this->config_path ) );
		$this->assert_refused(
			'config_file_invalid',
			fn () => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_refuses_amultiply_linked_config(): void {
		self::assertTrue( link( $this->config_path, $this->directory . '/config-copy.php' ) );
		$this->assert_refused(
			'config_file_invalid',
			fn () => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_refuses_agroup_writable_config(): void {
		$this->set_config_mode( 0660 );
		$this->assert_refused(
			'config_permissions_unsafe',
			fn () => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_refuses_an_oversized_config(): void {
		$this->write_config( "<?php\n/* " . str_repeat( 'x', 1048576 ) . " */\n" . self::STOP_MARKER );
		$this->assert_refused(
			'config_size_unsupported',
			fn () => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_detects_aconcurrent_config_change_before_replacement(): void {
		$original = $this->read_config();
		$writer   = self::concurrent_edit_writer();
		$this->assert_refused( 'config_changed', fn () => $writer->write( $this->config_path, $this->sidecar_path ) );
		$written = $this->read_config();
		self::assertNotSame( $original, $written );
		self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $written );
	}

	public function test_removal_detects_aconcurrent_config_change_before_replacement(): void {
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );
		$writer = self::concurrent_edit_writer();
		$this->assert_refused(
			'config_changed',
			fn () => $writer->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		$written = $this->read_config();
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $written );
		self::assertStringContainsString( '// concurrent edit', $written );
		self::assertSame( array(), $this->temporary_files() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function failure_writer_provider(): iterable {
		yield 'lock' => array( 'lock_failed', 'acquire_lock' );
		yield 'temporary creation' => array( 'temporary_create_failed', 'create_temporary' );
		yield 'write' => array( 'temporary_write_failed', 'write_handle' );
		yield 'flush' => array( 'temporary_flush_failed', 'flush_handle' );
		yield 'fsync' => array( 'temporary_sync_failed', 'sync_first' );
		yield 'fsync after permissions' => array( 'temporary_permissions_failed', 'sync_second' );
		yield 'temporary read-back' => array( 'temporary_readback_failed', 'read_back' );
		yield 'atomic rename' => array( 'replace_failed', 'replace_path' );
		yield 'post-replacement read-back' => array( 'replacement_readback_failed', 'read_installed' );
	}

	#[DataProvider( 'failure_writer_provider' )]
	public function test_failure_seams_leave_bytes_unchanged_and_no_temporary_file_on_write_and_removal(
		string $reason,
		string $fail_seam
	): void {
		$original = $this->read_config();
		$this->assert_refused(
			$reason,
			fn () => self::failure_writer( $fail_seam )->write( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( $original, $this->read_config() );
		self::assertSame( array(), $this->temporary_files() );

		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );
		$with_owned = $this->read_config();
		$this->assert_refused(
			$reason,
			fn () => self::failure_writer( $fail_seam )->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( $with_owned, $this->read_config() );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_retarget_uses_token_offsets_and_preserves_identical_substrings_in_literals(): void {
		$replacement = $this->directory . '/private/retargeted/secrets.json';
		$owned_block = self::owned_block( $this->sidecar_path );
		$literal     = "\$ran_booster_doc = <<<'TXT'\n" . $owned_block . "TXT;\n\n";
		$prefix      = "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n" . $literal;
		$this->write_config( $prefix . $owned_block . self::STOP_MARKER );

		self::assertTrue(
			( new WpConfigSecretsPathWriter() )->retarget_owned_definition( $this->config_path, $this->sidecar_path, $replacement )
		);
		self::assertSame(
			$prefix . self::owned_block( $replacement ) . self::STOP_MARKER,
			$this->read_config()
		);
	}

	public function test_failed_readback_attempts_rollback_only_once(): void {
		$writer = new class() extends WpConfigSecretsPathWriter {
			public int $temporary_creations = 0;
			public int $replace_calls       = 0;

			protected function create_temporary( string $directory ): array {
				++$this->temporary_creations;

				return parent::create_temporary( $directory );
			}

			protected function replace_path( string $source, string $destination ): bool {
				++$this->replace_calls;
				if ( 1 === $this->replace_calls ) {
					return parent::replace_path( $source, $destination );
				}

				// Fail the rollback rename so the replaced inode stays in place; a duplicate rollback would stage a third temp file.
				return false;
			}

			protected function read_installed( string $path ): array {
				$snapshot              = parent::read_installed( $path );
				$snapshot['contents'] .= '// mismatch';

				return $snapshot;
			}
		};

		$this->assert_refused(
			'replacement_readback_failed',
			fn () => $writer->write( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( 2, $writer->temporary_creations );
		self::assertSame( 2, $writer->replace_calls );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_member_and_function_named_define_are_not_treated_as_existing_constants(): void {
		$config = "<?php\n\n"
			. "if ( false ) {\n"
			. "\t\$helper->define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/ignored' );\n"
			. "\t\$helper?->define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/ignored' );\n"
			. "\tHelper::define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/ignored' );\n"
			. "\tclass RanBoosterFixtureDefineHolder { public function define( string \$name ): void {} }\n"
			. "}\n\n"
			. self::STOP_MARKER;
		$this->write_config( $config );

		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );
		self::assertStringContainsString( self::define_line( dirname( $this->sidecar_path ) ), $this->read_config() );
	}

	public function test_partial_temporary_writes_complete_and_preserve_metadata(): void {
		$this->set_config_mode( 0640 );
		$owner  = fileowner( $this->config_path );
		$group  = filegroup( $this->config_path );
		$writer = new class() extends WpConfigSecretsPathWriter {
			protected function write_handle( mixed $handle, #[\SensitiveParameter] string $contents ): int|false {
				return parent::write_handle( $handle, substr( $contents, 0, 7 ) );
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );

		$this->assert_preserved_metadata( 0640, $owner, $group );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_config() );
	}

	private static function define_line( string $directory ): string {
		return "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . $directory . "' );\n";
	}

	private static function owned_block( string $sidecar_path ): string {
		return self::OWNED_MARKER . self::define_line( dirname( $sidecar_path ) ) . "\n";
	}

	private static function concurrent_edit_writer(): WpConfigSecretsPathWriter {
		return new class( self::write_bytes( ... ) ) extends WpConfigSecretsPathWriter {
			/** @param Closure(string, string, int): void $write_bytes */
			public function __construct( private readonly Closure $write_bytes ) {}

			protected function before_final_config_check( string $config_path ): void {
				( $this->write_bytes )( $config_path, "\n// concurrent edit\n", FILE_APPEND );
			}
		};
	}

	private static function failure_writer( string $fail_seam ): WpConfigSecretsPathWriter {
		return new class( $fail_seam ) extends WpConfigSecretsPathWriter {
			private int $sync_calls      = 0;
			private int $installed_reads = 0;

			public function __construct( private readonly string $fail_seam ) {}

			protected function acquire_lock( mixed $lock ): bool {
				return 'acquire_lock' === $this->fail_seam ? false : parent::acquire_lock( $lock );
			}

			protected function create_temporary( string $directory ): array {
				if ( 'create_temporary' === $this->fail_seam ) {
					throw new WpConfigPathWriteException( 'temporary_create_failed', 'Test temporary creation failure.' );
				}

				return parent::create_temporary( $directory );
			}

			protected function write_handle( mixed $handle, #[\SensitiveParameter] string $contents ): int|false {
				return 'write_handle' === $this->fail_seam ? false : parent::write_handle( $handle, $contents );
			}

			protected function flush_handle( mixed $handle ): bool {
				return 'flush_handle' === $this->fail_seam ? false : parent::flush_handle( $handle );
			}

			protected function sync_handle( mixed $handle ): bool {
				++$this->sync_calls;
				if ( 'sync_first' === $this->fail_seam || ( 'sync_second' === $this->fail_seam && 1 !== $this->sync_calls ) ) {
					return false;
				}

				return parent::sync_handle( $handle );
			}

			protected function read_back( string $path ): string|false {
				return 'read_back' === $this->fail_seam ? false : parent::read_back( $path );
			}

			protected function replace_path( string $source, string $destination ): bool {
				return 'replace_path' === $this->fail_seam ? false : parent::replace_path( $source, $destination );
			}

			protected function read_installed( string $path ): array {
				$snapshot = parent::read_installed( $path );
				if ( 'read_installed' === $this->fail_seam && 0 === $this->installed_reads++ ) {
					$snapshot['contents'] .= '// mismatch';
				}

				return $snapshot;
			}
		};
	}

	private function valid_config(): string {
		return "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n" . self::STOP_MARKER;
	}

	private function read_config(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes without WordPress filesystem indirection.
		$contents = file_get_contents( $this->config_path );
		self::assertIsString( $contents );

		return $contents;
	}

	private function set_config_mode( int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, $mode ) );
	}

	private function write_config( string $contents ): void {
		self::write_bytes( $this->config_path, $contents );
		$this->set_config_mode( 0600 );
	}

	private static function write_bytes( string $path, string $contents, int $flags = 0 ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, $contents, $flags ) );
	}

	private static function unlink_path( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path );
	}

	private function assert_preserved_metadata( int $mode, int|false $owner, int|false $group ): void {
		self::assertSame( $mode, fileperms( $this->config_path ) & 0777 );
		self::assertSame( $owner, fileowner( $this->config_path ) );
		self::assertSame( $group, filegroup( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	/** @param callable(): mixed $operation */
	private function assert_refused( string $reason, callable $operation ): void {
		$exception = self::assert_throws(
			WpConfigPathWriteException::class,
			$operation,
			'Expected the automatic configuration edit to be refused.'
		);
		self::assertSame( $reason, $exception->reason() );
		self::assertDoesNotMatchRegularExpression( '#/[A-Za-z0-9_.-]+/#', $exception->getMessage() );
	}

	/** @return list<string> */
	private function temporary_files(): array {
		$files   = array();
		$entries = scandir( $this->directory );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( str_starts_with( $entry, '.ran-booster-wp-config-' ) ) {
				$files[] = $entry;
			}
		}

		return $files;
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			self::unlink_path( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$this->remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $path );
	}
}
