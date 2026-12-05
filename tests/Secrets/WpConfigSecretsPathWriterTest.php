<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Native local filesystem behavior is the subject of these tests.

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\WpConfigPathWriteException;
use RAN\Secrets\WpConfigSecretsPathWriter;

#[CoversClass( WpConfigSecretsPathWriter::class )]
#[CoversClass( WpConfigPathWriteException::class )]
final class WpConfigSecretsPathWriterTest extends TestCase {

	private string $directory;
	private string $config_path;
	private string $sidecar_path;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->directory    = sys_get_temp_dir() . '/ran-booster-wp-config-' . bin2hex( random_bytes( 8 ) );
		$this->config_path  = $this->directory . '/wp-config.php';
		$this->sidecar_path = $this->directory . '/private/secrets.json';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->write_config( $this->valid_config() );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->remove_tree( $this->directory );
	}

	public function test_it_adds_the_fixed_definition_and_requires_asecond_request_verification(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0640 ) );
		$lock_path = $this->config_path . '.ran-booster.lock';
		$writer    = new class( $lock_path ) extends WpConfigSecretsPathWriter {
			/** @var array<string, mixed> */
			public array $checks = array();

			public function __construct( private readonly string $lock_path ) {}

			protected function before_final_config_check( string $config_path ): void {
				unset( $config_path );
				$this->checks['exists'] = is_file( $this->lock_path );
				$this->checks['owner']  = fileowner( $this->lock_path );
				$this->checks['perms']  = fileperms( $this->lock_path ) & 0777;
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );

		self::assertSame( 0640, fileperms( $this->config_path ) & 0777 );
		self::assertTrue( $writer->checks['exists'] ?? false );
		self::assertSame( fileowner( $this->config_path ), $writer->checks['owner'] ?? null );
		self::assertSame( 0600, $writer->checks['perms'] ?? null );
		self::assertFileDoesNotExist( $lock_path );
		self::assertSame(
			"<?php\n\ndefine( 'DB_NAME', 'example' );\n\n"
			. "/* RAN Booster encrypted secrets storage. */\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->sidecar_path ) . "' );\n\n"
			. "/* That's all, stop editing! Happy publishing. */\n",
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			file_get_contents( $this->config_path )
		);
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_acquire_verified_lock_retries_when_a_concurrent_writer_unlinks_the_lock(): void {
		$lock_path = $this->config_path . '.ran-booster.lock';
		$writer    = new class( $lock_path ) extends WpConfigSecretsPathWriter {
			public int $acquire_attempts = 0;

			public function __construct( private readonly string $lock_path ) {}

			protected function acquire_lock( mixed $lock ): bool {
				++$this->acquire_attempts;
				if ( 1 === $this->acquire_attempts && is_file( $this->lock_path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate a concurrent holder unlinking the lock file before flock() completes.
					unlink( $this->lock_path );
				}

				return parent::acquire_lock( $lock );
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );

		self::assertSame( 2, $writer->acquire_attempts );
		self::assertFileDoesNotExist( $lock_path );
		self::assertStringContainsString(
			'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes after retry.
			(string) file_get_contents( $this->config_path )
		);
	}

	public function test_it_preserves_cr_lf_line_endings_and_safely_encodes_the_path(): void {
		$config  = str_replace( "\n", "\r\n", $this->valid_config() );
		$sidecar = $this->directory . "/private/agency's\\directory/secrets.json";
		$this->write_config( $config );

		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $sidecar );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$written = file_get_contents( $this->config_path );
		self::assertIsString( $written );
		self::assertStringNotContainsString( "\n", str_replace( "\r\n", '', $written ) );
		self::assertStringContainsString( "agency\\'s\\\\directory' );\r\n", $written );
		self::assertNotEmpty( token_get_all( $written, TOKEN_PARSE ) );
	}

	public function test_arepeated_write_refuses_the_existing_constant_without_changing_bytes(): void {
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$written = file_get_contents( $this->config_path );

		$this->assert_refused(
			'constant_exists',
			fn() => $writer->write( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $written, file_get_contents( $this->config_path ) );
	}

	public function test_successful_write_invalidates_the_wp_config_opcode_cache(): void {
		$writer = new class() extends WpConfigSecretsPathWriter {
			/** @var list<string> */
			public array $invalidated = array();

			protected function invalidate_opcode_cache( string $config_path ): void {
				$this->invalidated[] = $config_path;
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );

		self::assertSame( array( $this->config_path ), $writer->invalidated );
	}

	public function test_it_removes_only_the_owned_definition_and_preserves_surrounding_bytes_and_metadata(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0640 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$owner    = fileowner( $this->config_path );
		$group    = filegroup( $this->config_path );
		$writer   = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );

		self::assertTrue( $writer->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $original, file_get_contents( $this->config_path ) );
		self::assertSame( 0640, fileperms( $this->config_path ) & 0777 );
		self::assertSame( $owner, fileowner( $this->config_path ) );
		self::assertSame( $group, filegroup( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_it_atomically_retargets_only_the_owned_definition_and_preserves_metadata(): void {
		$replacement = $this->directory . '/private/previous/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0640 ) );
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		$owner = fileowner( $this->config_path );
		$group = filegroup( $this->config_path );

		$result = $writer->retarget_owned_definition( $this->config_path, $this->sidecar_path, $replacement );
		self::assertTrue( $result );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$written = (string) file_get_contents( $this->config_path );

		self::assertStringNotContainsString(
			"define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->sidecar_path ) . "' );",
			$written
		);
		self::assertStringContainsString( dirname( $replacement ), $written );
		self::assertSame( 0640, fileperms( $this->config_path ) & 0777 );
		self::assertSame( $owner, fileowner( $this->config_path ) );
		self::assertSame( $group, filegroup( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_retarget_leaves_manual_definition_untouched(): void {
		$config = "<?php\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '" . $this->sidecar_path . "' );\n"
			. "/* That's all, stop editing! Happy publishing. */\n";
		$this->write_config( $config );

		self::assertFalse(
			( new WpConfigSecretsPathWriter() )->retarget_owned_definition(
				$this->config_path,
				$this->sidecar_path,
				$this->directory . '/private/previous/secrets.json'
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
	}

	public function test_removal_preserves_cr_lf_line_endings_and_matches_the_decoded_active_path(): void {
		$config  = str_replace( "\n", "\r\n", $this->valid_config() );
		$sidecar = $this->directory . "/private/agency's\\secrets.json";
		$this->write_config( $config );
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $sidecar );

		self::assertTrue( $writer->remove_owned_definition( $this->config_path, $sidecar ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
	}

	public function test_removal_is_idempotent(): void {
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		self::assertTrue( $writer->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$removed = file_get_contents( $this->config_path );

		self::assertFalse( $writer->remove_owned_definition( $this->config_path, $this->sidecar_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $removed, file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_removal_preflight_proves_the_exact_definition_without_changing_bytes(): void {
		$writer = new WpConfigSecretsPathWriter();
		$writer->write( $this->config_path, $this->sidecar_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$written = file_get_contents( $this->config_path );

		self::assertTrue(
			$writer->assert_owned_definition_removable( $this->config_path, $this->sidecar_path )
		);
		self::assertTrue( $writer->has_owned_definition( $this->config_path, $this->sidecar_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $written, file_get_contents( $this->config_path ) );
	}

	#[DataProvider( 'operator_provenance_cases' )]
	public function test_operator_provenance_requires_a_direct_matching_definition( string $source, string $expected ): void {
		$directory = dirname( $this->sidecar_path );
		$this->write_config( "<?php\n" . str_replace( '@directory', sprintf( "'%s'", addcslashes( $directory, "\\'" ) ), $source ) );
		self::assertSame( $expected, ( new WpConfigSecretsPathWriter() )->storage_path_provenance( $this->config_path, $directory ) );
	}

	/** @return iterable<string, array{string,string}> */
	public static function operator_provenance_cases(): iterable {
		$definition = "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', @directory );";
		yield 'leading strict types' => array( 'declare( strict_types = 1 ); ' . $definition, 'manual' );
		yield 'strict types then import' => array( "declare(strict_types=1); require 'extra.php'; " . $definition, 'unknown' );
		yield 'normal configuration' => array( "define( 'WP_DEBUG', false ); \$table_prefix = 'wp_'; " . $definition, 'manual' );
		$debug_guard = "if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', false ); }";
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
	}


	public function test_operator_comment_mentioning_storage_is_not_a_booster_marker(): void {
		$this->write_config( "<?php\n// The deployment team maintains the RAN Booster encrypted secrets storage directory.\n" );
		self::assertSame( 'unknown', ( new WpConfigSecretsPathWriter() )->storage_path_provenance( $this->config_path, dirname( $this->sidecar_path ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_storage_marker_read_requires_a_verifiable_inode(): void {
		require __DIR__ . '/ZeroInodeStatFunctions.php';
		$this->assert_refused( 'config_file_invalid', fn () => ( new WpConfigSecretsPathWriter() )->storage_path_provenance( $this->config_path, dirname( $this->sidecar_path ) ) );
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
		$config = "<?php\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '" . $this->sidecar_path . "' );\n"
			. "/* That's all, stop editing! Happy publishing. */\n";
		$this->write_config( $config );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0400 ) );

		self::assertFalse(
			( new WpConfigSecretsPathWriter() )->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
	}

	public function test_removal_leaves_amismatched_owned_definition_untouched(): void {
		$config = "<?php\n"
			. "/* RAN Booster encrypted secrets storage. */\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '/manually/changed/secrets.json' );\n\n"
			. "/* That's all, stop editing! Happy publishing. */\n";
		$this->write_config( $config );

		self::assertFalse(
			( new WpConfigSecretsPathWriter() )->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
		self::assertFileDoesNotExist( $this->config_path . '.ran-booster.lock' );
	}

	public function test_removal_refuses_duplicate_matching_owned_definitions(): void {
		$block  = "/* RAN Booster encrypted secrets storage. */\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->sidecar_path ) . "' );\n\n";
		$config = "<?php\n" . $block . $block . "/* That's all, stop editing! Happy publishing. */\n";
		$this->write_config( $config );

		$this->assert_refused(
			'owned_definition_ambiguous',
			fn() => ( new WpConfigSecretsPathWriter() )->remove_owned_definition(
				$this->config_path,
				$this->sidecar_path
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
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
			static fn() => ( new WpConfigSecretsPathWriter() )->write( $config_path, $sidecar_path )
		);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function invalid_config_provider(): iterable {
		yield 'missing marker' => array( "<?php\n\ndefine( 'DB_NAME', 'example' );\n", 'marker_invalid' );
		yield 'duplicate marker' => array(
			"<?php\n/* That's all, stop editing! Happy publishing. */\n/* That's all, stop editing! Happy publishing. */\n",
			'marker_invalid',
		);
		yield 'bad PHP' => array( "<?php\nif (\n/* That's all, stop editing! Happy publishing. */\n", 'config_parse_failed' );
		yield 'existing single quoted define' => array(
			"<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '/old/path' );\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing double quoted define' => array(
			"<?php\ndefine(\"RAN_BOOSTER_ENCRYPTED_SECRETS_FILE\", \"/old/path\");\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing const declaration' => array(
			"<?php\nconst RAN_BOOSTER_ENCRYPTED_SECRETS_FILE = '/old/path';\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing fully qualified define' => array(
			"<?php\n\\define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing uppercase fully qualified define' => array(
			"<?php\n\\DEFINE( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '/old/path' );\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing define with intervening comments' => array(
			"<?php\ndefine /* note */ ( /** doc */ 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing fully qualified define with intervening comments' => array(
			"<?php\n\\define /* note */ ( /* inner */ 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '/old/path' );\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing const with intervening comment' => array(
			"<?php\nconst /* note */ RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing const with intervening doc comment' => array(
			"<?php\nconst /** doc */ RAN_BOOSTER_ENCRYPTED_SECRETS_FILE = '/old/path';\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing multi-constant declaration' => array(
			"<?php\nconst RAN_BOOSTER_OTHER = 1, RAN_BOOSTER_ENCRYPTED_SECRETS_DIR = '/old/path';\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing multi-constant declaration with nested array and comment' => array(
			"<?php\nconst RAN_BOOSTER_OTHER = array( 1, 2 ), /* note */ RAN_BOOSTER_ENCRYPTED_SECRETS_FILE = '/old/path';\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'existing namespace-relative define' => array(
			"<?php\nnamespace\\define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/old/path' );\n/* That's all, stop editing! Happy publishing. */\n",
			'constant_exists',
		);
		yield 'mixed line endings' => array(
			"<?php\r\ndefine( 'DB_NAME', 'example' );\n/* That's all, stop editing! Happy publishing. */\r\n",
			'line_endings_unsupported',
		);
	}

	#[DataProvider( 'invalid_config_provider' )]
	public function test_it_refuses_ambiguous_malformed_or_previously_configured_files( string $config, string $reason ): void {
		$this->write_config( $config );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$this->assert_refused(
			$reason,
			fn() => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $original, file_get_contents( $this->config_path ) );
	}

	public function test_it_refuses_asymlinked_config(): void {
		$target = $this->directory . '/actual-config.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move the actual fixture inode to exercise replacement/symlink race handling.
		self::assertTrue( rename( $this->config_path, $target ) );
		self::assertTrue( symlink( $target, $this->config_path ) );
		$this->assert_refused(
			'config_file_invalid',
			fn() => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_refuses_amultiply_linked_config(): void {
		$link = $this->directory . '/config-copy.php';
		self::assertTrue( link( $this->config_path, $link ) );
		$this->assert_refused(
			'config_file_invalid',
			fn() => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_refuses_agroup_writable_config(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0660 ) );
		$this->assert_refused(
			'config_permissions_unsafe',
			fn() => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_refuses_an_oversized_config(): void {
		$this->write_config(
			"<?php\n/* " . str_repeat( 'x', 1048576 ) . " */\n/* That's all, stop editing! Happy publishing. */\n"
		);
		$this->assert_refused(
			'config_size_unsupported',
			fn() => ( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path )
		);
	}

	public function test_it_detects_aconcurrent_config_change_before_replacement(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$writer   = new class() extends WpConfigSecretsPathWriter {
			protected function before_final_config_check( string $config_path ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
				file_put_contents( $config_path, "\n// concurrent edit\n", FILE_APPEND );
			}
		};
		$this->assert_refused(
			'config_changed',
			fn() => $writer->write( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertNotSame( $original, file_get_contents( $this->config_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$written = file_get_contents( $this->config_path );
		self::assertIsString( $written );
		self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $written );
	}

	public function test_removal_detects_aconcurrent_config_change_before_replacement(): void {
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );
		$writer = new class() extends WpConfigSecretsPathWriter {
			protected function before_final_config_check( string $config_path ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
				file_put_contents( $config_path, "\n// concurrent edit\n", FILE_APPEND );
			}
		};
		$this->assert_refused(
			'config_changed',
			fn() => $writer->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		self::assertStringContainsString(
			'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			(string) file_get_contents( $this->config_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertStringContainsString( '// concurrent edit', (string) file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	/**
	 * @return iterable<string, array{string, callable(): WpConfigSecretsPathWriter}>
	 */
	public static function failure_writer_provider(): iterable {
		yield 'lock' => array(
			'lock_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of acquire_lock retains the production method contract; these inputs do not affect this controlled result.
				protected function acquire_lock( mixed $lock ): bool {
					return false;
				}
			},
		);
		yield 'temporary creation' => array(
			'temporary_create_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of create_temporary retains the production method contract; these inputs do not affect this controlled result.
				protected function create_temporary( string $directory ): array {
					throw new WpConfigPathWriteException( 'temporary_create_failed', 'Test temporary creation failure.' );
				}
			},
		);
		yield 'write' => array(
			'temporary_write_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of write_handle retains the production method contract; these inputs do not affect this controlled result.
				protected function write_handle( mixed $handle, string $contents ): int|false {
					return false;
				}
			},
		);
		yield 'flush' => array(
			'temporary_flush_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of flush_handle retains the production method contract; these inputs do not affect this controlled result.
				protected function flush_handle( mixed $handle ): bool {
					return false;
				}
			},
		);
		yield 'fsync' => array(
			'temporary_sync_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				/** @phpstan-pure This failure double performs no filesystem operation. */
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of sync_handle retains the production method contract; these inputs do not affect this controlled result.
				protected function sync_handle( mixed $handle ): bool {
					return false;
				}
			},
		);
		yield 'fsync after permissions' => array(
			'temporary_permissions_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				private int $sync_calls = 0;

				protected function sync_handle( mixed $handle ): bool {
					++$this->sync_calls;

					return 1 === $this->sync_calls && parent::sync_handle( $handle );
				}
			},
		);
		yield 'temporary read-back' => array(
			'temporary_readback_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of read_back retains the production method contract; these inputs do not affect this controlled result.
				protected function read_back( string $path ): string|false {
					return false;
				}
			},
		);
		yield 'atomic rename' => array(
			'replace_failed',
			static fn(): WpConfigSecretsPathWriter => new class() extends WpConfigSecretsPathWriter {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of replace_path retains the production method contract; these inputs do not affect this controlled result.
				protected function replace_path( string $source, string $destination ): bool {
					return false;
				}
			},
		);
	}

	#[DataProvider( 'failure_writer_provider' )]
	public function test_failure_seams_leave_the_original_bytes_and_no_temporary_file(
		string $reason,
		callable $writer_factory
	): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$writer   = $writer_factory();
		$this->assert_refused(
			$reason,
			fn() => $writer->write( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $original, file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	#[DataProvider( 'failure_writer_provider' )]
	public function test_removal_failure_seams_leave_the_owned_definition_and_no_temporary_file(
		string $reason,
		callable $writer_factory
	): void {
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$writer   = $writer_factory();
		$this->assert_refused(
			$reason,
			fn() => $writer->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $original, file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_afailed_post_replacement_readback_restores_the_original_bytes(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$writer   = new class() extends WpConfigSecretsPathWriter {
			private int $installed_reads = 0;

			protected function read_installed( string $path ): array {
				$snapshot = parent::read_installed( $path );
				if ( 0 === $this->installed_reads++ ) {
					$snapshot['contents'] .= '// mismatch';
				}

				return $snapshot;
			}
		};
		$this->assert_refused(
			'replacement_readback_failed',
			fn() => $writer->write( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $original, file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_afailed_removal_post_replacement_readback_restores_the_owned_definition(): void {
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$original = file_get_contents( $this->config_path );
		$writer   = new class() extends WpConfigSecretsPathWriter {
			private int $installed_reads = 0;

			protected function read_installed( string $path ): array {
				$snapshot = parent::read_installed( $path );
				if ( 0 === $this->installed_reads++ ) {
					$snapshot['contents'] .= '// mismatch';
				}

				return $snapshot;
			}
		};
		$this->assert_refused(
			'replacement_readback_failed',
			fn() => $writer->remove_owned_definition( $this->config_path, $this->sidecar_path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( $original, file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_retarget_uses_token_offsets_and_preserves_identical_substrings_in_literals(): void {
		$replacement = $this->directory . '/private/retargeted/secrets.json';
		$owned_block = "/* RAN Booster encrypted secrets storage. */\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->sidecar_path ) . "' );\n\n";
		$literal     = "\$ran_booster_doc = <<<'TXT'\n" . $owned_block . "TXT;\n\n";
		$config      = "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n"
			. $literal
			. $owned_block
			. "/* That's all, stop editing! Happy publishing. */\n";
		$this->write_config( $config );

		$writer = new WpConfigSecretsPathWriter();
		self::assertTrue( $writer->retarget_owned_definition( $this->config_path, $this->sidecar_path, $replacement ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes to verify token-offset splicing left the literal untouched.
		$written        = (string) file_get_contents( $this->config_path );
		$expected_block = "/* RAN Booster encrypted secrets storage. */\n"
			. "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $replacement ) . "' );\n\n";
		self::assertSame(
			"<?php\n\ndefine( 'DB_NAME', 'example' );\n\n"
			. $literal
			. $expected_block
			. "/* That's all, stop editing! Happy publishing. */\n",
			$written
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
			fn() => $writer->write( $this->config_path, $this->sidecar_path )
		);
		self::assertSame( 2, $writer->temporary_creations );
		self::assertSame( 2, $writer->replace_calls );
		self::assertSame( array(), $this->temporary_files() );
	}

	public function test_member_and_function_named_define_are_not_treated_as_existing_constants(): void {
		$config = "<?php\n\n"
			. "if ( false ) {\n"
			. "\t\$helper->define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/ignored' );\n"
			. "\t\$helper?->define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '/ignored' );\n"
			. "\tHelper::define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/ignored' );\n"
			. "\tclass RanBoosterFixtureDefineHolder { public function define( string \$name ): void {} }\n"
			. "}\n\n"
			. "/* That's all, stop editing! Happy publishing. */\n";
		$this->write_config( $config );

		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->sidecar_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes to verify non-constant define() calls were ignored.
		$written = (string) file_get_contents( $this->config_path );
		self::assertStringContainsString(
			"define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->sidecar_path ) . "' );",
			$written
		);
	}

	public function test_partial_temporary_writes_complete_and_preserve_metadata(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0640 ) );
		$owner  = fileowner( $this->config_path );
		$group  = filegroup( $this->config_path );
		$writer = new class() extends WpConfigSecretsPathWriter {
			protected function write_handle( mixed $handle, string $contents ): int|false {
				return parent::write_handle( $handle, substr( $contents, 0, 7 ) );
			}
		};

		$writer->write( $this->config_path, $this->sidecar_path );

		self::assertSame( 0640, fileperms( $this->config_path ) & 0777 );
		self::assertSame( $owner, fileowner( $this->config_path ) );
		self::assertSame( $group, filegroup( $this->config_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', (string) file_get_contents( $this->config_path ) );
		self::assertSame( array(), $this->temporary_files() );
	}

	private function valid_config(): string {
		return "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n/* That's all, stop editing! Happy publishing. */\n";
	}

	private function write_config( string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->config_path, $contents ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0600 ) );
	}

	/**
	 * @param callable(): mixed $operation
	 */
	private function assert_refused( string $reason, callable $operation ): void {
		try {
			$operation();
			self::fail( 'Expected the automatic configuration edit to be refused.' );
		} catch ( WpConfigPathWriteException $exception ) {
			self::assertSame( $reason, $exception->reason() );
			self::assertDoesNotMatchRegularExpression( '#/[A-Za-z0-9_.-]+/#', $exception->getMessage() );
		}
	}

	/**
	 * @return list<string>
	 */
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $path );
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
