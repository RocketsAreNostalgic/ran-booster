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
use PHPUnit\Framework\TestCase;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\CredentialUsageDatabase;
use RuntimeException;

require_once __DIR__ . '/StorageTestWpdb.php';

/** Verifies fail-closed credential usage queries, admission checks, and atomic reassignments. */
final class CredentialUsageReaderTest extends TestCase {
	use AssertsNoPhpWarnings;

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

	public function test_native_admission_follows_lifecycle_and_identity_validation_without_querying(): void {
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
		foreach ( array(
			array( '5.0.0', '!', 'Booster could not verify repository credential usage because database storage is unavailable.' ),
			array( '8.4.6', '!', 'The repository credential identity is invalid.' ),
			array( '8.4.6', 'profile_one', 'Booster could not verify repository credential usage.' ),
		) as [$server_version, $credential, $message] ) {
			$lifecycle_database              = StorageTestWpdb::create();
			$lifecycle_database->server_info = $server_version;
			$reader                          = new CredentialUsageReader( $database, 'wp_ran_booster_packages', new \RAN\Storage\Database( $lifecycle_database ) );
			try {
				$reader->read( 'gh', $credential );
				self::fail( 'An undeclared connection must not admit a credential usage read.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( $message, $exception->getMessage() );
			}
			self::assertSame( 0, $database->queries );
		}
	}

	public function test_declared_count_and_detail_reader_works_on_minimal_wpdb_double(): void {
		$database = new class() extends \wpdb {
			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				unset( $args );
				return (string) $query;
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): int {
				unset( $query, $x, $y );
				return 1;
			}

			/** @param string $query */
			public function query( $query ): int {
				unset( $query );
				return 1;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return array(
					(object) array(
						'type'    => '1',
						'package' => 'missing/plugin.php',
					),
				);
			}
		};
		$reader   = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );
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
			$reader->read( 'gh', 'profile_one' )
		);
	}

	public function test_returns_exact_total_and_bounded_display_safe_plugin_and_theme_rows_including_missing_packages(): void {
		$database        = new CredentialUsageDatabase();
		$database->count = '23';
		for ( $index = 0; $index < 20; ++$index ) {
			$database->rows[] = (object) array(
				'type'    => 0 === $index % 2 ? '1' : 2,
				'package' => 0 === $index % 2 ? 'missing/plugin-' . $index . '.php' : 'missing-theme-' . $index,
			);
		}

		$usage = ( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'gh', 'profile_one' );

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
		$reader   = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );

		try {
			$reader->read( 'gh', "profile_one\n" );
			self::fail( 'A credential identity with a trailing newline must be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'The repository credential identity is invalid.', $exception->getMessage() );
		}
		self::assertSame( array(), $database->prepared );
	}

	public function test_credential_usage_matches_credential_ids_case_sensitively(): void {
		$database = new class() extends \wpdb {
			/** @var list<array{provider: string, credential_id: string, type: string, package: string}> */
			public array $stored = array(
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

			/** @var list<string> */
			public array $queries = array();

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				$query = (string) $query;
				foreach ( $args as $argument ) {
					$query = (string) preg_replace_callback(
						'/%[dis]/',
						static fn ( array $matches ): string => '%i' === $matches[0]
							? '`' . (string) $argument . '`'
							: ( '%d' === $matches[0] ? (string) (int) $argument : "'" . addslashes( (string) $argument ) . "'" ),
						$query,
						1
					);
				}

				return $query;
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): int {
				unset( $x, $y );
				$sql             = (string) $query;
				$this->queries[] = $sql;

				return count( $this->matching_rows( $sql ) );
			}

			/** @param string $query */
			public function query( $query ): int {
				$this->queries[] = (string) $query;

				return 1;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $output );
				$sql             = (string) $query;
				$this->queries[] = $sql;

				return array_map(
					static fn ( array $row ): object => (object) array(
						'type'    => $row['type'],
						'package' => $row['package'],
					),
					$this->matching_rows( $sql )
				);
			}

			/** @return list<array{provider: string, credential_id: string, type: string, package: string}> */
			private function matching_rows( string $query ): array {
				$binary = 1 === preg_match( "/CAST\\(provider AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\) AND CAST\\(credential_id AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $matches );
				if ( ! $binary ) {
					preg_match( "/provider = '([^']+)' AND credential_id = '([^']+)'/", $query, $matches );
				}
				$provider      = $matches[1] ?? '';
				$credential_id = $matches[2] ?? '';

				return array_values(
					array_filter(
						$this->stored,
						static fn ( array $row ): bool => $binary
							? $row['provider'] === $provider && $row['credential_id'] === $credential_id
							: 0 === strcasecmp( $row['provider'], $provider ) && 0 === strcasecmp( $row['credential_id'], $credential_id )
					)
				);
			}
		};

		$usage = ( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'gh', 'CredA' );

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
		$usage    = ( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'bb', 'profile_two' );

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
			'boolean type'                   => array(
				'1',
				array(
					(object) array(
						'type'    => true,
						'package' => 'plugin/plugin.php',
					),
				),
			),
			'unknown type'                   => array(
				'1',
				array(
					(object) array(
						'type'    => '3',
						'package' => 'plugin/plugin.php',
					),
				),
			),
			'trimmed identity'               => array(
				'1',
				array(
					(object) array(
						'type'    => '1',
						'package' => ' plugin/plugin.php ',
					),
				),
			),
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
				try {
					( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'gh', 'canary_profile' );
					self::fail( 'A malformed usage result must fail closed.' );
				} catch ( RuntimeException $exception ) {
					self::assertSame( 'Booster could not verify repository credential usage.', $exception->getMessage() );
					self::assertStringNotContainsString( 'canary_profile', $exception->getMessage() );
				}
			}
		);
	}

	public function test_count_private_accepts_canonical_boundaries_including_php_int_max(): void {
		$database = new CredentialUsageDatabase();
		$reader   = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );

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

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Booster could not verify repository credential usage.' );
		( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'gh', 'profile_one' );
	}

	public function test_unsafe_package_paths_remain_counted_but_never_become_installed_links(): void {
		$database        = new CredentialUsageDatabase();
		$database->count = '4';
		$database->rows  = array(
			(object) array(
				'type'    => '1',
				'package' => 'group/../escape.php',
			),
			(object) array(
				'type'    => '1',
				'package' => '/absolute.php',
			),
			(object) array(
				'type'    => '2',
				'package' => '.',
			),
			(object) array(
				'type'    => '2',
				'package' => '..',
			),
		);

		$usage = ( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'gh', 'profile_one' );

		self::assertSame( 4, $usage['total'] );
		self::assertSame( array( false, false, false, false ), array_column( $usage['packages'], 'installed' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_theme_is_installed_only_with_a_stylesheet_under_its_own_registered_root(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$base = sys_get_temp_dir() . '/ran-booster-credential-usage-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable default and secondary theme roots.
		mkdir( $base . '/secondary/registered', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable default and secondary theme roots.
		mkdir( $base . '/themes/empty', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable theme stylesheet.
		file_put_contents( $base . '/secondary/registered/style.css', '/* Theme Name: Registered */' );
		$GLOBALS['ran_booster_credential_usage_theme_roots'] = array(
			''           => $base . '/themes',
			'registered' => $base . '/secondary',
		);
		$database        = new CredentialUsageDatabase();
		$database->count = '2';
		$database->rows  = array(
			(object) array(
				'type'    => '2',
				'package' => 'empty',
			),
			(object) array(
				'type'    => '2',
				'package' => 'registered',
			),
		);
		try {
			$usage = ( new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ) )->read( 'gh', 'profile_one' );
			self::assertSame( array( false, true ), array_column( $usage['packages'], 'installed' ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable test-owned stylesheet.
			unlink( $base . '/secondary/registered/style.css' );
			foreach ( array( '/secondary/registered', '/secondary', '/themes/empty', '/themes', '' ) as $directory ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable test-owned directories.
				rmdir( $base . $directory );
			}
		}
	}

	public function test_reassign_updates_all_matching_rows_atomically_and_verifies_zero_remaining(): void {
		$database                = new CredentialUsageDatabase();
		$database->count         = '3';
		$database->update_result = 3;
		$reader                  = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );

		$updated = $reader->reassign( 'gh', 'cred_old', 'cred_new' );

		self::assertSame( 3, $updated );
		self::assertSame( '0', $database->count );
		self::assertSame(
			array(
				'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
				'START TRANSACTION',
				'UPDATE %i SET credential_id = %s, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)',
				'COMMIT',
			),
			$database->queries
		);
		self::assertSame(
			array( 'wp_ran_booster_packages', 'cred_new', 'gh', 'cred_old', 'gh', 'cred_old' ),
			$database->prepared[0]['arguments']
		);
	}

	public function test_reassign_to_default_public_clears_credential_id_and_advances_source_revision(): void {
		$database                = new CredentialUsageDatabase();
		$database->count         = '2';
		$database->update_result = 2;
		$reader                  = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );

		$updated = $reader->reassign( 'gh', 'cred_old', null );

		self::assertSame( 2, $updated );
		self::assertSame( '0', $database->count );
		self::assertSame(
			array(
				'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
				'START TRANSACTION',
				'UPDATE %i SET credential_id = NULL, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)',
				'COMMIT',
			),
			$database->queries
		);
		self::assertSame(
			array( 'wp_ran_booster_packages', 'gh', 'cred_old', 'gh', 'cred_old' ),
			$database->prepared[0]['arguments']
		);
	}

	public function test_reassign_rejects_same_or_invalid_credential_ids_and_rolls_back_on_failure(): void {
		$database = new CredentialUsageDatabase();
		$reader   = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );

		try {
			$reader->reassign( 'gh', 'cred_same', 'cred_same' );
			self::fail( 'Reassigning to the same credential must fail.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'The replacement repository credential identity is invalid.', $exception->getMessage() );
		}
		self::assertSame( array(), $database->queries );

		$database->count         = '2';
		$database->fail_query_on = 'UPDATE ';
		try {
			$reader->reassign( 'gh', 'cred_old', 'cred_new' );
			self::fail( 'A failed UPDATE must roll back.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Booster could not reassign connected packages to the replacement credential.', $exception->getMessage() );
		}
		self::assertSame( 'ROLLBACK', end( $database->queries ) );

		// Non-zero remaining count after UPDATE must trigger ROLLBACK.
		$remaining_db                    = new CredentialUsageDatabase();
		$remaining_db->count             = '2';
		$remaining_db->update_result     = 1;
		$remaining_db->post_update_count = '1';
		$remaining_reader                = new CredentialUsageReader( $remaining_db, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );
		try {
			$remaining_reader->reassign( 'gh', 'cred_old', 'cred_new' );
			self::fail( 'Remaining references after UPDATE must roll back.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Booster could not verify that connected packages were reassigned.', $exception->getMessage() );
		}
		self::assertSame( 'ROLLBACK', end( $remaining_db->queries ) );

		// Failed COMMIT must trigger ROLLBACK.
		$commit_fail_db                = new CredentialUsageDatabase();
		$commit_fail_db->count         = '2';
		$commit_fail_db->update_result = 2;
		$commit_fail_db->fail_query_on = 'COMMIT';
		$commit_fail_reader            = new CredentialUsageReader( $commit_fail_db, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );
		try {
			$commit_fail_reader->reassign( 'gh', 'cred_old', null );
			self::fail( 'A failed COMMIT must roll back.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Booster could not reassign connected packages to the replacement credential.', $exception->getMessage() );
		}
		self::assertSame( 'ROLLBACK', end( $commit_fail_db->queries ) );
	}

	public function test_explicit_only_queries_and_reassignment_never_include_null_or_blank_credentials(): void {
		$database                    = new CredentialUsageDatabase();
		$database->count             = '1';
		$database->private_count     = '1';
		$database->rows              = array(
			(object) array(
				'type'    => '1',
				'package' => 'private/plugin.php',
			),
		);
		$database->update_result     = 1;
		$database->post_update_count = '0';

		$reader = new CredentialUsageReader( $database, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );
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
