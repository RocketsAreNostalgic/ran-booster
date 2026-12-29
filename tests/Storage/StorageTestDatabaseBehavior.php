<?php
/**
 * In-memory wpdb simulation behavior shared by storage and lifecycle unit tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

/** Simulates WordPress wpdb schema, transaction, option, and package-table queries in memory. */
trait StorageTestDatabaseBehavior {

	public string $prefix                            = 'wp_';
	public string $base_prefix                       = 'wp_';
	public string $options                           = 'wp_options';
	public ?string $general_settings_value           = null;
	public bool $fail_general_settings_write         = false;
	public string $last_error                        = '';
	public ?string $presentation_value               = null;
	public ?string $presentation_concurrent_value    = null;
	public bool $fresh_option_read_failure           = false;
	private ?string $presentation_before_transaction = null;

	/** @var list<string> */
	public array $schemas = array();
	/**
	 * @var array<string, array{
	 *     engine: string,
	 *     columns: array<string, string>,
	 *     columnMetadata: array<string, array{nullable: bool, default: ?string, extra: string}>,
	 *     indexes: array<string, array{unique: bool, columns: list<string>, prefixes: list<?int>}>
	 * }>
	 */
	public array $schema_tables            = array();
	public string $schema_engine           = 'InnoDB';
	public string $options_engine          = 'InnoDB';
	public ?string $stored_options_table   = null;
	public string $server_info             = '8.4.6';
	public string $database_name           = 'test_db';
	public ?\Closure $before_database_read = null;
	public string $innodb_support          = 'DEFAULT';
	public ?string $innodb_transactions    = 'YES';
	public ?string $live_version           = null;
	public ?string $live_version_comment   = 'MySQL Community Server - GPL';
	/** @var list<object>|null */
	public ?array $live_version_rows               = null;
	public bool $fail_live_version_probe           = false;
	public bool $fail_engines_probe                = false;
	public mixed $dbh                              = null;
	public int|string|null $read_connection_id     = 41;
	public string $probe_write_error               = '';
	public bool $swap_probe_handle                 = false;
	private ?int $session_probe                    = null;
	public ?object $forced_table_status            = null;
	public bool $lazy_server_info                  = false;
	public bool $lazy_server_info_throws           = false;
	private bool $connection_warmed                = false;
	public int|string|null $lower_case_table_names = 0;
	public mixed $lower_case_table_names_raw       = false;
	public bool $fail_lower_case_table_names       = false;
	public bool $errors_suppressed                 = false;
	public ?bool $lower_case_read_suppressed       = null;
	public bool $case_insensitive_show_tables      = false;
	public int $capability_reads                   = 0;

	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $read_queries = array();
	/** @var list<string> */
	public array $statement_log            = array();
	public bool $in_transaction            = false;
	public ?string $query_failure_contains = null;

	/** @var array<int, mixed> */
	public array $rows = array();

	/** @var list<mixed> */
	public array $inserts = array();

	/** @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
	public array $updates = array();

	/** @var list<array{0: string, 1: array<string, mixed>}> */
	public array $deletes = array();

	/** @var mixed */
	public $row                          = null;
	public int|false|null $insert_result = null;
	/** @var array<string, mixed>|null */
	public ?array $insert_race_row               = null;
	public int|false|null $update_result         = null;
	public ?int $fail_update_number              = null;
	public int|false|null $delete_result         = null;
	public bool|\Throwable|null $read_failure    = false;
	public ?int $successful_reads_before_failure = null;
	public bool $apply_writes                    = true;
	public bool $fail_commit                     = false;
	public ?\Closure $before_commit              = null;
	public bool $coerce_private_as_mysql_tinyint = false;
	/** @var array<int, mixed>|null */
	private ?array $transaction_rows                    = null;
	private ?string $transaction_general_settings_value = null;
	private int $update_calls                           = 0;
	/** @var list<mixed>|null */
	public ?array $forced_results = null;

	/** @var (\Closure(string, \Closure): (int|false))|null */
	public ?\Closure $on_query = null;

