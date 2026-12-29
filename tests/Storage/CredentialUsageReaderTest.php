<?php
/**
 * Unit tests for fail-closed credential usage reads and atomic credential reassignment.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryWpdb;
use RAN\Tests\Support\TempDirectoryTrait;
use RuntimeException;

require_once __DIR__ . '/StorageTestWpdb.php';

/** Verifies fail-closed credential usage queries, admission checks, and atomic reassignments. */
final class CredentialUsageReaderTest extends TestCase {
	use AssertsExceptions;
	use AssertsNoPhpWarnings;
	use TempDirectoryTrait;

	#[Before]
	#[After]
	protected function reset_storage_option_globals(): void {
		unset(
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_storage_test_schema_unset'],
			$GLOBALS['ran_booster_storage_test_option_read'],
			$GLOBALS['ran_booster_prospective_options']
		);
	}

	private function reader( \wpdb $database ): CredentialUsageReader {
		return new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( Database::class ) );
	}

	private static function row( string|int|bool $type, string $package ): object {
		return (object) array(
			'type'    => $type,
			'package' => $package,
		);
	}

	#[TestWith( array( '5.0.0', '!', 'Booster could not verify repository credential usage because database storage is unavailable.' ), 'unsupported database' )]
	#[TestWith( array( '8.4.6', '!', 'The repository credential identity is invalid.' ), 'invalid credential identity' )]
	#[TestWith( array( '8.4.6', 'profile_one', 'Booster could not verify repository credential usage.' ), 'non-wpdb connection' )]
	public function test_native_admission_follows_lifecycle_and_identity_validation_without_querying( string $server_version, string $credential, string $message ): void {
		$database = new class() {
			public int $queries = 0;

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				++$this->queries;
				return $query;
			}

			public function get_var( string $query ): int {
				unset( $query );
				++$this->queries;
				return 0;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				++$this->queries;
				return array();
			}
		};

		$lifecycle_database              = StorageTestWpdb::create();
		$lifecycle_database->server_info = $server_version;
		$reader                          = new CredentialUsageReader( $database, 'wp_ran_booster_packages', new Database( $lifecycle_database ) );

		self::assert_throws(
			RuntimeException::class,
			static fn () => $reader->read( 'gh', $credential ),
			'An undeclared connection must not admit a credential usage read.',
			$message
		);
		self::assertSame( 0, $database->queries );
	}

	public function test_declared_count_and_detail_reader_works_on_minimal_wpdb_double(): void {
		$database                     = new InMemoryWpdb();
		$database->handle_get_var     = static fn (): int => 1;
		$database->handle_get_results = static fn (): array => array( self::row( '1', 'missing/plugin.php' ) );

		self::assertSame(
			array(
				'total'    => 1,
				'packages' => array(
					array(
						'type'       => 'plugin',
						'identifier' => 'missing/plugin.php',
						'installed'  => false,
					),
				),
			),
			$this->reader( $database )->read( 'gh', 'profile_one' )
		);
	}

	public function test_returns_exact_total_and_bounded_display_safe_plugin_and_theme_rows_including_missing_packages(): void {
		$database        = new CredentialUsageDatabase();
		$database->count = '23';
		for ( $index = 0; $index < 20; ++$index ) {
			$database->rows[] = self::row(
				0 === $index % 2 ? '1' : 2,
				0 === $index % 2 ? 'missing/plugin-' . $index . '.php' : 'missing-theme-' . $index
			);
		}

		$usage = $this->reader( $database )->read( 'gh', 'profile_one' );

		self::assertSame( 23, $usage['total'] );
		self::assertCount( 20, $usage['packages'] );
		self::assertSame( array( 'plugin', 'theme' ), array_column( array_slice( $usage['packages'], 0, 2 ), 'type' ) );
		self::assertFalse( $usage['packages'][0]['installed'] );
		self::assertFalse( $usage['packages'][1]['installed'] );
		self::assertSame( array( 'wp_ran_booster_packages', 'gh', 'profile_one', 'gh', 'profile_one' ), $database->prepared[0]['arguments'] );
		self::assertSame( array( 'wp_ran_booster_packages', 'gh', 'profile_one', 'gh', 'profile_one', 20 ), $database->prepared[1]['arguments'] );
		self::assertStringContainsString( 'CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)', $database->prepared[0]['query'] );
		self::assertStringNotContainsString( ' BINARY ', $database->prepared[0]['query'] );
	}

	public function test_credential_id_rejects_trailing_newline_via_anchored_regex(): void {
		$database = new CredentialUsageDatabase();

		self::assert_throws(
			RuntimeException::class,
			fn () => $this->reader( $database )->read( 'gh', "profile_one\n" ),
			'A credential identity with a trailing newline must be rejected.',
			'The repository credential identity is invalid.'
		);
		self::assertSame( array(), $database->prepared );
	}

	public function test_credential_usage_matches_credential_ids_case_sensitively(): void {
		$stored     = array(
			array(
				'provider'      => 'gh',
				'credential_id' => 'CredA',
				'type'          => '1',
				'package'       => 'upper/plugin.php',
			),
			array(
				'provider'      => 'gh',
				'credential_id' => 'creda',
				'type'          => '1',
				'package'       => 'lower/plugin.php',
			),
		);
		$match_rows = static function ( string $query ) use ( $stored ): array {
			$binary = 1 === preg_match( "/CAST\\(provider AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\) AND CAST\\(credential_id AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $matches );
			if ( ! $binary ) {
				preg_match( "/provider = '([^']+)' AND credential_id = '([^']+)'/", $query, $matches );
			}
			$provider      = $matches[1] ?? '';
			$credential_id = $matches[2] ?? '';

			return array_values(
				array_filter(
					$stored,
					static fn ( array $row ): bool => $binary
						? $row['provider'] === $provider && $row['credential_id'] === $credential_id
						: 0 === strcasecmp( $row['provider'], $provider ) && 0 === strcasecmp( $row['credential_id'], $credential_id )
				)
			);
		};

		$database                     = new InMemoryWpdb();
		$database->handle_get_var     = static function ( string $query ) use ( $database, $match_rows ): int {
			$database->queries[] = $query;
			return count( $match_rows( $query ) );
		};
		$database->handle_get_results = static function ( string $query ) use ( $database, $match_rows ): array {
			$database->queries[] = $query;
			return array_map( static fn ( array $row ): object => self::row( $row['type'], $row['package'] ), $match_rows( $query ) );
		};

		$usage = $this->reader( $database )->read( 'gh', 'CredA' );

		self::assertSame( 1, $usage['total'] );
		self::assertSame( array( 'upper/plugin.php' ), array_column( $usage['packages'], 'identifier' ) );
		self::assertCount( 2, $database->queries );
		foreach ( $database->queries as $sql ) {
			self::assertStringContainsString( "CAST(provider AS BINARY) = CAST('gh' AS BINARY) AND CAST(credential_id AS BINARY) = CAST('CredA' AS BINARY)", $sql );
			self::assertStringNotContainsString( ' BINARY ', $sql );
		}
	}

	public function test_successful_empty_read_uses_one_exact_count_query(): void {
		$database = new CredentialUsageDatabase();
		$usage    = $this->reader( $database )->read( 'bb', 'profile_two' );

		self::assertSame(
			array(
				'total'    => 0,
				'packages' => array(),
			),
			$usage
		);
		self::assertCount( 1, $database->prepared );
	}

	/** @return array<string, array{mixed, list<object>}> */
	public static function malformed_results(): array {
		return array(
			'null count'                     => array( null, array() ),
			'boolean false count'            => array( false, array() ),
			'boolean true count'             => array( true, array() ),
			'noncanonical count 01'          => array( '01', array() ),
			'noncanonical count 00'          => array( '00', array() ),
			'spaced count'                   => array( ' 5 ', array() ),
			'plus-signed count'              => array( '+5', array() ),
			'negative-zero count'            => array( '-0', array() ),
			'negative int count'             => array( -1, array() ),
			'overflow count PHP_INT_MAX + 1' => array( '9223372036854775808', array() ),
			'overflow count 19 nines'        => array( '9999999999999999999', array() ),
			'boolean type'                   => array( '1', array( self::row( true, 'plugin/plugin.php' ) ) ),
			'unknown type'                   => array( '1', array( self::row( '3', 'plugin/plugin.php' ) ) ),
			'trimmed identity'               => array( '1', array( self::row( '1', ' plugin/plugin.php ' ) ) ),
		);
	}

	/** @param list<object> $rows Deliberately malformed database row properties. */
	#[DataProvider( 'malformed_results' )]
	public function test_malformed_database_results_fail_closed_without_leaking_values( mixed $count, array $rows ): void {
		$database        = new CredentialUsageDatabase();
		$database->count = $count;
		$database->rows  = $rows;

		self::assert_no_php_warnings(
			function () use ( $database ): void {
				$exception = self::assert_throws(
					RuntimeException::class,
					fn () => $this->reader( $database )->read( 'gh', 'canary_profile' ),
					'A malformed usage result must fail closed.',
					'Booster could not verify repository credential usage.'
				);
				self::assertStringNotContainsString( 'canary_profile', $exception->getMessage() );
			}
		);
	}

	public function test_count_private_accepts_canonical_boundaries_including_php_int_max(): void {
		$database = new CredentialUsageDatabase();
		$reader   = $this->reader( $database );

		self::assert_no_php_warnings(
			static function () use ( $database, $reader ): void {
				foreach ( array(
					array( '0', 0 ),
					array( '1', 1 ),
					array( (string) PHP_INT_MAX, PHP_INT_MAX ),
					array( PHP_INT_MAX, PHP_INT_MAX ),
				) as list( $raw, $expected ) ) {
					$database->private_count = $raw;
					self::assertSame( $expected, $reader->count_private( 'gh', 'profile_one' ) );
				}
			}
		);
	}

	public function test_database_failure_fails_closed_without_leaking_the_database_error(): void {
		$database             = new CredentialUsageDatabase();
		$database->last_error = 'secret-canary-database-error';

		$exception = self::assert_throws(
			RuntimeException::class,
			fn () => $this->reader( $database )->read( 'gh', 'profile_one' ),
			'A database error must fail closed.',
			'Booster could not verify repository credential usage.'
		);
		self::assertStringNotContainsString( $database->last_error, $exception->getMessage() );
	}

	public function test_unsafe_package_paths_remain_counted_but_never_become_installed_links(): void {
		$database        = new CredentialUsageDatabase();
		$database->count = '4';
		$database->rows  = array(
			self::row( '1', 'group/../escape.php' ),
			self::row( '1', '/absolute.php' ),
			self::row( '2', '.' ),
			self::row( '2', '..' ),
		);

		$usage = $this->reader( $database )->read( 'gh', 'profile_one' );

		self::assertSame( 4, $usage['total'] );
		self::assertSame( array( false, false, false, false ), array_column( $usage['packages'], 'installed' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_theme_is_installed_only_with_a_stylesheet_under_its_own_registered_root(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$base = $this->make_temp_dir( 'ran-booster-credential-usage-' );
		try {
			self::make_dir( $base . '/secondary/registered' );
			self::make_dir( $base . '/themes/empty' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable theme stylesheet.
			file_put_contents( $base . '/secondary/registered/style.css', '/* Theme Name: Registered */' );
			$GLOBALS['ran_booster_credential_usage_theme_roots'] = array(
				''           => $base . '/themes',
				'registered' => $base . '/secondary',
			);
			$database        = new CredentialUsageDatabase();
			$database->count = '2';
			$database->rows  = array( self::row( '2', 'empty' ), self::row( '2', 'registered' ) );
			$usage           = $this->reader( $database )->read( 'gh', 'profile_one' );
			self::assertSame( array( false, true ), array_column( $usage['packages'], 'installed' ) );
		} finally {
			unset( $GLOBALS['ran_booster_credential_usage_theme_roots'] );
		}
	}

	/** @param list<string> $arguments Expected update bindings in SQL order. */
	#[TestWith( array( 3, 'cred_new', '%s', array( 'wp_ran_booster_packages', 'cred_new', 'gh', 'cred_old', 'gh', 'cred_old' ) ), 'replacement credential' )]
	#[TestWith( array( 2, null, 'NULL', array( 'wp_ran_booster_packages', 'gh', 'cred_old', 'gh', 'cred_old' ) ), 'default public null' )]
	public function test_reassign_updates_all_matching_rows_atomically_and_verifies_zero_remaining(
		int $count,
		#[\SensitiveParameter] ?string $replacement,
		string $assignment,
		#[\SensitiveParameter] array $arguments
	): void {
		$database                = new CredentialUsageDatabase();
		$database->count         = (string) $count;
		$database->update_result = $count;

		self::assertSame( $count, $this->reader( $database )->reassign( 'gh', 'cred_old', $replacement ) );
		self::assertSame( '0', $database->count );
		self::assertSame(
			array(
				'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
				'START TRANSACTION',
				'UPDATE %i SET credential_id = ' . $assignment . ', source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)',
				'COMMIT',
			),
			$database->queries
		);
		self::assertSame( $arguments, $database->prepared[0]['arguments'] );
	}

	public function test_reassign_rejects_same_or_invalid_credential_ids_and_rolls_back_on_failure(): void {
		$database = new CredentialUsageDatabase();
		$reader   = $this->reader( $database );

		self::assert_throws(
			RuntimeException::class,
			static fn () => $reader->reassign( 'gh', 'cred_same', 'cred_same' ),
			'Reassigning to the same credential must fail.',
			'The replacement repository credential identity is invalid.'
		);
		self::assertSame( array(), $database->queries );

		$failure = 'Booster could not reassign connected packages to the replacement credential.';
		foreach ( array(
			array( 'UPDATE ', 0, '0', 'cred_new', $failure ),
			array( null, 1, '1', 'cred_new', 'Booster could not verify that connected packages were reassigned.' ),
			array( 'COMMIT', 2, '0', null, $failure ),
		) as [ $fail_on, $update_result, $post_count, $replacement, $message ] ) {
			$tx                    = new CredentialUsageDatabase();
			$tx->count             = '2';
			$tx->fail_query_on     = $fail_on;
			$tx->update_result     = $update_result;
			$tx->post_update_count = $post_count;

			self::assert_throws(
				RuntimeException::class,
				fn () => $this->reader( $tx )->reassign( 'gh', 'cred_old', $replacement ),
				'Failed reassignment must roll back.',
				$message
			);
			self::assertSame( 'ROLLBACK', end( $tx->queries ) );
		}
	}

	public function test_explicit_only_queries_and_reassignment_never_include_null_or_blank_credentials(): void {
		$database                    = new CredentialUsageDatabase();
		$database->count             = '1';
		$database->private_count     = '1';
		$database->rows              = array( self::row( '1', 'private/plugin.php' ) );
		$database->update_result     = 1;
		$database->post_update_count = '0';

		$reader = $this->reader( $database );
		$usage  = $reader->read( 'gh', 'sole_cred' );
		self::assertSame( 1, $usage['total'] );
		self::assertStringNotContainsString( 'credential_id IS NULL', $database->prepared[0]['query'] );
		self::assertStringContainsString( 'credential_id = %s', $database->prepared[0]['query'] );
		self::assertSame( 1, $reader->count_private( 'gh', 'sole_cred' ) );
		self::assertStringNotContainsString( 'credential_id IS NULL', $database->prepared[2]['query'] );
		self::assertSame( 1, $reader->reassign( 'gh', 'sole_cred', 'next_cred' ) );
		self::assertStringNotContainsString( 'credential_id IS NULL', $database->queries[2] );
		self::assertStringContainsString( 'credential_id = %s', $database->queries[2] );
	}
}
