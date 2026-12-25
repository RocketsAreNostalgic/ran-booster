<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test doubles stay local to this focused persistence test and base64 inspects the defined key encoding.
// Native files model one atomic database option across forked processes.

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RuntimeException;
use Throwable;

/** Contracts for site-key storage, atomic creation, autoload/format hardening, wpdb scrubbing, and fail-closed custody. */
#[CoversClass( SiteKeyStore::class )]
final class SiteKeyStoreTest extends TestCase {

	public const string KEY     = '12345678901234567890123456789012';
	private const string WINNER = 'abcdefghijklmnopqrstuvwxyzABCDEF';

	private static function encode_key( #[\SensitiveParameter] string $raw_key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact canonical base64 representation of the 32-byte site key.
		return base64_encode( $raw_key );
	}

	private static function canonical_serialized( #[\SensitiveParameter] string $raw_key ): string {
		return 'a:1:{s:3:"key";s:44:"' . self::encode_key( $raw_key ) . '";}';
	}

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private static function assert_throws( string $expected_class, callable $callback, string $failure_message ): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}
		self::assertInstanceOf( $expected_class, $caught, $failure_message );

		return $caught;
	}

	private static function create_temp_directory( string $prefix ): string {
		$directory = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable native directory topology for filesystem/security fixtures.
		self::assertTrue( mkdir( $directory, 0700 ) );

		return $directory;
	}

	private static function remove_temp_directory( string $directory ): void {
		$paths = glob( $directory . '/*' );
		foreach ( false === $paths ? array() : $paths as $path ) {
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files created by this test.
				unlink( $path );
			}
		}
		if ( is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable fixture directory created by this test.
			rmdir( $directory );
		}
	}

	private static function bind_synthetic_database(): SyntheticOptionsDatabase {
		$database = new SyntheticOptionsDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise real SiteKeyStore SQL paths against a focused in-memory wpdb double.
		$GLOBALS['wpdb'] = $database;

		return $database;
	}

	public function test_absent_option_does_not_create_akey(): void {
		$store = new TestSiteKeyStore();

		self::assertNull( $store->load() );
		self::assertSame( 0, $store->add_calls );
		self::assertSame( 0, $store->repair_calls );
	}

	public function test_first_creation_stores_canonical_non_autoloaded_serialized_array_and_reads_it_back(): void {
		$store                = new TestSiteKeyStore();
		$store->generated_key = self::KEY;

		$result   = $store->load_or_create();
		$expected = self::canonical_serialized( self::KEY );

		self::assertSame( self::KEY, $result['key'] );
		self::assertTrue( $result['created'] );
		self::assertSame( $expected, $store->stored_value );
		// Matches PHP serialize(['key' => base64_encode(KEY)]) so wp-admin/options.php treats it as non-string SERIALIZED DATA.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verify byte-exact compatibility with WordPress All Settings serialized-array detection.
		self::assertSame( serialize( array( 'key' => self::encode_key( self::KEY ) ) ), $store->stored_value );
		self::assertStringStartsWith( 'a:1:', (string) $store->stored_value );
		self::assertStringEndsWith( '}', (string) $store->stored_value );
		self::assertSame( 'off', $store->autoload );
		self::assertSame( 1, $store->add_calls );
	}

	public function test_concurrent_creation_loser_uses_the_winning_valid_key(): void {
		$store                = new TestSiteKeyStore();
		$store->generated_key = self::KEY;
		$store->race_winner   = self::canonical_serialized( self::WINNER );

		$result = $store->load_or_create();

		self::assertSame( self::WINNER, $result['key'] );
		self::assertFalse( $result['created'] );
		self::assertSame( self::canonical_serialized( self::WINNER ), $store->stored_value );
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

		$directory = self::create_temp_directory( 'ran-booster-key-race' );
		$key_path  = $directory . '/option-value';
		$barrier   = $directory . '/start';
		$children  = array();
		$count     = 6;

		try {
			for ( $index = 0; $index < $count; ++$index ) {
				$pid = pcntl_fork();
				self::assertNotSame( -1, $pid );
				if ( 0 === $pid ) {
					while ( ! is_file( $barrier ) ) {
						usleep( 1000 );
					}
					try {
						$result = ( new AtomicFileSiteKeyStore( $key_path ) )->load_or_create();
						// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture assertion without loading WordPress.
						$payload = json_encode(
							array(
								'key'     => self::encode_key( $result['key'] ),
								'created' => $result['created'],
							),
							JSON_THROW_ON_ERROR
						);
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
						file_put_contents( $directory . '/result-' . $index . '.json', $payload );
						exit( 0 );
					} catch ( Throwable ) {
						exit( 1 );
					}
				}
				$children[] = $pid;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
			self::assertNotFalse( file_put_contents( $barrier, 'start' ) );
			foreach ( $children as $pid ) {
				self::assertSame( $pid, pcntl_waitpid( $pid, $status ) );
				self::assertTrue( pcntl_wifexited( $status ) );
				self::assertSame( 0, pcntl_wexitstatus( $status ) );
			}

			$results = array();
			for ( $index = 0; $index < $count; ++$index ) {
				$decoded = json_decode(
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for the boundary assertion without WordPress filesystem indirection.
					(string) file_get_contents( $directory . '/result-' . $index . '.json' ),
					true,
					4,
					JSON_THROW_ON_ERROR
				);
				self::assertIsArray( $decoded );
				$results[] = $decoded;
			}

			self::assertSame( 1, count( array_filter( $results, static fn ( array $result ): bool => true === $result['created'] ) ) );
			self::assertCount( 1, array_unique( array_column( $results, 'key' ) ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for the boundary assertion without WordPress filesystem indirection.
			self::assertSame( 'a:1:{s:3:"key";s:44:"' . $results[0]['key'] . '";}', file_get_contents( $key_path ) );
		} finally {
			self::remove_temp_directory( $directory );
		}
	}

	public function test_existing_valid_key_is_never_replaced(): void {
		$store               = new TestSiteKeyStore();
		$store->stored_value = self::canonical_serialized( self::WINNER );

		$result = $store->load_or_create();

		self::assertSame( self::WINNER, $result['key'] );
		self::assertFalse( $result['created'] );
		self::assertSame( 0, $store->add_calls );
	}

	public function test_legacy_plain_base64_key_reads_without_mutation_when_read_only_and_upgrades_in_place_on_writable_load(): void {
		$store               = new TestSiteKeyStore();
		$legacy              = self::encode_key( self::KEY );
		$store->stored_value = $legacy;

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
		$store               = new TestSiteKeyStore();
		$store->stored_value = $stored;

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
		$store               = new TestSiteKeyStore();
		$store->stored_value = $stored;

		$exception = self::assert_throws(
			RuntimeException::class,
			static fn (): array => $store->load_or_create(),
			'A malformed stored key must fail closed.'
		);
		$needle    = is_string( $stored ) ? $stored : 'sentinel';
		self::assertStringNotContainsString( $needle, $exception->getMessage() );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- The trace is inspected only to prove key redaction.
		$trace_arguments = var_export( $exception->getTrace()[0]['args'] ?? array(), true );
		self::assertStringNotContainsString( $needle, $trace_arguments );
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
		$store               = new TestSiteKeyStore();
		$store->stored_value = self::canonical_serialized( self::KEY );
		$store->autoload     = 'on';
		$before              = $store->stored_value;

		self::assertSame( self::KEY, $store->load() );
		self::assertSame( 1, $store->repair_calls );
		self::assertSame( 'off', $store->autoload );
		self::assertSame( $before, $store->stored_value );
	}

	#[DataProvider( 'fail_closed_store_operation_provider' )]
	public function test_store_operations_fail_closed_on_storage_and_autoload_errors(
		bool $seed_key,
		string $autoload,
		bool $autoload_known,
		?string $fail_flag,
		string $operation
	): void {
		$store = new TestSiteKeyStore();
		if ( $seed_key ) {
			$store->stored_value = self::canonical_serialized( self::KEY );
		}
		$store->autoload       = $autoload;
		$store->autoload_known = $autoload_known;
		match ( $fail_flag ) {
			'repair' => $store->fail_repair = true,
			'add'    => $store->fail_add    = true,
			'delete' => $store->fail_delete = true,
			default  => null,
		};
		$before = $store->stored_value;

		self::assert_throws(
			RuntimeException::class,
			static fn (): mixed => match ( $operation ) {
				'load_readonly'  => $store->load( false ),
				'load'           => $store->load(),
				'load_or_create' => $store->load_or_create(),
				'delete_exact'   => $store->delete_exact( self::KEY ),
				default          => null,
			},
			'Storage or autoload failure must fail closed: ' . $operation
		);
		self::assertSame( $before, $store->stored_value );
		if ( 'load_readonly' === $operation ) {
			self::assertSame( 0, $store->repair_calls );
			self::assertSame( 'on', $store->autoload );
		}
	}

	/** @return array<string, array{bool, string, bool, ?string, string}> */
	public static function fail_closed_store_operation_provider(): array {
		return array(
			'read-only load rejects autoloaded key' => array( true, 'on', true, null, 'load_readonly' ),
			'unverifiable autoload repair'          => array( true, 'on', true, 'repair', 'load' ),
			'missing autoload metadata'             => array( true, 'off', false, null, 'load' ),
			'failed creation without winner'        => array( false, 'off', true, 'add', 'load_or_create' ),
			'deletion storage failure'              => array( true, 'off', true, 'delete', 'delete_exact' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_direct_wpdb_storage_bypasses_option_apis_and_object_caches_and_distinguishes_read_failure_from_absence(): void {
		$database = self::bind_synthetic_database();
		$store    = new SiteKeyStore();

		// 1. Genuinely absent key returns null without writing to the database.
		self::assertNull( $store->load() );
		self::assertNull( $database->current_row() );

		// 2. First creation inserts non-autoloaded serialized array directly and flushes wpdb state.
		$created = $store->load_or_create();
		self::assertTrue( $created['created'] );
		self::assertSame( 32, strlen( $created['key'] ) );
		$created_row = $database->current_row();
		self::assertIsArray( $created_row );
		self::assertSame( self::canonical_serialized( $created['key'] ), $created_row['option_value'] );
		self::assertSame( 'off', $created_row['autoload'] );
		self::assertSame( '', $database->last_query );
		self::assertSame( array(), $database->last_result );
		self::assertGreaterThan( 0, $database->flushes );

		// 3. Transient database read failure throws instead of appearing absent or replacing the key.
		$database->fail_next_read = true;
		$read_failure             = self::assert_throws(
			RuntimeException::class,
			static fn (): array => $store->load_or_create(),
			'A failed database read must throw instead of treating the key as absent.'
		);
		self::assertStringContainsString( 'could not be read from the database', $read_failure->getMessage() );
		self::assertSame( $created_row, $database->current_row() );
		self::assertSame( 1, $database->insert_calls );

		// 4. Read failure signalled via last_error also fails closed without touching the stored key.
		$database->error_next_read = 'MySQL server has gone away';
		$error_failure             = self::assert_throws(
			RuntimeException::class,
			static fn (): ?string => $store->load( false ),
			'A database last_error must fail closed.'
		);
		self::assertStringContainsString( 'could not be read from the database', $error_failure->getMessage() );
		self::assertSame( $created_row, $database->current_row() );

		// 5. Legacy plain-base64 row upgrades atomically in-place without changing key bytes.
		$database->row = array(
			'option_value' => self::encode_key( self::WINNER ),
			'autoload'     => 'on',
		);
		self::assertSame( self::WINNER, $store->load() );
		$upgraded_row = $database->current_row();
		self::assertIsArray( $upgraded_row );
		self::assertSame( self::canonical_serialized( self::WINNER ), $upgraded_row['option_value'] );
		self::assertSame( 'off', $upgraded_row['autoload'] );
		self::assertSame( '', $database->last_query );
		self::assertSame( array(), $database->last_result );

		// 6. Exact deletion removes only matching key bytes and clears wpdb state.
		self::assertFalse( $store->delete_exact( self::KEY ) );
		self::assertNotNull( $database->current_row() );
		self::assertTrue( $store->delete_exact( self::WINNER ) );
		self::assertNull( $database->current_row() );
		self::assertNull( $store->load() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_direct_wpdb_queries_suppress_error_printing_and_scrub_savequeries_and_buffers_on_success_and_throw(): void {
		$database                    = self::bind_synthetic_database();
		$preexisting_query           = array( 'SELECT 1', 0.001, 'unrelated', 0.0, array() );
		$preexisting_ezsql           = array(
			'query'     => 'SELECT 1',
			'error_str' => 'unrelated error',
		);
		$database->queries           = array( $preexisting_query );
		$database->errors_suppressed = false;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- Verify $EZSQL_ERROR scrubbing preserves unrelated entries.
		$GLOBALS['EZSQL_ERROR'] = array( $preexisting_ezsql );

		$store           = new SiteKeyStore();
		$created         = $store->load_or_create();
		$encoded         = self::encode_key( $created['key'] );
		$assert_scrubbed = static function () use ( $database, $preexisting_query, $preexisting_ezsql, $encoded ): void {
			self::assertSame( array( $preexisting_query ), $database->queries );
			self::assertSame( array( $preexisting_ezsql ), $GLOBALS['EZSQL_ERROR'] );
			self::assertSame( '', $database->last_query );
			self::assertSame( '', $database->func_call );
			self::assertSame( array(), $database->last_result );
			self::assertSame( '', $database->last_error );
			self::assertSame( array(), $database->printed_errors );
			self::assertFalse( $database->errors_suppressed );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect serialized fixture diagnostics for key leakage.
			self::assertStringNotContainsString( $encoded, (string) json_encode( $database->queries ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect serialized fixture diagnostics for key leakage.
			self::assertStringNotContainsString( $encoded, (string) json_encode( $GLOBALS['EZSQL_ERROR'] ) );
		};

		$assert_scrubbed();

		// DB write error must never print SQL containing the key or leave it in SAVEQUERIES, func_call, or $EZSQL_ERROR.
		$database->fail_write_error = 'Duplicate or deadlocked key query';
		self::assert_throws(
			RuntimeException::class,
			static fn (): bool => $store->delete_exact( $created['key'] ),
			'A failing exact delete must throw.'
		);
		$assert_scrubbed();

		// A thrown query exception must still scrub SAVEQUERIES, $EZSQL_ERROR, func_call, last_query, last_result, and restore suppress_errors.
		$database->throw_next_query = true;
		$exception                  = self::assert_throws(
			RuntimeException::class,
			static fn (): bool => $store->delete_exact( $created['key'] ),
			'A thrown database query must propagate.'
		);
		self::assertSame( 'Synthetic driver failure.', $exception->getMessage() );
		$assert_scrubbed();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_binary_collation_predicates_prevent_case_colliding_base64_keys_from_matching_on_upgrade_or_delete(): void {
		$database = self::bind_synthetic_database();

		$key_a = self::WINNER;
		$b64_a = self::encode_key( $key_a );
		$b64_b = strtolower( $b64_a[0] ) === $b64_a[0]
			? strtoupper( $b64_a[0] ) . substr( $b64_a, 1 )
			: strtolower( $b64_a[0] ) . substr( $b64_a, 1 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the case-flipped canonical base64 into its distinct 32-byte key.
		$key_b = base64_decode( $b64_b, true );
		self::assertIsString( $key_b );
		self::assertSame( 32, strlen( $key_b ) );
		self::assertSame( 0, strcasecmp( $b64_a, $b64_b ) );
		self::assertFalse( hash_equals( $key_a, $key_b ) );

		$store = new SiteKeyStore();

		// 1. Legacy plain-base64 row must not be deleted by a case-colliding key.
		$database->row = array(
			'option_value' => $b64_a,
			'autoload'     => 'off',
		);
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
		self::assertSame( self::canonical_serialized( $key_a ), $database->current_row()['option_value'] ?? null );
		self::assertFalse( $store->delete_exact( $key_b ) );
		self::assertSame( self::canonical_serialized( $key_a ), $database->current_row()['option_value'] ?? null );

		// 4. Exact bytewise match deletes key_a cleanly.
		self::assertTrue( $store->delete_exact( $key_a ) );
		self::assertNull( $database->current_row() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_load_options_hook_upgrades_legacy_plain_key_before_all_settings_renders_and_fails_closed_on_get_listing(): void {
		require_once dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		if ( ! defined( 'ABSPATH' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Provide isolated ABSPATH for BoosterServiceProvider registration.
			define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		}

		$database      = self::bind_synthetic_database();
		$database->row = array(
			'option_value' => self::encode_key( self::KEY ),
			'autoload'     => 'on',
		);

		$container = new \RAN\Internal\CoreContainer();
		$runtime   = new \RAN\Booster( $container );
		( new \RAN\BoosterServiceProvider() )->register( $container, $runtime, new \stdClass(), 'ran-booster/ran-booster.php' );

		$load_callbacks = array_values(
			array_filter(
				$GLOBALS['ran_booster_bootstrap_actions'],
				static fn ( array $entry ): bool => 'load-options.php' === $entry['hook']
			)
		);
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

		// 1. Healthy DB: upgrades legacy plain-base64 key before All Settings queries wp_options, adds no query filter, and attaches save guards unconditionally.
		$get_filters = $dispatch( 'GET' );
		$upgraded    = $database->current_row();
		self::assertIsArray( $upgraded );
		self::assertSame( self::canonical_serialized( self::KEY ), $upgraded['option_value'] );
		self::assertSame( 'off', $upgraded['autoload'] );
		self::assertSame( array(), $database->queries );
		self::assertSame( '', $database->last_query );
		self::assertArrayNotHasKey( 'query', $get_filters );
		self::assertArrayHasKey( 'allowed_options', $get_filters );
		self::assertArrayHasKey( 'pre_update_option', $get_filters );

		// 2. Failed upgrade on GET wp-admin/options.php: registers a targeted query filter hiding only ran_booster_secrets_key_v1 from the All Settings listing.
		$database->row              = array(
			'option_value' => self::encode_key( self::KEY ),
			'autoload'     => 'off',
		);
		$database->fail_write_error = 'Read-only replica';
		$failed_get_filters         = $dispatch( 'GET' );
		self::assertCount( 1, $failed_get_filters['query'] ?? array() );
		$query_filter = $failed_get_filters['query'][0];
		self::assertSame(
			"SELECT * FROM wp_options WHERE option_name <> 'ran_booster_secrets_key_v1' ORDER BY option_name",
			$query_filter( 'SELECT * FROM wp_options ORDER BY option_name' )
		);
		self::assertSame(
			"SELECT option_value FROM wp_options WHERE option_name = 'blogname'",
			$query_filter( "SELECT option_value FROM wp_options WHERE option_name = 'blogname'" )
		);

		// 3. Failed upgrade on POST Settings API submission (action=update): skips the All Settings listing filter, but still attaches save guards.
		$database->fail_next_read = true;
		$post_filters             = $dispatch( 'POST', array(), array( 'action' => 'update' ) );
		self::assertArrayNotHasKey( 'query', $post_filters );
		self::assertArrayHasKey( 'allowed_options', $post_filters );
		self::assertArrayHasKey( 'pre_update_option', $post_filters );

		// 4. Stale All Settings POST opened before upgrade (including actions sanitized to 'update' and mixed/uppercase MySQL-collation option names) cannot overwrite the hardened site key while unrelated options remain writable.
		$database->fail_write_error = null;
		$database->row              = array(
			'option_value' => self::canonical_serialized( self::KEY ),
			'autoload'     => 'off',
		);
		$stale_posted_key           = self::encode_key( self::WINNER );
		$uppercase_key              = strtoupper( SiteKeyStore::OPTION_NAME );
		$mixed_case_key             = 'Ran_Booster_Secrets_Key_V1';
		$stale_post                 = array(
			'option_page'             => 'options',
			'page_options'            => 'blogname,' . SiteKeyStore::OPTION_NAME . ', ' . $uppercase_key . ' ,' . $mixed_case_key,
			'blogname'                => 'Updated Site Title',
			SiteKeyStore::OPTION_NAME => $stale_posted_key,
			$uppercase_key            => $stale_posted_key,
			$mixed_case_key           => $stale_posted_key,
		);
		foreach ( array( 'update', '<b>update</b>', "\x00update" ) as $requested_action ) {
			$filters_by_hook = $dispatch( 'POST', array( 'action' => $requested_action ), $stale_post );
			self::assertArrayNotHasKey( 'query', $filters_by_hook, $requested_action );
			self::assertArrayHasKey( 'allowed_options', $filters_by_hook, $requested_action );
			self::assertArrayHasKey( 'pre_update_option', $filters_by_hook, $requested_action );

			$filtered_allowed = $filters_by_hook['allowed_options'][0](
				array(
					'general' => array( 'blogname', SiteKeyStore::OPTION_NAME, ' ' . $uppercase_key . ' ', $mixed_case_key ),
					'options' => array( SiteKeyStore::OPTION_NAME, $uppercase_key ),
				)
			);
			self::assertSame(
				array(
					'general' => array( 'blogname' ),
					'options' => array(),
				),
				$filtered_allowed,
				$requested_action
			);

			// Simulate WordPress wp-admin/options.php's page_options update_option() loop against a MySQL-style case-insensitive wp_options table using pre_update_option.
			$options_table = array(
				'blogname'                => 'Original Site Title',
				SiteKeyStore::OPTION_NAME => array( 'key' => self::encode_key( self::KEY ) ),
			);
			$writes        = array();
			foreach ( explode( ',', $stale_post['page_options'] ) as $option_name ) {
				$option_name   = trim( $option_name );
				$canonical_key = strtolower( $option_name );
				$old_value     = $options_table[ $canonical_key ] ?? false;
				$new_value     = $stale_post[ $option_name ] ?? null;
				foreach ( $filters_by_hook['pre_update_option'] as $pre_update ) {
					$new_value = $pre_update( $new_value, $option_name, $old_value );
				}
				if ( $new_value === $old_value ) {
					continue;
				}
				$options_table[ $canonical_key ] = $new_value;
				$writes[]                        = $option_name;
			}
			self::assertSame( array( 'blogname' ), $writes, $requested_action );
			self::assertSame( 'Updated Site Title', $options_table['blogname'], $requested_action );
			self::assertSame( array( 'key' => self::encode_key( self::KEY ) ), $options_table[ SiteKeyStore::OPTION_NAME ], $requested_action );

			// When no site key exists yet ($old_value === false), pre_update_option still short-circuits update_option() before add_option() for any case/padding variant.
			foreach ( array( SiteKeyStore::OPTION_NAME, $uppercase_key, ' ' . $mixed_case_key . ' ' ) as $variant ) {
				self::assertFalse(
					$filters_by_hook['pre_update_option'][0]( $stale_posted_key, $variant, false ),
					$requested_action . ':' . $variant
				);
			}
		}

		// Booster's own SiteKeyStore direct SQL path remains completely unaffected.
		$store = new SiteKeyStore();
		self::assertSame( self::KEY, $store->load() );
		self::assertTrue( $store->delete_exact( self::KEY ) );
		self::assertNull( $database->current_row() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_transient_key_read_failure_and_mismatched_key_preserve_existing_key_and_encrypted_store(): void {
		$root     = self::create_temp_directory( 'ran-booster-key-custody' );
		$path     = $root . '/ran-booster-store.json';
		$database = self::bind_synthetic_database();

		try {
			$policies     = \RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create();
			$secrets      = new SecretsFile( $path, array(), $policies, new SiteKeyStore() );
			$metadata     = array(
				'label'         => 'Custody check',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => '' ),
			);
			$id           = $secrets->save_credential( 'gh', null, $metadata, 'ghp_' . str_repeat( 'a', 36 ) );
			$original_row = $database->row;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Snapshot exact ciphertext bytes before failure injection.
			$original_ciphertext = file_get_contents( $path );
			self::assertIsString( $original_ciphertext );

			// Transient DB read failure must propagate to caller and never generate, replace, or overwrite ciphertext.
			$database->fail_next_read = true;
			$write_failure            = self::assert_throws(
				SecretsStorageUnavailable::class,
				static fn (): string => $secrets->save_credential( 'gh', null, array_merge( $metadata, array( 'label' => 'Should fail' ) ), 'ghp_' . str_repeat( 'b', 36 ) ),
				'A transient key read failure must abort writes without mutating storage.'
			);
			self::assertSame( SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, $write_failure->reason() );
			self::assertSame( $original_row, $database->row );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact ciphertext bytes remain untouched.
			self::assertSame( $original_ciphertext, file_get_contents( $path ) );

			// Existing valid key that cannot decrypt the store must fail closed and preserve both halves.
			$database->row = array(
				'option_value' => self::canonical_serialized( self::WINNER ),
				'autoload'     => 'off',
			);
			$wrong_row     = $database->row;
			$read_failure  = self::assert_throws(
				SecretsStorageUnavailable::class,
				static fn (): ?array => $secrets->credential_material( 'gh', $id ),
				'A mismatched site key must fail authentication.'
			);
			self::assertSame( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, $read_failure->reason() );
			self::assertSame( $wrong_row, $database->row );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact ciphertext bytes remain untouched.
			self::assertSame( $original_ciphertext, file_get_contents( $path ) );
		} finally {
			self::remove_temp_directory( $root );
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class TestSiteKeyStore extends SiteKeyStore {

	public mixed $stored_value;
	public string $autoload           = 'off';
	public bool $autoload_known       = true;
	public string $generated_key      = SiteKeyStoreTest::KEY;
	public ?string $race_winner       = null;
	public bool $fail_add             = false;
	public bool $fail_repair          = false;
	public bool $fail_delete          = false;
	public int $add_calls             = 0;
	public int $repair_calls          = 0;
	public int $upgrade_calls         = 0;
	public int $cache_invalidations   = 0;
	public bool $stale_negative_cache = false;

	public function __construct() {
		parent::__construct();
		$this->stored_value = $this->missing_stored_value();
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

	protected function upgrade_stored_value(
		#[\SensitiveParameter] string $legacy_encoded,
		#[\SensitiveParameter] string $canonical_encoded
	): int {
		++$this->upgrade_calls;
		if ( $legacy_encoded !== $this->stored_value ) {
			return 0;
		}
		$this->stored_value = $canonical_encoded;

		return 1;
	}

	protected function delete_stored_value_exact(
		#[\SensitiveParameter] string $encoded,
		#[\SensitiveParameter] ?string $legacy_encoded = null
	): int|false {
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
		return $this->generated_key;
	}
}

/**
 * Models atomic add_option() visibility using a fully written temporary inode
 * and one atomic hard-link election.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class AtomicFileSiteKeyStore extends SiteKeyStore {

	public function __construct( private string $path ) {
		parent::__construct();
	}

	protected function read_stored_value(): mixed {
		if ( ! is_file( $this->path ) ) {
			return $this->missing_stored_value();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for the boundary assertion without WordPress filesystem indirection.
		return file_get_contents( $this->path );
	}

	protected function add_stored_value( #[\SensitiveParameter] string $encoded ): bool {
		$temporary = $this->path . '.candidate-' . bin2hex( random_bytes( 8 ) );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
			if ( strlen( $encoded ) !== file_put_contents( $temporary, $encoded, LOCK_EX )
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
				|| ! chmod( $temporary, 0600 )
			) {
				return false;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Losing the expected atomic election emits E_WARNING.
			return @link( $temporary, $this->path );
		} finally {
			if ( is_file( $temporary ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files created by this test.
				unlink( $temporary );
			}
		}
	}

	protected function read_autoload_value(): string {
		return 'off';
	}

	protected function invalidate_option_cache(): void {
	}
}

/**
 * Synthetic wpdb double exercising real SiteKeyStore SQL paths without WordPress globals.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class SyntheticOptionsDatabase {

	private const string SQL_STR = "'((?:\\\\.|[^'])*)'";
	private const string BIN_EQ  = "CAST\\(option_value AS BINARY\\) = CAST\\('((?:\\\\.|[^'])*)' AS BINARY\\)";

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

		if ( 1 === preg_match( '/^SELECT (option_value|autoload) FROM `wp_options` WHERE option_name = ' . self::SQL_STR . '$/', $query, $matches )
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
		) {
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
			$column            = $matches[1];
			$this->last_result = array( (object) array( $column => $this->row[ $column ] ) );

			return 1;
		}

		if ( null !== $this->fail_write_error ) {
			$this->last_error       = $this->fail_write_error;
			$this->fail_write_error = null;
			$this->record_query_error( $query, $this->last_error, true, true );

			return false;
		}

		if ( 1 === preg_match( '/^INSERT IGNORE INTO `wp_options` \(option_name, option_value, autoload\) VALUES \(' . self::SQL_STR . ', ' . self::SQL_STR . ', ' . self::SQL_STR . '\)$/', $query, $matches )
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] )
		) {
			++$this->insert_calls;
			if ( null !== $this->row ) {
				return 0;
			}
			$this->row = array(
				'option_value' => stripslashes( $matches[2] ),
				'autoload'     => stripslashes( $matches[3] ),
			);

			return 1;
		}

		if ( 1 === preg_match( '/^UPDATE `wp_options` SET autoload = ' . self::SQL_STR . ' WHERE option_name = ' . self::SQL_STR . '$/', $query, $matches )
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
		) {
			if ( null === $this->row ) {
				return 0;
			}
			$this->row['autoload'] = stripslashes( $matches[1] );

			return 1;
		}

		// Also simulate MySQL default case-insensitive collation when CAST(... AS BINARY) is omitted.
		$binary_update = 1 === preg_match( '/^UPDATE `wp_options` SET option_value = ' . self::SQL_STR . ' WHERE option_name = ' . self::SQL_STR . ' AND ' . self::BIN_EQ . '$/', $query, $matches );
		$ci_update     = ! $binary_update && 1 === preg_match( '/^UPDATE `wp_options` SET option_value = ' . self::SQL_STR . ' WHERE option_name = ' . self::SQL_STR . ' AND option_value = ' . self::SQL_STR . '$/', $query, $matches );
		if ( ( $binary_update || $ci_update ) && SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] ?? '' ) ) {
			if ( ! $this->matches_stored_value( array( stripslashes( $matches[3] ?? '' ) ), $ci_update ) || null === $this->row ) {
				return 0;
			}
			$this->row['option_value'] = stripslashes( $matches[1] ?? '' );

			return 1;
		}

		$binary_delete = 1 === preg_match( '/^DELETE FROM `wp_options` WHERE option_name = ' . self::SQL_STR . ' AND (?|\(' . self::BIN_EQ . ' OR ' . self::BIN_EQ . '\)|' . self::BIN_EQ . ')$/', $query, $matches );
		$ci_delete     = ! $binary_delete && 1 === preg_match( '/^DELETE FROM `wp_options` WHERE option_name = ' . self::SQL_STR . ' AND option_value IN \(' . self::SQL_STR . ', ' . self::SQL_STR . '\)$/', $query, $matches );
		if ( ( $binary_delete || $ci_delete ) && SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] ?? '' ) ) {
			$candidates = array_values( array_map( 'stripslashes', array_slice( $matches, 2 ) ) );
			if ( ! $this->matches_stored_value( $candidates, $ci_delete ) ) {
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
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate WordPress appending SQL errors to $EZSQL_ERROR before suppression check.
			$GLOBALS['EZSQL_ERROR'][] = array(
				'query'     => $query,
				'error_str' => $error,
			);
		}
		if ( $print_error && ! $this->errors_suppressed ) {
			$this->printed_errors[] = $error . ': ' . $query;
		}
	}
}