	/** @var (\Closure(string, \Closure): (int|string|null))|null */
	public ?\Closure $on_get_var = null;

	/** @var (\Closure(string, \Closure): ?object)|null */
	public ?\Closure $on_get_row = null;

	/** @var (\Closure(string, \Closure): ?array<array-key, mixed>)|null */
	public ?\Closure $on_get_results = null;

	/** @return list<array<string, mixed>> */
	public function stored_rows(): array {
		return array_values( array_filter( $this->rows, 'is_array' ) );
	}

	/** @return string */
	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	/** @return string */
	public function db_server_info() {
		if ( ! $this->connection_warmed ) {
			if ( $this->lazy_server_info_throws ) {
				throw new \TypeError( 'mysqli_get_server_info(): Argument #1 ($mysql) must be of type mysqli, null given' );
			}
			if ( $this->lazy_server_info ) {
				return '';
			}
		}

		return $this->server_info;
	}

	/**
	 * @param string $query
	 * @return string
	 */
	public function remove_placeholder_escape( $query ) {
		return (string) $query;
	}

	/**
	 * @param string $name
	 * @return mixed
	 */
	public function __get( $name ) {
		return property_exists( $this, (string) $name ) ? $this->{$name} : null;
	}

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 * @return mixed
	 */
	public function prepare( $query, ...$arguments ) {
		$query = (string) $query;
		foreach ( $arguments as $argument ) {
			$query = (string) preg_replace_callback(
				'/%[dis]/',
				static fn ( array $matches ): string => match ( $matches[0] ) {
					'%i'    => '`' . str_replace( '`', '``', (string) $argument ) . '`',
					'%d'    => (string) (int) $argument,
					default => "'" . addslashes( (string) $argument ) . "'",
				},
				$query,
				1
			);
		}

		return $query;
	}

	/**
	 * @param string $value
	 * @return string
	 */
	public function esc_like( $value ) {
		return addcslashes( (string) $value, '_%\\' );
	}

