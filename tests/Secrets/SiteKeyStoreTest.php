<?php
/**
 * Unit and isolated boundary tests for SiteKeyStore.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Internal\CoreContainer;
use RAN\Logging\BoosterLogger;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\AssertsExceptions;
use RuntimeException;
use SensitiveParameterValue;
use stdClass;
use Throwable;

/** Contracts for site-key storage, atomic creation, autoload/format hardening, wpdb scrubbing, and fail-closed custody. */
#[CoversClass( SiteKeyStore::class )]
final class SiteKeyStoreTest extends TestCase {

	use AssertsExceptions;

	public const string KEY     = '12345678901234567890123456789012';
	private const string WINNER = 'abcdefghijklmnopqrstuvwxyzABCDEF';

	/** @var list<string> */
	private const array OPTION_AND_CACHE_FUNCTIONS = array( 'get_option', 'add_option', 'update_option', 'delete_option', 'wp_cache_delete', 'wp_autoload_values_to_autoload' );

	/** @var array{bool, mixed}|null */
	private ?array $saved_wpdb = null;

	/** @var list<string> */
	private array $temp_directories = array();

	private static function encode_key( #[\SensitiveParameter] string $raw_key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact canonical base64 representation of the 32-byte site key.
		return base64_encode( $raw_key );
	}

	private static function canonical_serialized( #[\SensitiveParameter] string $raw_key ): string {
		return 'a:1:{s:3:"key";s:44:"' . self::encode_key( $raw_key ) . '";}';
	}

	private function create_temp_directory( string $prefix ): string {
		$directory = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable native directory topology for filesystem/security fixtures.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->temp_directories[] = $directory;

		return $directory;
	}

