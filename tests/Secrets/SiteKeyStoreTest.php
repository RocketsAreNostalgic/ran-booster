<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test doubles stay local to this focused persistence test and base64 inspects the defined key encoding.
// Native files model one atomic database option across forked processes.

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RuntimeException;

#[CoversClass( SiteKeyStore::class )]
final class SiteKeyStoreTest extends TestCase {

	public const KEY     = '12345678901234567890123456789012';
	private const WINNER = 'abcdefghijklmnopqrstuvwxyzABCDEF';

	private static function canonical_serialized( string $raw_key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
		return 'a:1:{s:3:"key";s:44:"' . base64_encode( $raw_key ) . '";}';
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

		$result = $store->load_or_create();

		self::assertSame( self::KEY, $result['key'] );
		self::assertTrue( $result['created'] );
		$expected = self::canonical_serialized( self::KEY );
		self::assertSame( $expected, $store->stored_value );
		// Matches PHP serialize(['key' => base64_encode(KEY)]) so wp-admin/options.php treats it as non-string SERIALIZED DATA.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Verify byte-exact compatibility with WordPress All Settings serialized-array detection.
		self::assertSame( serialize( array( 'key' => base64_encode( self::KEY ) ) ), $store->stored_value );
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

		$directory = sys_get_temp_dir() . '/ran-booster-key-race-' . bin2hex( random_bytes( 8 ) );
		$key_path  = $directory . '/option-value';
		$barrier   = $directory . '/start';
		$children  = array();
		$count     = 6;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );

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
						// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
						$payload = json_encode(
							array(
								// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
								'key'     => base64_encode( $result['key'] ),
								'created' => $result['created'],
							),
							JSON_THROW_ON_ERROR
						);
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
						file_put_contents( $directory . '/result-' . $index . '.json', $payload );
						exit( 0 );
					} catch ( \Throwable ) {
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
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			self::assertSame( 'a:1:{s:3:"key";s:44:"' . $results[0]['key'] . '";}', file_get_contents( $key_path ) );
		} finally {
			$paths = glob( $directory . '/*' );
			foreach ( false === $paths ? array() : $paths as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $path );
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
				rmdir( $directory );
			}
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
		$store = new TestSiteKeyStore();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Seed the pre-hardening plain base64 option format to verify seamless upgrade.
		$legacy              = base64_encode( self::KEY );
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

	public function test_exact_deletion_removes_legacy_plain_base64_key_before_upgrade(): void {
		$store = new TestSiteKeyStore();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Seed the pre-hardening plain base64 option format to verify uninstall cleanup.
		$store->stored_value = base64_encode( self::WINNER );

		self::assertFalse( $store->delete_exact( self::KEY ) );
		self::assertTrue( $store->delete_exact( self::WINNER ) );
		self::assertNull( $store->load() );
	}

	#[DataProvider( 'malformed_stored_key_provider' )]
	public function test_malformed_stored_keys_fail_closed_without_replacement( mixed $stored ): void {
		$store               = new TestSiteKeyStore();
		$store->stored_value = $stored;

		try {
			$store->load_or_create();
			self::fail( 'A malformed stored key must fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringNotContainsString( is_string( $stored ) ? $stored : 'sentinel', $exception->getMessage() );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- The trace is inspected only to prove key redaction.
			$trace_arguments = var_export( $exception->getTrace()[0]['args'] ?? array(), true );
			self::assertStringNotContainsString( is_string( $stored ) ? $stored : 'sentinel', $trace_arguments );
		}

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
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
			'unpadded base64'      => array( rtrim( base64_encode( self::KEY ), '=' ) ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
			'wrong decoded length' => array( base64_encode( 'too-short' ) ),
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

	public function test_read_only_load_rejects_autoloaded_key_without_repairing_it(): void {
		$store               = new TestSiteKeyStore();
		$store->stored_value = self::canonical_serialized( self::KEY );
		$store->autoload     = 'on';

		try {
			$store->load( false );
			self::fail( 'A read-only load must reject an autoloaded site key.' );
		} catch ( RuntimeException ) {
			self::assertSame( 0, $store->repair_calls );
			self::assertSame( 'on', $store->autoload );
		}
	}

	public function test_unverifiable_autoload_repair_fails_without_changing_the_key(): void {
		$store               = new TestSiteKeyStore();
		$store->stored_value = self::canonical_serialized( self::KEY );
		$store->autoload     = 'on';
		$store->fail_repair  = true;
		$before              = $store->stored_value;

		$this->expectException( RuntimeException::class );

		try {
			$store->load();
		} finally {
			self::assertSame( $before, $store->stored_value );
		}
	}

	public function test_missing_autoload_metadata_fails_closed(): void {
		$store                 = new TestSiteKeyStore();
		$store->stored_value   = self::canonical_serialized( self::KEY );
		$store->autoload_known = false;

		$this->expectException( RuntimeException::class );
		$store->load();
	}

	public function test_failed_creation_without_awinner_fails_closed(): void {
		$store                = new TestSiteKeyStore();
		$store->generated_key = self::KEY;
		$store->fail_add      = true;

		$this->expectException( RuntimeException::class );
		$store->load_or_create();
	}

	public function test_exact_deletion_cannot_remove_adifferent_key(): void {
		$store               = new TestSiteKeyStore();
		$store->stored_value = self::canonical_serialized( self::WINNER );

		self::assertFalse( $store->delete_exact( self::KEY ) );
		self::assertSame( self::canonical_serialized( self::WINNER ), $store->stored_value );
		self::assertSame( 0, $store->cache_invalidations );

		self::assertTrue( $store->delete_exact( self::WINNER ) );
		self::assertNull( $store->load() );
		self::assertSame( 1, $store->cache_invalidations );
	}

	public function test_deletion_storage_failure_does_not_claim_success(): void {
		$store               = new TestSiteKeyStore();
		$store->stored_value = self::canonical_serialized( self::KEY );
		$store->fail_delete  = true;

		$this->expectException( RuntimeException::class );
		$store->delete_exact( self::KEY );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_direct_wpdb_storage_bypasses_option_apis_and_object_caches_and_distinguishes_read_failure_from_absence(): void {
		$database = new SyntheticOptionsDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise real SiteKeyStore SQL paths against a focused in-memory wpdb double.
		$GLOBALS['wpdb'] = $database;

		$store = new SiteKeyStore();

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
		try {
			$store->load_or_create();
			self::fail( 'A failed database read must throw instead of treating the key as absent.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringContainsString( 'could not be read from the database', $exception->getMessage() );
		}
		self::assertSame( $created_row, $database->current_row() );
		self::assertSame( 1, $database->insert_calls );

		// 4. Read failure signalled via last_error also fails closed without touching the stored key.
		$database->error_next_read = 'MySQL server has gone away';
		try {
			$store->load( false );
			self::fail( 'A database last_error must fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringContainsString( 'could not be read from the database', $exception->getMessage() );
		}
		self::assertSame( $created_row, $database->current_row() );

		// 5. Legacy plain-base64 row upgrades atomically in-place without changing key bytes.
		$database->row = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Seed legacy plain base64 option format for direct wpdb upgrade verification.
			'option_value' => base64_encode( self::WINNER ),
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
		$database                    = new SyntheticOptionsDatabase();
		$preexisting_query           = array( 'SELECT 1', 0.001, 'unrelated', 0.0, array() );
		$preexisting_ezsql           = array(
			'query'     => 'SELECT 1',
			'error_str' => 'unrelated error',
		);
		$database->queries           = array( $preexisting_query );
		$database->errors_suppressed = false;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise real SiteKeyStore SQL hygiene against a focused wpdb double.
		$GLOBALS['wpdb'] = $database;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- Verify $EZSQL_ERROR scrubbing preserves unrelated entries.
		$GLOBALS['EZSQL_ERROR'] = array( $preexisting_ezsql );

		$store   = new SiteKeyStore();
		$created = $store->load_or_create();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Assert exact base64 key bytes do not remain in wpdb diagnostics.
		$encoded = base64_encode( $created['key'] );

		self::assertSame( array( $preexisting_query ), $database->queries );
		self::assertSame( array( $preexisting_ezsql ), $GLOBALS['EZSQL_ERROR'] );
		self::assertSame( '', $database->last_query );
		self::assertSame( '', $database->func_call );
		self::assertSame( array(), $database->last_result );
		self::assertSame( '', $database->last_error );
		self::assertSame( array(), $database->printed_errors );
		self::assertFalse( $database->errors_suppressed );

		// DB write error must never print SQL containing the key or leave it in SAVEQUERIES, func_call, or $EZSQL_ERROR.
		$database->fail_write_error = 'Duplicate or deadlocked key query';
		try {
			$store->delete_exact( $created['key'] );
			self::fail( 'A failing exact delete must throw.' );
		} catch ( RuntimeException ) {
			self::assertSame( array( $preexisting_query ), $database->queries );
			self::assertSame( array( $preexisting_ezsql ), $GLOBALS['EZSQL_ERROR'] );
			self::assertSame( '', $database->last_query );
			self::assertSame( '', $database->func_call );
			self::assertSame( '', $database->last_error );
			self::assertSame( array(), $database->printed_errors );
			self::assertFalse( $database->errors_suppressed );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect serialized fixture diagnostics for key leakage.
			self::assertStringNotContainsString( $encoded, (string) json_encode( $database->queries ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect serialized fixture diagnostics for key leakage.
			self::assertStringNotContainsString( $encoded, (string) json_encode( $GLOBALS['EZSQL_ERROR'] ) );
		}

		// A thrown query exception must still scrub SAVEQUERIES, $EZSQL_ERROR, func_call, last_query, last_result, and restore suppress_errors.
		$database->throw_next_query = true;
		try {
			$store->delete_exact( $created['key'] );
			self::fail( 'A thrown database query must propagate.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Synthetic driver failure.', $exception->getMessage() );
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
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_binary_collation_predicates_prevent_case_colliding_base64_keys_from_matching_on_upgrade_or_delete(): void {
		$database = new SyntheticOptionsDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise case-insensitive MySQL collation against real SiteKeyStore SQL predicates.
		$GLOBALS['wpdb'] = $database;

		$key_a = self::WINNER;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Construct two distinct 32-byte keys whose canonical base64 differs only in ASCII case.
		$b64_a = base64_encode( $key_a );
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

		$database      = new SyntheticOptionsDatabase();
		$database->row = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Seed legacy plain-base64 key option before wp-admin/options.php loads.
			'option_value' => base64_encode( self::KEY ),
			'autoload'     => 'on',
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind synthetic wpdb for real load-options.php hook execution.
		$GLOBALS['wpdb'] = $database;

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

		// 1. Healthy DB: upgrades legacy plain-base64 key before All Settings queries wp_options, adds no query filter, and still attaches the site-key save guards unconditionally.
		$_SERVER['REQUEST_METHOD']                = 'GET';
		$_REQUEST                                 = array();
		$_POST                                    = array();
		$GLOBALS['ran_booster_bootstrap_filters'] = array();
		( $load_callbacks[0]['callback'] )();

		$upgraded = $database->current_row();
		self::assertIsArray( $upgraded );
		self::assertSame( self::canonical_serialized( self::KEY ), $upgraded['option_value'] );
		self::assertSame( 'off', $upgraded['autoload'] );
		self::assertSame( array(), $database->queries );
		self::assertSame( '', $database->last_query );
		$get_filter_hooks = array_column( $GLOBALS['ran_booster_bootstrap_filters'], 'hook' );
		self::assertNotContains( 'query', $get_filter_hooks );
		self::assertContains( 'allowed_options', $get_filter_hooks );
		self::assertContains( 'pre_update_option', $get_filter_hooks );

		// 2. Failed upgrade on GET wp-admin/options.php: registers a targeted query filter hiding only ran_booster_secrets_key_v1 from the All Settings listing.
		$database->row                            = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Model a legacy key whose upgrade fails during GET wp-admin/options.php.
			'option_value' => base64_encode( self::KEY ),
			'autoload'     => 'off',
		);
		$database->fail_write_error               = 'Read-only replica';
		$GLOBALS['ran_booster_bootstrap_filters'] = array();
		( $load_callbacks[0]['callback'] )();

		$query_filters = array_values(
			array_filter(
				$GLOBALS['ran_booster_bootstrap_filters'],
				static fn ( array $entry ): bool => 'query' === $entry['hook']
			)
		);
		self::assertCount( 1, $query_filters );
		$filter = $query_filters[0]['callback'];
		self::assertSame(
			"SELECT * FROM wp_options WHERE option_name <> 'ran_booster_secrets_key_v1' ORDER BY option_name",
			$filter( 'SELECT * FROM wp_options ORDER BY option_name' )
		);
		self::assertSame(
			'SELECT option_value FROM wp_options WHERE option_name = \'blogname\'',
			$filter( 'SELECT option_value FROM wp_options WHERE option_name = \'blogname\'' )
		);

		// 3. Failed upgrade on POST Settings API submission (action=update): must not register the All Settings listing filter, but must register the site-key save guards.
		$_SERVER['REQUEST_METHOD']                = 'POST';
		$_REQUEST                                 = array();
		$_POST                                    = array( 'action' => 'update' );
		$database->fail_next_read                 = true;
		$GLOBALS['ran_booster_bootstrap_filters'] = array();
		( $load_callbacks[0]['callback'] )();

		$post_query_filters = array_values(
			array_filter(
				$GLOBALS['ran_booster_bootstrap_filters'],
				static fn ( array $entry ): bool => 'query' === $entry['hook']
			)
		);
		self::assertSame( array(), $post_query_filters );
		$post_filter_hooks = array_column( $GLOBALS['ran_booster_bootstrap_filters'], 'hook' );
		self::assertContains( 'allowed_options', $post_filter_hooks );
		self::assertContains( 'pre_update_option', $post_filter_hooks );

		// 4. Stale All Settings POST opened before upgrade (including actions that only become 'update' after WordPress's sanitize_text_field($_REQUEST['action']) routing and mixed/uppercase MySQL-collation option names) cannot overwrite the hardened site key while unrelated options remain writable.
		$database->fail_write_error = null;
		$database->row              = array(
			'option_value' => self::canonical_serialized( self::KEY ),
			'autoload'     => 'off',
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Simulate a stale All Settings POST trying to restore a legacy plain-base64 key value.
		$stale_posted_key = base64_encode( self::WINNER );
		$uppercase_key    = strtoupper( SiteKeyStore::OPTION_NAME );
		$mixed_case_key   = 'Ran_Booster_Secrets_Key_V1';
		$stale_post       = array(
			'option_page'             => 'options',
			'page_options'            => 'blogname,' . SiteKeyStore::OPTION_NAME . ', ' . $uppercase_key . ' ,' . $mixed_case_key,
			'blogname'                => 'Updated Site Title',
			SiteKeyStore::OPTION_NAME => $stale_posted_key,
			$uppercase_key            => $stale_posted_key,
			$mixed_case_key           => $stale_posted_key,
		);
		foreach ( array( 'update', '<b>update</b>', "\x00update" ) as $requested_action ) {
			$_SERVER['REQUEST_METHOD']                = 'POST';
			$_REQUEST                                 = array( 'action' => $requested_action );
			$_POST                                    = $stale_post;
			$GLOBALS['ran_booster_bootstrap_filters'] = array();
			( $load_callbacks[0]['callback'] )();

			$filters_by_hook = array();
			foreach ( $GLOBALS['ran_booster_bootstrap_filters'] as $entry ) {
				$filters_by_hook[ $entry['hook'] ][] = $entry['callback'];
			}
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
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Mirror get_option() returning the unserialized canonical array.
				SiteKeyStore::OPTION_NAME => array( 'key' => base64_encode( self::KEY ) ),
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
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Compare against the preserved canonical site-key array.
			self::assertSame( array( 'key' => base64_encode( self::KEY ) ), $options_table[ SiteKeyStore::OPTION_NAME ], $requested_action );

			// When no site key exists yet ($old_value === false), pre_update_option still short-circuits update_option() before add_option() for any case/padding variant.
			foreach ( array( SiteKeyStore::OPTION_NAME, $uppercase_key, ' ' . $mixed_case_key . ' ' ) as $variant ) {
				self::assertFalse(
					$filters_by_hook['pre_update_option'][0](
						$stale_posted_key,
						$variant,
						false
					),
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
		$root = sys_get_temp_dir() . '/ran-booster-key-custody-' . bin2hex( random_bytes( 8 ) );
		$path = $root . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable encrypted store fixture directory.
		self::assertTrue( mkdir( $root, 0700, true ) );

		$database = new SyntheticOptionsDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind synthetic wpdb for real SiteKeyStore + SecretsFile integration proof.
		$GLOBALS['wpdb'] = $database;

		try {
			$policies     = \RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create();
			$secrets      = new SecretsFile( $path, array(), $policies, new SiteKeyStore() );
			$id           = $secrets->save_credential(
				'gh',
				null,
				array(
					'label'         => 'Custody check',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				'ghp_' . str_repeat( 'a', 36 )
			);
			$original_row = $database->row;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Snapshot exact ciphertext bytes before failure injection.
			$original_ciphertext = file_get_contents( $path );
			self::assertIsString( $original_ciphertext );

			// Transient DB read failure must propagate to caller and never generate, replace, or overwrite ciphertext.
			$database->fail_next_read = true;
			try {
				$secrets->save_credential(
					'gh',
					null,
					array(
						'label'         => 'Should fail',
						'kind'          => 'classic',
						'configuration' => array( 'owner' => '' ),
					),
					'ghp_' . str_repeat( 'b', 36 )
				);
				self::fail( 'A transient key read failure must abort writes without mutating storage.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, $failure->reason() );
			}
			self::assertSame( $original_row, $database->row );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact ciphertext bytes remain untouched.
			self::assertSame( $original_ciphertext, file_get_contents( $path ) );

			// Existing valid key that cannot decrypt the store must fail closed and preserve both halves.
			$database->row = array(
				'option_value' => self::canonical_serialized( self::WINNER ),
				'autoload'     => 'off',
			);
			$wrong_row     = $database->row;
			try {
				$secrets->credential_material( 'gh', $id );
				self::fail( 'A mismatched site key must fail authentication.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, $failure->reason() );
			}
			self::assertSame( $wrong_row, $database->row );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact ciphertext bytes remain untouched.
			self::assertSame( $original_ciphertext, file_get_contents( $path ) );
		} finally {
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable fixture file.
					unlink( $file );
				}
			}
			if ( is_dir( $root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture directory.
				rmdir( $root );
			}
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
	public bool $fail_upgrade         = false;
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
		if ( $this->stale_negative_cache ) {
			return $this->missing_stored_value();
		}

		return $this->stored_value;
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
	): int|false {
		++$this->upgrade_calls;
		if ( $this->fail_upgrade ) {
			return false;
		}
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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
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
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $temporary );
			}
		}
	}

	protected function read_autoload_value(): string {
		return 'off';
	}

	protected function delete_stored_value_exact(
		#[\SensitiveParameter] string $encoded,
		#[\SensitiveParameter] ?string $legacy_encoded = null
	): int|false {
		$current = $this->read_stored_value();
		if ( $encoded !== $current && ( null === $legacy_encoded || $legacy_encoded !== $current ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		return unlink( $this->path ) ? 1 : false;
	}

	protected function invalidate_option_cache(): void {
	}
}

/**
 * Synthetic wpdb double exercising real SiteKeyStore SQL paths without WordPress globals.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class SyntheticOptionsDatabase {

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
			if ( is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate WordPress recording failing SQL into $EZSQL_ERROR before returning.
				$GLOBALS['EZSQL_ERROR'][] = array(
					'query'     => $query,
					'error_str' => 'Synthetic driver failure.',
				);
			}
			throw new RuntimeException( 'Synthetic driver failure.' );
		}

		if ( preg_match( '/^SELECT (option_value|autoload) FROM `wp_options` WHERE option_name = \'([^\']+)\'$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
		) {
			if ( $this->fail_next_read ) {
				$this->fail_next_read = false;

				return false;
			}
			if ( null !== $this->error_next_read ) {
				$this->last_error      = $this->error_next_read;
				$this->error_next_read = null;
				if ( ! $this->errors_suppressed ) {
					$this->printed_errors[] = $this->last_error . ': ' . $query;
				}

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
			if ( is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate WordPress appending SQL errors to $EZSQL_ERROR before suppression check.
				$GLOBALS['EZSQL_ERROR'][] = array(
					'query'     => $query,
					'error_str' => $this->last_error,
				);
			}
			if ( ! $this->errors_suppressed ) {
				$this->printed_errors[] = $this->last_error . ': ' . $query;
			}

			return false;
		}

		if ( preg_match( '/^INSERT IGNORE INTO `wp_options` \(option_name, option_value, autoload\) VALUES \(\'([^\']+)\', \'((?:\\\\.|[^\'])*)\', \'([^\']+)\'\)$/', $query, $matches ) === 1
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

		if ( preg_match( '/^UPDATE `wp_options` SET autoload = \'([^\']+)\' WHERE option_name = \'([^\']+)\'$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
		) {
			if ( null === $this->row ) {
				return 0;
			}
			$this->row['autoload'] = stripslashes( $matches[1] );

			return 1;
		}

		if ( preg_match( '/^UPDATE `wp_options` SET option_value = \'((?:\\\\.|[^\'])*)\' WHERE option_name = \'([^\']+)\' AND CAST\(option_value AS BINARY\) = CAST\(\'((?:\\\\.|[^\'])*)\' AS BINARY\)$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
		) {
			if ( null === $this->row || stripslashes( $matches[3] ) !== $this->row['option_value'] ) {
				return 0;
			}
			$this->row['option_value'] = stripslashes( $matches[1] );

			return 1;
		}

		// Simulate MySQL default case-insensitive collation when CAST(... AS BINARY) is omitted.
		if ( preg_match( '/^UPDATE `wp_options` SET option_value = \'((?:\\\\.|[^\'])*)\' WHERE option_name = \'([^\']+)\' AND option_value = \'((?:\\\\.|[^\'])*)\'$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
		) {
			if ( null === $this->row || 0 !== strcasecmp( stripslashes( $matches[3] ), $this->row['option_value'] ) ) {
				return 0;
			}
			$this->row['option_value'] = stripslashes( $matches[1] );

			return 1;
		}

		if ( preg_match( '/^DELETE FROM `wp_options` WHERE option_name = \'([^\']+)\' AND \(CAST\(option_value AS BINARY\) = CAST\(\'((?:\\\\.|[^\'])*)\' AS BINARY\) OR CAST\(option_value AS BINARY\) = CAST\(\'((?:\\\\.|[^\'])*)\' AS BINARY\)\)$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] )
		) {
			if ( null === $this->row ) {
				return 0;
			}
			$allowed = array( stripslashes( $matches[2] ), stripslashes( $matches[3] ) );
			if ( ! in_array( $this->row['option_value'], $allowed, true ) ) {
				return 0;
			}
			$this->row = null;

			return 1;
		}

		if ( preg_match( '/^DELETE FROM `wp_options` WHERE option_name = \'([^\']+)\' AND CAST\(option_value AS BINARY\) = CAST\(\'((?:\\\\.|[^\'])*)\' AS BINARY\)$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] )
		) {
			if ( null === $this->row || stripslashes( $matches[2] ) !== $this->row['option_value'] ) {
				return 0;
			}
			$this->row = null;

			return 1;
		}

		// Simulate MySQL default case-insensitive collation when CAST(... AS BINARY) is omitted.
		if ( preg_match( '/^DELETE FROM `wp_options` WHERE option_name = \'([^\']+)\' AND option_value IN \(\'((?:\\\\.|[^\'])*)\', \'((?:\\\\.|[^\'])*)\'\)$/', $query, $matches ) === 1
			&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] )
		) {
			if ( null === $this->row ) {
				return 0;
			}
			if ( 0 !== strcasecmp( stripslashes( $matches[2] ), $this->row['option_value'] )
				&& 0 !== strcasecmp( stripslashes( $matches[3] ), $this->row['option_value'] )
			) {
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
}