	/**
	 * @param string $query
	 * @return mixed
	 */
	public function query( $query ) {
		$query = (string) $query;
		if ( null !== $this->on_query ) {
			$hook           = $this->on_query;
			$this->on_query = null;
			try {
				return $hook( $query, fn ( string $sql ): int|false => $this->query( $sql ) );
			} finally {
				$this->on_query = $hook;
			}
		}
		$this->queries[]       = $query;
		$this->statement_log[] = 'query: ' . $query;
		if ( null !== $this->query_failure_contains && str_contains( $query, $this->query_failure_contains ) ) {
			return false;
		}
		if ( 'SET @ran_booster_probe := CONNECTION_ID()' === $query ) {
			$this->connection_warmed = true;
			$this->session_probe     = 41;
			$this->last_error        = $this->probe_write_error;
			return 0;
		}
		if ( 'SET @ran_booster_probe := NULL' === $query ) {
			$this->session_probe = null;
			return 0;
		}
		if ( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' === $query
			|| str_starts_with( $query, 'SAVEPOINT ' )
			|| str_starts_with( $query, 'RELEASE SAVEPOINT ' )
		) {
			return 1;
		}
		if ( 'START TRANSACTION' === $query ) {
			$this->in_transaction                     = true;
			$this->transaction_rows                   = $this->rows;
			$this->transaction_general_settings_value = $this->general_settings_value;
			$this->presentation_before_transaction    = $this->presentation_value;
			return 1;
		}
		if ( 'COMMIT' === $query ) {
			if ( null !== $this->before_commit ) {
				( $this->before_commit )();
			}
			if ( $this->fail_commit ) {
				return false;
			}
			$this->in_transaction                     = false;
			$this->transaction_rows                   = null;
			$this->transaction_general_settings_value = null;
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			$this->presentation_value = $this->presentation_before_transaction;
			if ( null !== $this->transaction_rows ) {
				$this->rows                   = $this->transaction_rows;
				$this->general_settings_value = $this->transaction_general_settings_value;
			}
			$this->in_transaction                     = false;
			$this->transaction_rows                   = null;
			$this->transaction_general_settings_value = null;
			return 1;
		}
		if ( str_starts_with( $query, 'UPDATE `wp_options` SET option_value' ) && str_contains( $query, 'ran_booster_overview_presentation' ) ) {
			if ( null !== $this->presentation_concurrent_value ) {
				$this->presentation_value            = $this->presentation_concurrent_value;
				$this->presentation_concurrent_value = null;
			}
			if ( 'automatic' !== $this->presentation_value ) {
				return 0;
			}
			$this->presentation_value = 'dashboard';
			return 1;
		}
		if ( str_starts_with( $query, 'UPDATE' ) && str_contains( $query, 'ran_booster_general_settings' ) ) {
			if ( $this->fail_general_settings_write ) {
				return false;
			}
			$new_start       = strlen( "UPDATE `wp_options` SET option_value = '" );
			$new_end         = strpos( $query, "', autoload = 'off'" );
			$expected_marker = "CAST(option_value AS BINARY) = CAST('";
			$expected_start  = strrpos( $query, $expected_marker );
			if ( false === $new_end || false === $expected_start || null === $this->general_settings_value ) {
				return 0;
			}
			$expected = substr( $query, $expected_start + strlen( $expected_marker ), -strlen( "' AS BINARY)" ) );
			if ( ! hash_equals( $this->general_settings_value, stripslashes( $expected ) ) ) {
				return 0;
			}
			$this->general_settings_value = stripslashes( substr( $query, $new_start, $new_end - $new_start ) );
			return 1;
		}
		if ( 1 === preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`$/', $query, $matches ) ) {
			unset( $this->schema_tables[ $matches[1] ] );
			return 1;
		}
		if ( 1 === preg_match( '/^ALTER TABLE `([^`]+)`\s+(.+)$/s', $query, $matches )
			&& isset( $this->schema_tables[ $matches[1] ] )
		) {
			$this->apply_alter_table( $matches[1], $matches[2] );
			return 1;
		}
		if ( 1 === preg_match( "/^UPDATE `[^`]+` SET adoption_token = '([^']+)' WHERE id = '([0-9]+)' AND adoption_token IS NULL AND CAST\\(provider AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\) AND CAST\\(provider_repository_id AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)$/", $query, $matches ) ) {
			return $this->update(
				'wp_ran_booster_packages',
				array( 'adoption_token' => stripslashes( $matches[1] ) ),
				array(
					'id'                     => $matches[2],
					'adoption_token'         => null,
					'provider'               => stripslashes( $matches[3] ),
					'provider_repository_id' => stripslashes( $matches[4] ),
				)
			);
		}
		if ( 1 === preg_match( "/^DELETE FROM (?:`[^`]+`\.)?`[^`]+` WHERE id = '([0-9]+)' AND package_type = ([12]) AND package = '([^']+)' AND CAST\\(package AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\) AND CAST\\(adoption_token AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)$/", $query, $matches ) && $matches[3] === $matches[4] ) {
			return $this->delete(
				'wp_ran_booster_packages',
				array(
					'id'             => $matches[1],
					'package_type'   => $matches[2],
					'package'        => stripslashes( $matches[3] ),
					'adoption_token' => stripslashes( $matches[5] ),
				)
			);
		}
		if ( 1 === preg_match( "/^INSERT INTO `wp_options` \(option_name, option_value, autoload\) VALUES \('ran_booster_general_settings', '(.*)', 'off'\)$/", $query, $matches ) ) {
			if ( null !== $this->general_settings_value ) {
				return 0;
			}
			$this->general_settings_value = stripslashes( $matches[1] );
			return 1;
		}
		return 0;
	}

	/**
	 * @param bool $suppress
	 * @return bool
	 */
	public function suppress_errors( $suppress = true ) {
		$previous                = $this->errors_suppressed;
		$this->errors_suppressed = (bool) $suppress;
		return $previous;
	}

	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 * @return mixed
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ) {
		unset( $x, $y );
		$query = (string) $query;
		if ( null !== $this->on_get_var ) {
			$hook             = $this->on_get_var;
			$this->on_get_var = null;
			try {
				return $hook( $query, fn ( string $sql ): int|string|null => $this->get_var( $sql ) );
			} finally {
				$this->on_get_var = $hook;
			}
		}
		if ( true === $this->read_failure ) {
			$this->last_error = 'database details must not escape';
			return null;
		}
		if ( 'SELECT @@lower_case_table_names' === $query ) {
			$this->lower_case_read_suppressed = $this->errors_suppressed;
			if ( $this->fail_lower_case_table_names ) {
				$this->last_error = 'database details must not escape';
				return null;
			}
			if ( false !== $this->lower_case_table_names_raw ) {
				return is_int( $this->lower_case_table_names_raw ) || is_string( $this->lower_case_table_names_raw )
					? $this->lower_case_table_names_raw
					: null;
			}
			return (string) $this->lower_case_table_names;
		}
		if ( 1 === preg_match( '/^SELECT option_name FROM `[^`]+` WHERE option_name LIKE/', $query ) ) {
			if ( $this->fresh_option_read_failure ) {
				$this->last_error = 'database details must not escape';
				return null;
			}
			preg_match_all( "/AND option_name NOT LIKE '([^']+)%'/", $query, $excluded_matches );
			$excluded_prefixes = array_map(
				static fn ( string $pattern ): string => str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), stripslashes( $pattern ) ),
				$excluded_matches[1]
			);
			foreach ( array_keys( $GLOBALS['ran_booster_storage_test_options'] ) as $name ) {
				if ( ! is_string( $name ) || ! str_starts_with( $name, 'ran_booster_' ) ) {
					continue;
				}
				$excluded = false;
				foreach ( $excluded_prefixes as $prefix ) {
					if ( str_starts_with( $name, $prefix ) ) {
						$excluded = true;
						break;
					}
				}
				if ( ! $excluded ) {
					return $name;
				}
			}
			return null;
		}
		if ( str_starts_with( $query, 'SELECT option_value FROM' ) && str_contains( $query, 'ran_booster_general_settings' ) ) {
			return $this->general_settings_value;
		}
		if ( 1 === preg_match( "/^SELECT adoption_token FROM `[^`]+` WHERE id = '([0-9]+)'$/", $query, $matches ) ) {
			foreach ( $this->rows as $row ) {
				if ( (string) ( $row['id'] ?? '' ) === $matches[1] ) {
					return is_string( $row['adoption_token'] ?? null ) ? $row['adoption_token'] : null;
				}
			}
			return null;
		}
		if ( 1 === preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $query, $matches ) ) {
			$table = stripslashes( str_replace( array( '\\_', '\\%' ), array( '_', '%' ), $matches[1] ) );
			return $this->resolve_schema_table( $table, $this->case_insensitive_show_tables );
		}

		return 0;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 * @return mixed
	 */
	public function insert( $table, $data, $format = null ) {
		unset( $format );
		$table                 = (string) $table;
		$this->inserts[]       = array( $table, $data );
		$this->statement_log[] = 'insert: ' . $table;
		if ( null !== $this->insert_race_row ) {
			// A concurrent session committed this row: inside an open SERIALIZABLE transaction it stays hidden from stale snapshots until ROLLBACK.
			if ( null !== $this->transaction_rows ) {
				$this->transaction_rows[] = $this->insert_race_row;
			} else {
				$this->rows[] = $this->insert_race_row;
			}
			$this->insert_race_row = null;
		}

		if ( ! $this->apply_writes || ( null !== $this->insert_result && $this->insert_result <= 0 ) ) {
			return $this->insert_result ?? 0;
		}

		$stored_data       = $this->coerce_private( $data );
		$stored_data['id'] = count( $this->rows ) + 1;
		$this->rows[]      = $stored_data;

		return $this->insert_result ?? 1;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string, mixed>      $where
	 * @param array<string>|string|null $format
	 * @param array<string>|string|null $where_format
	 * @return mixed
	 */
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		unset( $format, $where_format );
		$table = (string) $table;
		++$this->update_calls;
		$this->updates[] = array( $table, $data, $where );

		if ( $this->update_calls === $this->fail_update_number
			|| ! $this->apply_writes
			|| ( null !== $this->update_result && $this->update_result <= 0 ) ) {
			return $this->update_result ?? 0;
		}

		$updated     = 0;
		$stored_data = $this->coerce_private( $data );
		foreach ( $this->rows as &$row ) {
			if ( $this->matches( $row, $where ) ) {
				$row = array_merge( $row, $stored_data );
				++$updated;
			}
		}
		unset( $row );

		return $this->update_result ?? $updated;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @param int         $y
	 * @return mixed
	 */
	public function get_row( $query = null, $output = 'OBJECT', $y = 0 ) {
		unset( $output, $y );
		$query = (string) $query;
		if ( null !== $this->on_get_row ) {
			$hook             = $this->on_get_row;
			$this->on_get_row = null;
			try {
				return $hook( $query, fn ( string $sql ): ?object => $this->get_row( $sql ) );
			} finally {
				$this->on_get_row = $hook;
			}
		}
		if ( str_starts_with( $query, 'SHOW TABLE STATUS' ) && null !== $this->forced_table_status ) {
			return $this->forced_table_status;
		}
		if ( 1 === preg_match( "/^SHOW TABLE STATUS (?:FROM `[^`]+` )?WHERE (Name|LOWER\(Name\)) = '([^']+)'$/", $query, $matches ) ) {
			$case_insensitive = 'LOWER(Name)' === $matches[1];
			$needle           = stripslashes( $matches[2] );
			$options_name     = $this->stored_options_table ?? ( 1 === $this->lower_case_table_names ? strtolower( $this->options ) : $this->options );
			if ( ( $case_insensitive ? strtolower( $options_name ) : $options_name ) === $needle ) {
				return (object) array(
					'Name'   => $options_name,
					'Engine' => $this->options_engine,
				);
			}
			foreach ( $this->schema_tables as $existing => $table_definition ) {
				if ( ( $case_insensitive ? strtolower( $existing ) : $existing ) === $needle ) {
					return (object) array(
						'Name'   => $existing,
						'Engine' => $table_definition['engine'],
					);
				}
			}

			return null;
		}

		return is_object( $this->row ) ? $this->row : null;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @return mixed
	 */
	public function get_results( $query = null, $output = 'OBJECT' ) {
		unset( $output );
		$query = (string) $query;
		if ( null !== $this->on_get_results ) {
			$hook                 = $this->on_get_results;
			$this->on_get_results = null;
			try {
				return $hook( $query, fn ( string $sql ): ?array => $this->get_results( $sql ) );
			} finally {
				$this->on_get_results = $hook;
			}
		}
		$this->read_queries[]  = $query;
		$this->statement_log[] = 'read: ' . $query;
		if ( 'SELECT DATABASE() AS db_name' === $query ) {
			if ( null !== $this->before_database_read ) {
				( $this->before_database_read )();
			}
			return array( (object) array( 'db_name' => $this->database_name ) );
		}
		if ( 'SHOW ENGINES' === $query ) {
			$this->connection_warmed = true;
			++$this->capability_reads;
			if ( $this->fail_engines_probe ) {
				$this->last_error = 'engines probe failed';
				return array();
			}

			$row = array(
				'Engine'  => 'InnoDB',
				'Support' => $this->innodb_support,
			);
			if ( null !== $this->innodb_transactions ) {
				$row['Transactions'] = $this->innodb_transactions;
			}

			return array( (object) $row );
		}
		if ( 'SELECT @@version AS version, @@version_comment AS comment, @ran_booster_probe AS probe_connection_id, CONNECTION_ID() AS read_connection_id' === $query ) {
			if ( $this->fail_live_version_probe ) {
				$this->last_error = 'unsupported syntax';
				return array();
			}
			if ( $this->swap_probe_handle ) {
				// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Swap in a distinct unconnected driver handle to model a reconnect.
				$this->dbh = new \mysqli();
			}
			if ( null !== $this->live_version_rows ) {
				return $this->live_version_rows;
			}

			return array(
				(object) array(
					'version'             => $this->live_version ?? $this->server_info,
					'comment'             => $this->live_version_comment,
					'probe_connection_id' => 41 === $this->read_connection_id || '41' === $this->read_connection_id ? $this->session_probe : null,
					'read_connection_id'  => $this->read_connection_id,
				),
			);
		}
		if ( true === $this->read_failure || 0 === $this->successful_reads_before_failure ) {
			$this->last_error = 'database details must not escape';
			return null;
		}
		if ( null !== $this->successful_reads_before_failure ) {
			--$this->successful_reads_before_failure;
		}
		if ( null !== $this->forced_results ) {
			return $this->forced_results;
		}
		if ( 1 === preg_match( '/^SHOW COLUMNS FROM (?:`[^`]+`\.)?`([^`]+)`$/', $query, $matches ) ) {
			if ( $this->is_options_table( $matches[1] ) ) {
				return array_map(
					static fn ( string $name ): object => (object) array(
						'Field'   => $name,
						'Type'    => 'longtext',
						'Null'    => 'NO',
						'Default' => null,
						'Extra'   => '',
					),
					array( 'option_name', 'option_value', 'autoload' )
				);
			}
			$table_key = $this->resolve_schema_table( $matches[1] );
			if ( null === $table_key ) {
				return null;
			}

			$rows = array();
			foreach ( $this->schema_tables[ $table_key ]['columns'] as $column => $type ) {
				$metadata = $this->schema_tables[ $table_key ]['columnMetadata'][ $column ];
				$rows[]   = (object) array(
					'Field'   => $column,
					'Type'    => $type,
					'Null'    => $metadata['nullable'] ? 'YES' : 'NO',
					'Default' => $metadata['default'],
					'Extra'   => $metadata['extra'],
				);
			}

			return $rows;
		}
		if ( 1 === preg_match( '/^SHOW INDEX FROM (?:`[^`]+`\.)?`([^`]+)`$/', $query, $matches ) ) {
			if ( $this->is_options_table( $matches[1] ) ) {
				return array(
					(object) array(
						'Key_name'     => 'option_name',
						'Non_unique'   => 0,
						'Seq_in_index' => 1,
						'Column_name'  => 'option_name',
						'Sub_part'     => null,
					),
				);
			}
			$table_key = $this->resolve_schema_table( $matches[1] );
			if ( null === $table_key ) {
				return null;
			}

			$rows = array();
			foreach ( $this->schema_tables[ $table_key ]['indexes'] as $name => $index ) {
				foreach ( $index['columns'] as $offset => $column ) {
					$rows[] = (object) array(
						'Key_name'     => $name,
						'Non_unique'   => $index['unique'] ? 0 : 1,
						'Seq_in_index' => $offset + 1,
						'Column_name'  => $column,
						'Sub_part'     => $index['prefixes'][ $offset ],
					);
				}
			}

			return $rows;
		}
		if ( is_object( $this->row ) ) {
			if ( str_contains( $query, 'package_type AS type' ) && property_exists( $this->row, 'package_type' ) ) {
				return array( (object) array_merge( get_object_vars( $this->row ), array( 'type' => $this->row->package_type ) ) );
			}
			return array( $this->row );
		}

		$rows = array_filter(
			$this->rows,
			static function ( array $row ) use ( $query ): bool {
				foreach ( array(
					"/provider = '([^']+)'/" => 'provider',
					"/CAST\\(provider_repository_id AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/" => 'provider_repository_id',
					"/source = '([^']+)'/"   => 'source',
					"/id = '([^']+)'/"       => 'id',
				) as $pattern => $column ) {
					if ( 1 === preg_match( $pattern, $query, $matches ) && (string) ( $row[ $column ] ?? '' ) !== stripslashes( $matches[1] ) ) {
						return false;
					}
				}
				if ( 1 === preg_match( '/type = (\d+)/', $query, $type_matches )
					&& (int) ( $row['package_type'] ?? 0 ) !== (int) $type_matches[1]
				) {
					return false;
				}
				if ( 1 === preg_match( "/package = '([^']+)' AND CAST\\(package AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $package_matches )
					&& ( $package_matches[1] !== $package_matches[2] || (string) ( $row['package'] ?? '' ) !== stripslashes( $package_matches[2] ) )
				) {
					return false;
				}

				return true;
			}
		);

		return array_values(
			array_map(
				static function ( array $row ) use ( $query ): object {
					if ( str_contains( $query, 'package_type AS type' ) ) {
						$row['type'] = $row['package_type'] ?? null;
					}
					return (object) $row;
				},
				$rows
			)
		);
	}

	private function apply_alter_table( string $table_name, string $clause ): void {
		if ( ! isset( $this->schema_tables[ $table_name ] ) ) {
			return;
		}
		if ( str_contains( $clause, 'ADD adoption_token varchar(643) DEFAULT NULL' ) ) {
			$this->schema_tables[ $table_name ]['columns']['adoption_token']        = 'varchar(643)';
			$this->schema_tables[ $table_name ]['columnMetadata']['adoption_token'] = array(
				'nullable' => true,
				'default'  => null,
				'extra'    => '',
			);
			foreach ( $this->rows as &$row ) {
				$row['adoption_token'] = null;
			}
			unset( $row );
		}
		if ( str_starts_with( $clause, 'CHANGE COLUMN type package_type tinyint(3) unsigned NOT NULL' ) ) {
			$table                                       = &$this->schema_tables[ $table_name ];
			$table['columns']['package_type']            = $table['columns']['type'];
			$table['columnMetadata']['package_type']     = $table['columnMetadata']['type'];
			$table['indexes']['package_type']['columns'] = array( 'package_type', 'package' );
			unset( $table['columns']['type'], $table['columnMetadata']['type'] );
			foreach ( $this->rows as &$row ) {
				$row['package_type'] = $row['type'];
				unset( $row['type'] );
			}
			unset( $row, $table );
		}
		preg_match_all( '/ADD (UNIQUE )?KEY\s+([a-z][a-z0-9_]*)\s*\(([^)]+)\)/i', $clause, $add_key_matches, PREG_SET_ORDER );
		foreach ( $add_key_matches as $add_key ) {
			$this->schema_tables[ $table_name ]['indexes'][ $add_key[2] ] = $this->index_definition( $add_key[3], '' !== $add_key[1] );
		}
		preg_match_all( '/DROP INDEX ([a-z][a-z0-9_]*)/i', $clause, $index_matches );
		foreach ( $index_matches[1] as $index ) {
			unset( $this->schema_tables[ $table_name ]['indexes'][ $index ] );
		}
		preg_match_all( '/DROP COLUMN ([a-z][a-z0-9_]*)/i', $clause, $column_matches );
		foreach ( $column_matches[1] as $column ) {
			unset(
				$this->schema_tables[ $table_name ]['columns'][ $column ],
				$this->schema_tables[ $table_name ]['columnMetadata'][ $column ]
			);
		}
	}

	private function is_options_table( string $name ): bool {
		return $name === $this->options || ( 0 !== $this->lower_case_table_names && 0 === strcasecmp( $name, $this->options ) );
	}

	private function resolve_schema_table( string $table, bool $force_case_insensitive = false ): ?string {
		if ( isset( $this->schema_tables[ $table ] ) ) {
			return $table;
		}
		if ( 0 !== $this->lower_case_table_names || $force_case_insensitive ) {
			foreach ( array_keys( $this->schema_tables ) as $existing ) {
				if ( 0 === strcasecmp( $existing, $table ) ) {
					return $existing;
				}
			}
		}

		return null;
	}

	public function install_schema( string $sql ): void {
		if ( 1 !== preg_match( '/CREATE TABLE ([^\s(]+)\s*\((.*)\) ENGINE=/s', $sql, $matches ) ) {
			return;
		}

		$table = trim( $matches[1], '`' );
		if ( 1 === $this->lower_case_table_names ) {
			$table = strtolower( $table );
		}
		$columns         = array();
		$column_metadata = array();
		$indexes         = array();
		$schema_lines    = preg_split( '/\R/', $matches[2] );
		foreach ( $schema_lines ? $schema_lines : array() as $line ) {
			$line = trim( $line, " \t\n\r\0\x0B," );
			if ( 1 === preg_match( '/^([a-z][a-z0-9_]*)\s+([a-z]+(?:\([^)]+\))?(?:\s+unsigned)?)(.*)$/', $line, $column ) ) {
				$columns[ $column[1] ]         = strtolower( $column[2] );
				$default                       = 1 === preg_match( "/\\bDEFAULT\\s+'([^']*)'/i", $column[3], $default_match ) ? $default_match[1] : null;
				$column_metadata[ $column[1] ] = array(
					'nullable' => 1 !== preg_match( '/\bNOT NULL\b/i', $column[3] ),
					'default'  => $default,
					'extra'    => 1 === preg_match( '/\bAUTO_INCREMENT\b/i', $column[3] ) ? 'auto_increment' : '',
				);
				continue;
			}
			if ( str_starts_with( $line, 'PRIMARY KEY' ) ) {
				preg_match( '/\(([^)]+)\)/', $line, $columns_match );
				$indexes['PRIMARY'] = $this->index_definition( $columns_match[1] ?? '', true );
				continue;
			}
			if ( 1 === preg_match( '/^(UNIQUE )?KEY\s+([a-z][a-z0-9_]*)\s+\(([^)]+)\)/i', $line, $index ) ) {
				$indexes[ $index[2] ] = $this->index_definition( $index[3], '' !== $index[1] );
			}
		}

		$existing    = $this->schema_tables[ $table ] ?? array(
			'engine'         => $this->schema_engine,
			'columns'        => array(),
			'columnMetadata' => array(),
			'indexes'        => array(),
		);
		$new_columns = array_diff_key( $columns, $existing['columns'] );
		if ( 'wp_ran_booster_packages' === $table && array() !== $new_columns ) {
			foreach ( $this->rows as &$row ) {
				foreach ( array_keys( $new_columns ) as $name ) {
					if ( ! array_key_exists( $name, $row ) ) {
						$row[ $name ] = $column_metadata[ $name ]['default'];
					}
				}
			}
			unset( $row );
		}
		$this->schema_tables[ $table ] = array(
			'engine'         => $existing['engine'],
			'columns'        => $existing['columns'] + $columns,
			'columnMetadata' => $existing['columnMetadata'] + $column_metadata,
			'indexes'        => $existing['indexes'] + $indexes,
		);
	}

	/** @return array{unique: bool, columns: list<string>, prefixes: list<?int>} */
	private function index_definition( string $columns, bool $unique ): array {
		$index_columns = array_values(
			array_map(
				static fn ( string $column ): string => trim( $column, " `\t\n\r\0\x0B" ),
				explode( ',', $columns )
			)
		);

		return array(
			'unique'   => $unique,
			'columns'  => $index_columns,
			'prefixes' => array_fill( 0, count( $index_columns ), null ),
		);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function coerce_private( array $data ): array {
		if ( $this->coerce_private_as_mysql_tinyint && array_key_exists( 'private', $data ) ) {
			$data['private'] = (string) (int) $data['private'];
		}

		return $data;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $where
	 * @param array<string>|string|null $where_format
	 * @return int|false
	 */
	public function delete( $table, $where, $where_format = null ) {
		unset( $where_format );
		$table           = (string) $table;
		$this->deletes[] = array( $table, $where );

		if ( ! $this->apply_writes || ( null !== $this->delete_result && $this->delete_result <= 0 ) ) {
			return $this->delete_result ?? 0;
		}

		$before     = count( $this->rows );
		$this->rows = array_values(
			array_filter( $this->rows, fn ( array $row ): bool => ! $this->matches( $row, $where ) )
		);
		$deleted    = $before - count( $this->rows );

		return $this->delete_result ?? $deleted;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $where
	 */
	private function matches( array $row, array $where ): bool {
		foreach ( $where as $key => $value ) {
			if ( (string) ( $row[ $key ] ?? '' ) !== (string) $value ) {
				return false;
			}
		}

		return true;
	}
}