	/** @internal Local fixture I/O seam for SiteKeyStoreTest and its inline atomic-file double. */
	public static function read_file_bytes( string $path ): string|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for boundary assertions without WordPress filesystem indirection.
		return file_get_contents( $path );
	}

	/** @internal Local fixture I/O seam for SiteKeyStoreTest and its inline atomic-file double. */
	public static function write_file_bytes( string $path, string $bytes, int $flags = 0 ): int|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		return file_put_contents( $path, $bytes, $flags );
	}

	/** @internal Local fixture I/O seam for SiteKeyStoreTest and its inline atomic-file double. */
	public static function unlink_file( string $path ): bool {
		if ( ! is_file( $path ) && ! is_link( $path ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files created by this test.
		return unlink( $path );
	}

	private static function set_global_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise real SiteKeyStore SQL paths against a focused in-memory wpdb double.
		$GLOBALS['wpdb'] = $database;
	}

	/** @internal Test-double seam for SiteKeyStoreTest and SyntheticOptionsDatabase. */
	public static function set_ezsql_error( mixed $errors ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise and verify $EZSQL_ERROR scrubbing without leaking unrelated entries.
		$GLOBALS['EZSQL_ERROR'] = $errors;
	}

	private static function set_exception_ignore_args( string $value ): string|false {
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Temporarily capture exception frame arguments to prove #[\SensitiveParameter] redaction at runtime.
		return ini_set( 'zend.exception_ignore_args', $value );
	}

	private function bind_synthetic_database(): SyntheticOptionsDatabase {
		$this->saved_wpdb ??= array( array_key_exists( 'wpdb', $GLOBALS ), $GLOBALS['wpdb'] ?? null );
		$database           = new SyntheticOptionsDatabase();
		self::set_global_wpdb( $database );
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();

		return $database;
	}

	#[After]
	protected function tear_down(): void {
		if ( null !== $this->saved_wpdb ) {
			[$had_wpdb, $wpdb] = $this->saved_wpdb;
			$this->saved_wpdb  = null;
			if ( $had_wpdb ) {
				self::set_global_wpdb( $wpdb );
			} else {
				unset( $GLOBALS['wpdb'] );
			}
			unset( $GLOBALS['EZSQL_ERROR'], $GLOBALS['ran_booster_attempt_cache_deletes'], $GLOBALS['ran_booster_bootstrap_actions'], $GLOBALS['ran_booster_bootstrap_filters'] );
		}

		foreach ( array_splice( $this->temp_directories, 0 ) as $directory ) {
			if ( ! is_dir( $directory ) ) {
				continue;
			}
			$entries = scandir( $directory );
			self::assertIsArray( $entries );
			foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
				$entry_path = $directory . '/' . $entry;
				self::assertTrue( is_file( $entry_path ) || is_link( $entry_path ) );
				self::assertTrue( self::unlink_file( $entry_path ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable fixture directory created by this test.
			self::assertTrue( rmdir( $directory ) );
		}
	}

	public function test_absent_option_does_not_create_akey(): void {
		$store = new TestSiteKeyStore();

		self::assertNull( $store->load() );
		self::assertSame( 0, $store->add_calls );
		self::assertSame( 0, $store->repair_calls );
	}

	public function test_first_creation_stores_canonical_non_autoloaded_serialized_array_and_reads_it_back(): void {
		$store  = new TestSiteKeyStore();
		$result = $store->load_or_create();

		self::assertSame( self::KEY, $result['key'] );
		self::assertTrue( $result['created'] );
		self::assertSame( self::canonical_serialized( self::KEY ), $store->stored_value );
		// Matches PHP serialize(['key' => base64_encode(KEY)]) so wp-admin/options.php treats it as non-string SERIALIZED DATA.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verify byte-exact compatibility with WordPress All Settings serialized-array detection.
		self::assertSame( serialize( array( 'key' => self::encode_key( self::KEY ) ) ), $store->stored_value );
		self::assertStringStartsWith( 'a:1:', (string) $store->stored_value );
		self::assertStringEndsWith( '}', (string) $store->stored_value );
		self::assertSame( 'off', $store->autoload );
		self::assertSame( 1, $store->add_calls );
	}

	public function test_concurrent_creation_loser_uses_the_winning_valid_key(): void {
		$winner = self::canonical_serialized( self::WINNER );
		$store  = new TestSiteKeyStore( race_winner: $winner );
		$result = $store->load_or_create();

		self::assertSame( self::WINNER, $result['key'] );
		self::assertFalse( $result['created'] );
		self::assertSame( $winner, $store->stored_value );
		self::assertSame( 1, $store->cache_invalidations );
		self::assertFalse( $store->stale_negative_cache );
	}

	// Fork before analyzer PHAR streams and shutdown handlers can enter this process.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_concurrent_first_creators_elect_one_random_key_across_processes(): void {
		if ( ! function_exists( 'pcntl_fork' )
			|| ! function_exists( 'pcntl_waitpid' )
			|| ! function_exists( 'pcntl_wifexited' )
			|| ! function_exists( 'pcntl_wexitstatus' ) ) {
			self::markTestSkipped( 'The PCNTL extension is required for the first-key race proof.' );
		}

		$directory = $this->create_temp_directory( 'ran-booster-key-race' );
		$key_path  = $directory . '/option-value';
		$barrier   = $directory . '/start';
		$children  = array();
		$count     = 6;

		for ( $index = 0; $index < $count; ++$index ) {
			$pid = pcntl_fork();
			self::assertNotSame( -1, $pid );
			if ( 0 === $pid ) {
				while ( ! is_file( $barrier ) ) {
					usleep( 1000 );
				}
				try {
					$result = self::create_atomic_file_store( $key_path )->load_or_create();
					self::write_file_bytes( $directory . '/result-' . $index . '.txt', ( $result['created'] ? '1' : '0' ) . ':' . self::encode_key( $result['key'] ) );
					exit( 0 );
				} catch ( Throwable ) {
					exit( 1 );
				}
			}
			$children[] = $pid;
		}

		self::assertNotFalse( self::write_file_bytes( $barrier, 'start' ) );
		foreach ( $children as $pid ) {
			self::assertSame( $pid, pcntl_waitpid( $pid, $status ) );
			self::assertTrue( pcntl_wifexited( $status ) );
			self::assertSame( 0, pcntl_wexitstatus( $status ) );
		}

		$created = 0;
		$keys    = array();
		for ( $index = 0; $index < $count; ++$index ) {
			$parts = explode( ':', (string) self::read_file_bytes( $directory . '/result-' . $index . '.txt' ), 2 );
			self::assertCount( 2, $parts );
			$created += '1' === $parts[0] ? 1 : 0;
			$keys[]   = $parts[1];
		}

		self::assertSame( 1, $created );
		self::assertCount( 1, array_unique( $keys ) );
		self::assertSame( 'a:1:{s:3:"key";s:44:"' . $keys[0] . '";}', self::read_file_bytes( $key_path ) );
	}

	/** Models atomic add_option() visibility using a fully written temporary inode and one atomic hard-link election. */
	private static function create_atomic_file_store( string $path ): SiteKeyStore {
		return new class( $path ) extends SiteKeyStore {

			public function __construct( private string $path ) {
				parent::__construct();
			}

			protected function read_stored_value(): mixed {
				return is_file( $this->path ) ? SiteKeyStoreTest::read_file_bytes( $this->path ) : $this->missing_stored_value();
			}

			protected function add_stored_value( #[\SensitiveParameter] string $encoded ): bool {
				$temporary = $this->path . '.candidate-' . bin2hex( random_bytes( 8 ) );
				try {
					if ( strlen( $encoded ) !== SiteKeyStoreTest::write_file_bytes( $temporary, $encoded, LOCK_EX ) ) {
						return false;
					}

					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Losing the expected atomic election emits E_WARNING.
					return @link( $temporary, $this->path );
				} finally {
					SiteKeyStoreTest::unlink_file( $temporary );
				}
			}

			protected function read_autoload_value(): string {
				return 'off';
			}

			protected function invalidate_option_cache(): void {
			}
		};
	}

	public function test_existing_valid_key_is_never_replaced(): void {
		$store  = new TestSiteKeyStore( stored_value: self::canonical_serialized( self::WINNER ) );
		$result = $store->load_or_create();

		self::assertSame( self::WINNER, $result['key'] );
		self::assertFalse( $result['created'] );
		self::assertSame( 0, $store->add_calls );
	}

	public function test_legacy_plain_base64_key_reads_without_mutation_when_read_only_and_upgrades_in_place_on_writable_load(): void {
		$legacy = self::encode_key( self::KEY );
		$store  = new TestSiteKeyStore( stored_value: $legacy );

		self::assertSame( self::KEY, $store->load( false ) );
		self::assertSame( $legacy, $store->stored_value );
		self::assertSame( 0, $store->upgrade_calls );

		self::assertSame( self::KEY, $store->load() );
		self::assertSame( self::canonical_serialized( self::KEY ), $store->stored_value );
		self::assertSame( 1, $store->upgrade_calls );
		self::assertSame( 1, $store->cache_invalidations );

		// Subsequent loads observe canonical format and perform no further upgrades.
		self::assertSame( self::KEY, $store->load() );
		self::assertSame( 1, $store->upgrade_calls );
	}

	#[DataProvider( 'exact_deletion_provider' )]
	public function test_exact_deletion_removes_only_matching_key_bytes( string $stored ): void {
		$store = new TestSiteKeyStore( stored_value: $stored );

		self::assertFalse( $store->delete_exact( self::KEY ) );
		self::assertSame( $stored, $store->stored_value );
		self::assertSame( 0, $store->cache_invalidations );

		self::assertTrue( $store->delete_exact( self::WINNER ) );
		self::assertNull( $store->load() );
		self::assertSame( 1, $store->cache_invalidations );
	}

	/** @return array<string, array{string}> */
	public static function exact_deletion_provider(): array {
		return array(
			'canonical serialized' => array( self::canonical_serialized( self::WINNER ) ),
			'legacy plain base64'  => array( self::encode_key( self::WINNER ) ),
		);
	}

	#[DataProvider( 'malformed_stored_key_provider' )]
	public function test_malformed_stored_keys_fail_closed_without_replacement( mixed $stored ): void {
		$store                = new TestSiteKeyStore( stored_value: $stored );
		$previous_ignore_args = self::set_exception_ignore_args( '0' );
		try {
			$exception = self::assert_throws(
				RuntimeException::class,
				static fn (): array => $store->load_or_create(),
				'A malformed stored key must fail closed.'
			);
		} finally {
			if ( false !== $previous_ignore_args ) {
				self::set_exception_ignore_args( $previous_ignore_args );
			}
		}
		$needle     = is_string( $stored ) ? $stored : 'sentinel';
		$trace_args = $exception->getTrace()[0]['args'] ?? array();
		self::assertStringNotContainsString( $needle, $exception->getMessage() );
		self::assertInstanceOf( SensitiveParameterValue::class, $trace_args[0] ?? null );
		self::assertStringNotContainsString( $needle, (string) wp_json_encode( $trace_args ) );
		self::assertSame( 0, $store->add_calls );
	}

	/** @return array<string, array{mixed}> */
	public static function malformed_stored_key_provider(): array {
		return array(
			'non-string'           => array( array( 'sentinel' ) ),
			'boolean false'        => array( false ),
			'invalid base64'       => array( 'sentinel-not-base64!' ),
			'serialized string'    => array( 's:44:"' . str_repeat( 'A', 44 ) . '";' ),
			'bad serialized value' => array( 'a:1:{s:3:"key";s:44:"sentinel-not-base64!";}' ),
			'unpadded base64'      => array( rtrim( self::encode_key( self::KEY ), '=' ) ),
			'wrong decoded length' => array( self::encode_key( 'too-short' ) ),
		);
	}

	public function test_valid_autoloaded_key_is_repaired_without_changing_its_bytes(): void {
		$before = self::canonical_serialized( self::KEY );
		$store  = new TestSiteKeyStore( stored_value: $before, autoload: 'on' );

		self::assertSame( self::KEY, $store->load() );
		self::assertSame( 1, $store->repair_calls );
		self::assertSame( 'off', $store->autoload );
		self::assertSame( $before, $store->stored_value );
	}

	/** @param callable(TestSiteKeyStore): mixed $operation */
	#[DataProvider( 'fail_closed_store_operation_provider' )]
	public function test_store_operations_fail_closed_on_storage_and_autoload_errors(
		bool $seed,
		string $mode,
		callable $operation
	): void {
		$store  = new TestSiteKeyStore(
			stored_value: $seed ? self::canonical_serialized( self::KEY ) : null,
			autoload: 'on' === $mode || 'repair' === $mode ? 'on' : 'off',
			autoload_known: 'unknown' !== $mode,
			fail_add: 'add' === $mode,
			fail_repair: 'repair' === $mode,
			fail_delete: 'delete' === $mode,
		);
		$before = $store->stored_value;

		self::assert_throws(
			RuntimeException::class,
			static fn (): mixed => $operation( $store ),
			'Storage or autoload failure must fail closed: ' . $mode
		);
		self::assertSame( $before, $store->stored_value );
		if ( 'on' === $mode ) {
			self::assertSame( 0, $store->repair_calls );
			self::assertSame( 'on', $store->autoload );
		}
	}

	/** @return array<string, array{bool, string, callable(TestSiteKeyStore): mixed}> */
	public static function fail_closed_store_operation_provider(): array {
		return array(
			'read-only load rejects autoloaded key' => array( true, 'on', static fn ( TestSiteKeyStore $s ): ?string => $s->load( false ) ),
			'unverifiable autoload repair'          => array( true, 'repair', static fn ( TestSiteKeyStore $s ): ?string => $s->load() ),
			'missing autoload metadata'             => array( true, 'unknown', static fn ( TestSiteKeyStore $s ): ?string => $s->load() ),
			'failed creation without winner'        => array( false, 'add', static fn ( TestSiteKeyStore $s ): array => $s->load_or_create() ),
			'deletion storage failure'              => array( true, 'delete', static fn ( TestSiteKeyStore $s ): bool => $s->delete_exact( self::KEY ) ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_direct_wpdb_storage_and_load_options_hook_bypass_option_apis_and_fail_closed(): void {
		// Phase 1 runs before any WordPress stubs enter the process so option, cache, and hook APIs are proven absent.
		$this->assert_direct_wpdb_storage_without_option_apis();

		// Phase 2 loads only the bootstrap hook stubs last so Phase 1's clean-slate boundary is never polluted.
		$this->assert_load_options_hook_upgrade_and_fail_closed();
	}

	/** @return array{option_value: string, autoload: string} */
	private static function assert_clean_option_row( SyntheticOptionsDatabase $database, string $raw_key ): array {
		$expected = array(
			'option_value' => self::canonical_serialized( $raw_key ),
			'autoload'     => 'off',
		);
		self::assertSame( $expected, $database->current_row() );
		self::assertSame( '', $database->last_query );
		self::assertSame( array(), $database->last_result );

		return $expected;
	}

	private function assert_direct_wpdb_storage_without_option_apis(): void {
		foreach ( array( ...self::OPTION_AND_CACHE_FUNCTIONS, 'add_action', 'add_filter' ) as $wp_function ) {
			self::assertFalse( function_exists( $wp_function ), "Expected clean-slate subprocess without {$wp_function}()." );
		}

		$database = $this->bind_synthetic_database();
		$store    = new SiteKeyStore();

		// 1. Genuinely absent key returns null without writing to the database.
		self::assertNull( $store->load() );
		self::assertNull( $database->current_row() );

		// 2. First creation inserts non-autoloaded serialized array directly and flushes wpdb state.
		$created = $store->load_or_create();
		self::assertTrue( $created['created'] );
		self::assertSame( 32, strlen( $created['key'] ) );
		$created_row = self::assert_clean_option_row( $database, $created['key'] );
		self::assertGreaterThan( 0, $database->flushes );

		// 3-4. Transient DB read failures (boolean false or last_error) fail closed without replacing or touching the stored key.
		$assert_read_failure      = static function ( callable $attempt ) use ( $database, $created_row ): void {
			$failure = self::assert_throws( RuntimeException::class, $attempt, 'A failed database read must throw instead of treating the key as absent.' );
			self::assertStringContainsString( 'could not be read from the database', $failure->getMessage() );
			self::assertSame( $created_row, $database->current_row() );
			self::assertSame( 1, $database->insert_calls );
		};
		$database->fail_next_read = true;
		$assert_read_failure( static fn (): array => $store->load_or_create() );
		$database->error_next_read = 'MySQL server has gone away';
		$assert_read_failure( static fn (): ?string => $store->load( false ) );

		// 5. Legacy plain-base64 row upgrades atomically in-place without changing key bytes.
		$database->seed( self::encode_key( self::WINNER ), 'on' );
		self::assertSame( self::WINNER, $store->load() );
		self::assert_clean_option_row( $database, self::WINNER );

		// 6. Exact deletion removes only matching key bytes and clears wpdb state.
		self::assertFalse( $store->delete_exact( self::KEY ) );
		self::assertNotNull( $database->current_row() );
		self::assertTrue( $store->delete_exact( self::WINNER ) );
		self::assertNull( $database->current_row() );
		self::assertNull( $store->load() );
	}

	private function assert_load_options_hook_upgrade_and_fail_closed(): void {
		require_once dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		foreach ( self::OPTION_AND_CACHE_FUNCTIONS as $wp_function ) {
			self::assertFalse( function_exists( $wp_function ), "Bootstrap stubs must not define {$wp_function}()." );
		}

		$encoded_key   = self::encode_key( self::KEY );
		$canonical_key = self::canonical_serialized( self::KEY );
		$database      = $this->bind_synthetic_database();
		$database->seed( $encoded_key, 'on' );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		( new BoosterServiceProvider() )->register( $container, $runtime, new stdClass(), 'ran-booster/ran-booster.php' );

		$load_callbacks = array_values( array_filter( $GLOBALS['ran_booster_bootstrap_actions'], static fn ( array $entry ): bool => 'load-options.php' === $entry['hook'] ) );
		self::assertCount( 1, $load_callbacks );
		$load_callback = $load_callbacks[0]['callback'];

		/** @return array<string, list<callable>> */
		$dispatch = static function ( string $method, array $request = array(), array $post = array() ) use ( $load_callback ): array {
			$_SERVER['REQUEST_METHOD']                = $method;
			$_REQUEST                                 = $request;
			$_POST                                    = $post;
			$GLOBALS['ran_booster_bootstrap_filters'] = array();
			$load_callback();

			$filters_by_hook = array();
			foreach ( $GLOBALS['ran_booster_bootstrap_filters'] as $entry ) {
				$filters_by_hook[ $entry['hook'] ][] = $entry['callback'];
			}

			return $filters_by_hook;
		};

		$assert_save_guards = static function ( array $filters, string $context = '' ): void {
			self::assertArrayNotHasKey( 'query', $filters, $context );
			self::assertArrayHasKey( 'allowed_options', $filters, $context );
			self::assertArrayHasKey( 'pre_update_option', $filters, $context );
		};

		// 1. Healthy DB: upgrades legacy plain-base64 key before All Settings queries wp_options, adds no query filter, and attaches save guards unconditionally.
		$assert_save_guards( $dispatch( 'GET' ) );
		self::assert_clean_option_row( $database, self::KEY );
		self::assertSame( array(), $database->queries );

		// 2. Failed upgrade on GET wp-admin/options.php: registers a targeted query filter hiding only ran_booster_secrets_key_v1 from the All Settings listing.
		$database->seed( $encoded_key );
		$database->fail_write_error = 'Read-only replica';
		$failed_get_filters         = $dispatch( 'GET' );
		self::assertCount( 1, $failed_get_filters['query'] ?? array() );
		$query_filter = $failed_get_filters['query'][0];
		self::assertSame( "SELECT * FROM wp_options WHERE option_name <> 'ran_booster_secrets_key_v1' ORDER BY option_name", $query_filter( 'SELECT * FROM wp_options ORDER BY option_name' ) );
		self::assertSame( "SELECT option_value FROM wp_options WHERE option_name = 'blogname'", $query_filter( "SELECT option_value FROM wp_options WHERE option_name = 'blogname'" ) );

		// 3. Failed upgrade on POST Settings API submission (action=update): skips the All Settings listing filter, but still attaches save guards.
		$database->fail_next_read = true;
		$assert_save_guards( $dispatch( 'POST', array(), array( 'action' => 'update' ) ) );

		// 4. Stale All Settings POST opened before upgrade (including actions sanitized to 'update' and mixed/uppercase MySQL-collation option names) cannot overwrite the hardened site key while unrelated options remain writable.
		$database->fail_write_error = null;
		$database->seed( $canonical_key );
		$option_name            = SiteKeyStore::OPTION_NAME;
		$stale_posted_key       = self::encode_key( self::WINNER );
		$canonical_option_array = array( 'key' => $encoded_key );
		$uppercase_key          = strtoupper( $option_name );
		$mixed_case_key         = 'Ran_Booster_Secrets_Key_V1';
		$key_variants           = array( $option_name, $uppercase_key, ' ' . $mixed_case_key . ' ' );
		$stale_post             = array(
			'option_page'   => 'options',
			'page_options'  => "blogname,{$option_name}, {$uppercase_key} ,{$mixed_case_key}",
			'blogname'      => 'Updated Site Title',
			$option_name    => $stale_posted_key,
			$uppercase_key  => $stale_posted_key,
			$mixed_case_key => $stale_posted_key,
		);
		foreach ( array( 'update', '<b>update</b>', "\x00update" ) as $requested_action ) {
			$filters_by_hook = $dispatch( 'POST', array( 'action' => $requested_action ), $stale_post );
			$assert_save_guards( $filters_by_hook, $requested_action );

			self::assertSame(
				array(
					'general' => array( 'blogname' ),
					'options' => array(),
				),
				$filters_by_hook['allowed_options'][0](
					array(
						'general' => array( 'blogname', $option_name, ' ' . $uppercase_key . ' ', $mixed_case_key ),
						'options' => array( $option_name, $uppercase_key ),
					)
				),
				$requested_action
			);

			// Simulate WordPress wp-admin/options.php's page_options update_option() loop against a MySQL-style case-insensitive wp_options table using pre_update_option.
			$options_table = array(
				'blogname'   => 'Original Site Title',
				$option_name => $canonical_option_array,
			);
			$writes        = array();
			foreach ( explode( ',', $stale_post['page_options'] ) as $posted_option ) {
				$posted_option     = trim( $posted_option );
				$normalized_option = strtolower( $posted_option );
				$old_value         = $options_table[ $normalized_option ] ?? false;
				$new_value         = $stale_post[ $posted_option ] ?? null;
				foreach ( $filters_by_hook['pre_update_option'] as $pre_update ) {
					$new_value = $pre_update( $new_value, $posted_option, $old_value );
				}
				if ( $new_value !== $old_value ) {
					$options_table[ $normalized_option ] = $new_value;
					$writes[]                            = $posted_option;
				}
			}
			self::assertSame( array( 'blogname' ), $writes, $requested_action );
			self::assertSame( 'Updated Site Title', $options_table['blogname'], $requested_action );
			self::assertSame( $canonical_option_array, $options_table[ $option_name ], $requested_action );

			// When no site key exists yet ($old_value === false), pre_update_option still short-circuits update_option() before add_option() for any case/padding variant.
			foreach ( $key_variants as $variant ) {
				self::assertFalse( $filters_by_hook['pre_update_option'][0]( $stale_posted_key, $variant, false ), $requested_action . ':' . $variant );
			}
		}

		// Booster's own SiteKeyStore direct SQL path remains completely unaffected.
		$store = new SiteKeyStore();
		self::assertSame( self::KEY, $store->load() );
		self::assertTrue( $store->delete_exact( self::KEY ) );
		self::assertNull( $database->current_row() );
		BoosterLogger::configure_capture( null );
	}

	public function test_direct_wpdb_queries_suppress_error_printing_and_scrub_savequeries_and_buffers_on_success_and_throw(): void {
		$database            = $this->bind_synthetic_database();
		$preexisting_queries = array( array( 'SELECT 1', 0.001, 'unrelated', 0.0, array() ) );
		$preexisting_ezsql   = array(
			array(
				'query'     => 'SELECT 1',
				'error_str' => 'unrelated error',
			),
		);
		$database->queries   = $preexisting_queries;
		self::set_ezsql_error( $preexisting_ezsql );

		$store   = new SiteKeyStore();
		$created = $store->load_or_create();
		self::assertSame( array( array( SiteKeyStore::OPTION_NAME, 'options' ), array( 'alloptions', 'options' ), array( 'notoptions', 'options' ) ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		$encoded         = self::encode_key( $created['key'] );
		$assert_scrubbed = static function () use ( $database, $preexisting_queries, $preexisting_ezsql, $encoded ): void {
			self::assertSame( $preexisting_queries, $database->queries );
			self::assertSame( $preexisting_ezsql, $GLOBALS['EZSQL_ERROR'] );
			self::assertSame( '', $database->last_query );
			self::assertSame( '', $database->func_call );
			self::assertSame( array(), $database->last_result );
			self::assertSame( '', $database->last_error );
			self::assertSame( array(), $database->printed_errors );
			self::assertFalse( $database->errors_suppressed );
			self::assertStringNotContainsString( $encoded, (string) wp_json_encode( $database->queries ) );
			self::assertStringNotContainsString( $encoded, (string) wp_json_encode( $GLOBALS['EZSQL_ERROR'] ) );
		};

		$assert_scrubbed();

		// DB write error must never print SQL containing the key or leave it in SAVEQUERIES, func_call, or $EZSQL_ERROR.
		$database->fail_write_error = 'Duplicate or deadlocked key query';
		self::assert_throws( RuntimeException::class, static fn (): bool => $store->delete_exact( $created['key'] ), 'A failing exact delete must throw.' );
		$assert_scrubbed();

		// A thrown query exception must still scrub SAVEQUERIES, $EZSQL_ERROR, func_call, last_query, last_result, and restore suppress_errors.
		$database->throw_next_query = true;
		self::assert_throws( RuntimeException::class, static fn (): bool => $store->delete_exact( $created['key'] ), 'A thrown database query must propagate.', 'Synthetic driver failure.' );
		$assert_scrubbed();
	}

	public function test_binary_collation_predicates_prevent_case_colliding_base64_keys_from_matching_on_upgrade_or_delete(): void {
		$database = $this->bind_synthetic_database();

		// Flipping byte 0 from 'a' (0x61) to 0xc9 changes only the ASCII case of base64 char 0 ('Y' -> 'y').
		$key_a       = self::WINNER;
		$key_b       = "\xc9" . substr( $key_a, 1 );
		$b64_a       = self::encode_key( $key_a );
		$b64_b       = self::encode_key( $key_b );
		$canonical_a = self::canonical_serialized( $key_a );
		self::assertSame( 32, strlen( $key_b ) );
		self::assertNotSame( $b64_a, $b64_b );
		self::assertSame( 0, strcasecmp( $b64_a, $b64_b ) );
		self::assertFalse( hash_equals( $key_a, $key_b ) );

		$store = new SiteKeyStore();

		// 1. Legacy plain-base64 row must not be deleted by a case-colliding key.
		$database->seed( $b64_a );
		self::assertFalse( $store->delete_exact( $key_b ) );
		self::assertSame( $b64_a, $database->current_row()['option_value'] ?? null );

		// 2. Legacy upgrade UPDATE must not match a case-colliding key either.
		$prober = new class() extends SiteKeyStore {
			public function run_upgrade( string $legacy, string $canonical ): int|false {
				return $this->upgrade_stored_value( $legacy, $canonical );
			}
		};
		self::assertSame( 0, $prober->run_upgrade( $b64_b, self::canonical_serialized( $key_b ) ) );
		self::assertSame( $b64_a, $database->current_row()['option_value'] ?? null );

		// 3. Genuine load(true) upgrades key_a in place; canonical serialized row still rejects case-colliding delete.
		self::assertSame( $key_a, $store->load( true ) );
		self::assertSame( $canonical_a, $database->current_row()['option_value'] ?? null );
		self::assertFalse( $store->delete_exact( $key_b ) );
		self::assertSame( $canonical_a, $database->current_row()['option_value'] ?? null );

		// 4. Exact bytewise match deletes key_a cleanly.
		self::assertTrue( $store->delete_exact( $key_a ) );
		self::assertNull( $database->current_row() );
	}

	public function test_transient_key_read_failure_and_mismatched_key_preserve_existing_key_and_encrypted_store(): void {
		$root                = $this->create_temp_directory( 'ran-booster-key-custody' );
		$path                = $root . '/ran-booster-store.json';
		$database            = $this->bind_synthetic_database();
		$secrets             = new SecretsFile( $path, array(), ShippedSecretPolicyCatalog::create(), new SiteKeyStore() );
		$metadata            = array(
			'label'         => 'Custody check',
			'kind'          => 'classic',
			'configuration' => array( 'owner' => '' ),
		);
		$id                  = $secrets->save_credential( 'gh', null, $metadata, 'ghp_' . str_repeat( 'a', 36 ) );
		$original_row        = $database->row;
		$original_ciphertext = self::read_file_bytes( $path );
		self::assertIsString( $original_ciphertext );

		// Transient DB read failure must propagate to caller and never generate, replace, or overwrite ciphertext.
		$database->fail_next_read = true;
		$write_failure            = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn (): string => $secrets->save_credential( 'gh', null, array_replace( $metadata, array( 'label' => 'Should fail' ) ), 'ghp_' . str_repeat( 'b', 36 ) ),
			'A transient key read failure must abort writes without mutating storage.'
		);
		self::assertSame( SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, $write_failure->reason() );
		self::assertSame( $original_row, $database->row );
		self::assertSame( $original_ciphertext, self::read_file_bytes( $path ) );

		// Existing valid key that cannot decrypt the store must fail closed and preserve both halves.
		$database->seed( self::canonical_serialized( self::WINNER ) );
		$wrong_row    = $database->row;
		$read_failure = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn (): ?array => $secrets->credential_material( 'gh', $id ),
			'A mismatched site key must fail authentication.'
		);
		self::assertSame( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, $read_failure->reason() );
		self::assertSame( $wrong_row, $database->row );
		self::assertSame( $original_ciphertext, self::read_file_bytes( $path ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class TestSiteKeyStore extends SiteKeyStore {

	public mixed $stored_value;
	public int $add_calls             = 0;
	public int $repair_calls          = 0;
	public int $upgrade_calls         = 0;
	public int $cache_invalidations   = 0;
	public bool $stale_negative_cache = false;

	public function __construct(
		mixed $stored_value = null,
		public string $autoload = 'off',
		public bool $autoload_known = true,
		public ?string $race_winner = null,
		public bool $fail_add = false,
		public bool $fail_repair = false,
		public bool $fail_delete = false
	) {
		parent::__construct();
		$this->stored_value = $stored_value ?? $this->missing_stored_value();
	}

	protected function read_stored_value(): mixed {
		return $this->stale_negative_cache ? $this->missing_stored_value() : $this->stored_value;
	}

	protected function add_stored_value( #[\SensitiveParameter] string $encoded ): bool {
		++$this->add_calls;
		if ( null !== $this->race_winner ) {
			$this->stored_value         = $this->race_winner;
			$this->stale_negative_cache = true;

			return false;
		}
		if ( $this->fail_add ) {
			return false;
		}

		$this->stored_value = $encoded;
		$this->autoload     = 'off';

		return true;
	}

	protected function read_autoload_value(): ?string {
		return $this->autoload_known ? $this->autoload : null;
	}

	protected function repair_autoload_value(): void {
		++$this->repair_calls;
		if ( ! $this->fail_repair ) {
			$this->autoload = 'off';
		}
	}

	protected function upgrade_stored_value( #[\SensitiveParameter] string $legacy_encoded, #[\SensitiveParameter] string $canonical_encoded ): int {
		++$this->upgrade_calls;
		if ( $legacy_encoded !== $this->stored_value ) {
			return 0;
		}
		$this->stored_value = $canonical_encoded;

		return 1;
	}

	protected function delete_stored_value_exact( #[\SensitiveParameter] string $encoded, #[\SensitiveParameter] ?string $legacy_encoded = null ): int|false {
		if ( $this->fail_delete ) {
			return false;
		}
		if ( $encoded !== $this->stored_value && ( null === $legacy_encoded || $legacy_encoded !== $this->stored_value ) ) {
			return 0;
		}
		$this->stored_value = $this->missing_stored_value();

		return 1;
	}

	protected function invalidate_option_cache(): void {
		++$this->cache_invalidations;
		$this->stale_negative_cache = false;
	}

	protected function generate_key(): string {
		return SiteKeyStoreTest::KEY;
	}
}

/**
 * Synthetic wpdb double exercising real SiteKeyStore SQL paths without WordPress globals.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class SyntheticOptionsDatabase {

	private const string OPT_SQL   = "'" . SiteKeyStore::OPTION_NAME . "'";
	private const string OPT_WHERE = ' WHERE option_name = ' . self::OPT_SQL;
	private const string SQL_STR   = "'((?:\\\\.|[^'])*)'";
	private const string BIN_EQ    = "CAST\\(option_value AS BINARY\\) = CAST\\('((?:\\\\.|[^'])*)' AS BINARY\\)";

	public string $options = 'wp_options';
	/** @var array{option_value: string, autoload: string}|null */
	public ?array $row        = null;
	public string $last_error = '';
	public string $last_query = '';
	public string $func_call  = '';
	/** @var list<object> */
	public array $last_result = array();
	/** @var list<array{0: string, 1: float, 2: string, 3: float, 4: array<mixed>}> */
	public array $queries          = array();
	public bool $errors_suppressed = false;
	/** @var list<string> */
	public array $printed_errors     = array();
	public bool $fail_next_read      = false;
	public ?string $error_next_read  = null;
	public ?string $fail_write_error = null;
	public bool $throw_next_query    = false;
	public int $insert_calls         = 0;
	public int $flushes              = 0;
	public int $inspections          = 0;

	public function seed( string $option_value, string $autoload = 'off' ): void {
		$this->row = array(
			'option_value' => $option_value,
			'autoload'     => $autoload,
		);
	}

	public function suppress_errors( bool $suppress = true ): bool {
		$previous                = $this->errors_suppressed;
		$this->errors_suppressed = $suppress;

		return $previous;
	}

	public function prepare( string $query, mixed ...$arguments ): string {
		foreach ( $arguments as $argument ) {
			$placeholder = substr( $query, (int) strpos( $query, '%' ), 2 );
			$replacement = '%i' === $placeholder
				? '`' . str_replace( '`', '``', (string) $argument ) . '`'
				: "'" . addslashes( (string) $argument ) . "'";
			$query       = (string) preg_replace( '/%[is]/', $replacement, $query, 1 );
		}

		return $query;
	}

	public function query( string $query ): int|false {
		$this->last_query  = $query;
		$this->func_call   = '$db->query("' . $query . '")';
		$this->last_error  = '';
		$this->last_result = array();
		$this->queries[]   = array( $query, 0.001, 'SiteKeyStore', 0.0, array() );

		if ( $this->throw_next_query ) {
			$this->throw_next_query = false;
			$this->record_query_error( $query, 'Synthetic driver failure.', true, false );
			throw new RuntimeException( 'Synthetic driver failure.' );
		}

		$values = array();
		if ( $this->match_sql( 'SELECT (option_value|autoload) FROM `wp_options`' . self::OPT_WHERE, $query, $values ) ) {
			if ( $this->fail_next_read ) {
				$this->fail_next_read = false;

				return false;
			}
			if ( null !== $this->error_next_read ) {
				$this->last_error      = $this->error_next_read;
				$this->error_next_read = null;
				$this->record_query_error( $query, $this->last_error, false, true );

				return false;
			}
			if ( null === $this->row ) {
				return 0;
			}
			$this->last_result = array( (object) array( $values[0] => $this->row[ $values[0] ] ) );

			return 1;
		}

		if ( null !== $this->fail_write_error ) {
			$this->last_error       = $this->fail_write_error;
			$this->fail_write_error = null;
			$this->record_query_error( $query, $this->last_error, true, true );

			return false;
		}

		if ( $this->match_sql( 'INSERT IGNORE INTO `wp_options` \(option_name, option_value, autoload\) VALUES \(' . self::OPT_SQL . ', ' . self::SQL_STR . ', ' . self::SQL_STR . '\)', $query, $values ) ) {
			++$this->insert_calls;
			if ( null !== $this->row ) {
				return 0;
			}
			$this->seed( $values[0], $values[1] );

			return 1;
		}

		if ( $this->match_sql( 'UPDATE `wp_options` SET autoload = ' . self::SQL_STR . self::OPT_WHERE, $query, $values ) ) {
			if ( null === $this->row ) {
				return 0;
			}
			$this->row['autoload'] = $values[0];

			return 1;
		}

		// Also simulate MySQL default case-insensitive collation when CAST(... AS BINARY) is omitted.
		$binary_update = $this->match_sql( 'UPDATE `wp_options` SET option_value = ' . self::SQL_STR . self::OPT_WHERE . ' AND ' . self::BIN_EQ, $query, $values );
		$ci_update     = ! $binary_update && $this->match_sql( 'UPDATE `wp_options` SET option_value = ' . self::SQL_STR . self::OPT_WHERE . ' AND option_value = ' . self::SQL_STR, $query, $values );
		if ( $binary_update || $ci_update ) {
			if ( ! $this->matches_stored_value( array( $values[1] ?? '' ), $ci_update ) || null === $this->row ) {
				return 0;
			}
			$this->row['option_value'] = $values[0] ?? '';

			return 1;
		}

		$binary_delete = $this->match_sql( 'DELETE FROM `wp_options`' . self::OPT_WHERE . ' AND (?|\(' . self::BIN_EQ . ' OR ' . self::BIN_EQ . '\)|' . self::BIN_EQ . ')', $query, $values );
		$ci_delete     = ! $binary_delete && $this->match_sql( 'DELETE FROM `wp_options`' . self::OPT_WHERE . ' AND option_value IN \(' . self::SQL_STR . ', ' . self::SQL_STR . '\)', $query, $values );
		if ( $binary_delete || $ci_delete ) {
			if ( ! $this->matches_stored_value( $values, $ci_delete ) ) {
				return 0;
			}
			$this->row = null;

			return 1;
		}

		return false;
	}

	public function flush(): void {
		++$this->flushes;
		$this->last_query  = '';
		$this->last_result = array();
		$this->last_error  = '';
	}

	/**
	 * Read the mutable option row updated via $GLOBALS['wpdb'].
	 *
	 * @phpstan-impure
	 * @return array{option_value: string, autoload: string}|null
	 */
	public function current_row(): ?array {
		++$this->inspections;

		return $this->row;
	}

	/** @param list<string> $values */
	private function match_sql( string $pattern, string $query, array &$values ): bool {
		if ( 1 !== preg_match( '/^' . $pattern . '$/', $query, $matches ) ) {
			return false;
		}
		$values = array_values( array_map( 'stripslashes', array_slice( $matches, 1 ) ) );

		return true;
	}

	/** @param list<string> $candidates */
	private function matches_stored_value( array $candidates, bool $case_insensitive ): bool {
		if ( null === $this->row ) {
			return false;
		}
		foreach ( $candidates as $candidate ) {
			if ( $case_insensitive ? 0 === strcasecmp( $candidate, $this->row['option_value'] ) : $candidate === $this->row['option_value'] ) {
				return true;
			}
		}

		return false;
	}

	private function record_query_error( string $query, string $error, bool $record_ezsql, bool $print_error ): void {
		if ( $record_ezsql && is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ) {
			$errors   = $GLOBALS['EZSQL_ERROR'];
			$errors[] = array(
				'query'     => $query,
				'error_str' => $error,
			);
			SiteKeyStoreTest::set_ezsql_error( $errors );
		}
		if ( $print_error && ! $this->errors_suppressed ) {
			$this->printed_errors[] = $error . ': ' . $query;
		}
	}
}
