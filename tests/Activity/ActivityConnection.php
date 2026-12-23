<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

/** Scripted connection makes failed reads and conditional-write races explicit. */
final class ActivityConnection extends \wpdb {
	/** A scripted row's completion time that stands for the one the store's own write took from the clock. */
	public const WRITTEN  = '(written)';
	public string $prefix = '';
	/** @var list<array{sql:string,args:list<mixed>}> */
	public array $prepared = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>> */
	public array $inserted = array();
	/** @var list<mixed> */
	public array $read_results = array();
	/** @var list<int|bool> */
	public array $query_results = array();
	/** @var list<string> */
	public array $insert_tables                    = array();
	public bool|\Throwable|null $read_failure      = null;
	public bool $fail_insert                       = false;
	public string|null $engine                     = 'InnoDB';
	public string $charset_collate                 = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	public int|string|null $lower_case_table_names = 0;
	public ?string $stored_table_name              = null;
	/** @var list<array{Field:string,Type:string,Null:string,Default:?string,Extra:string}>|null */
	public ?array $columns = null;
	/** @var list<array{Key_name:string,Non_unique:int,Seq_in_index:int,Column_name:string,Sub_part:?int}>|null */
	public ?array $indexes = null;

	public function __construct() {
		$this->columns = self::default_columns();
		$this->indexes = self::default_indexes();
	}

	/** @return list<array{Field:string,Type:string,Null:string,Default:?string,Extra:string}> */
	public static function default_columns( bool $include_projections = true ): array {
		$columns = array(
			self::column_row( 'id', 'bigint(20) unsigned', 'NO', null, 'auto_increment' ),
			self::column_row( 'correlation', 'char(32)' ),
			self::column_row( 'sort_at', 'datetime' ),
			self::column_row( 'started_at', 'datetime' ),
			self::column_row( 'completed_at', 'datetime', 'YES' ),
			self::column_row( 'provider', 'varchar(32)' ),
			self::column_row( 'subject_type', 'varchar(16)' ),
			self::column_row( 'subject_identity', 'varbinary(255)' ),
			self::column_row( 'adoption_token', 'varbinary(643)', 'YES' ),
			self::column_row( 'context', 'varbinary(2048)' ),
			self::column_row( 'context_key', 'char(64)' ),
			self::column_row( 'operation', 'varchar(96)' ),
			self::column_row( 'purpose', 'varchar(32)', 'YES' ),
			self::column_row( 'provenance', 'varchar(16)' ),
			self::column_row( 'actor', 'bigint(20) unsigned' ),
			self::column_row( 'status', 'varchar(16)' ),
			self::column_row( 'stage', 'varchar(96)', 'NO', '' ),
			self::column_row( 'reason', 'varchar(96)', 'NO', '' ),
			self::column_row( 'message', 'text' ),
			self::column_row( 'remediation', 'text' ),
			self::column_row( 'facts', 'text' ),
			self::column_row( 'effect', 'varchar(16)', 'NO', 'none' ),
		);
		if ( $include_projections ) {
			$columns[] = self::column_row( 'deployment_attempt_id', 'bigint(20) unsigned', 'YES' );
			$columns[] = self::column_row( 'deployment_state', 'varchar(20)', 'YES' );
			$columns[] = self::column_row( 'deployment_resolved_at', 'datetime', 'YES' );
		}
		return $columns;
	}

	/** @return list<array{Key_name:string,Non_unique:int,Seq_in_index:int,Column_name:string,Sub_part:?int}> */
	public static function default_indexes( bool $include_projections = true ): array {
		$indexes = array(
			self::index_row( 'PRIMARY', 0, 1, 'id' ),
			self::index_row( 'correlation', 0, 1, 'correlation' ),
			self::index_row( 'history', 1, 1, 'sort_at' ),
			self::index_row( 'history', 1, 2, 'id' ),
			self::index_row( 'summary', 1, 1, 'context_key' ),
			self::index_row( 'summary', 1, 2, 'purpose' ),
			self::index_row( 'summary', 1, 3, 'id' ),
		);
		if ( $include_projections ) {
			$indexes[] = self::index_row( 'deployment_state', 1, 1, 'deployment_state' );
			$indexes[] = self::index_row( 'deployment_state', 1, 2, 'deployment_resolved_at' );
			$indexes[] = self::index_row( 'deployment_state', 1, 3, 'deployment_attempt_id' );
			$indexes[] = self::index_row( 'deployment_state', 1, 4, 'id' );
			$indexes[] = self::index_row( 'deployment_decisive', 1, 1, 'deployment_attempt_id' );
			$indexes[] = self::index_row( 'deployment_decisive', 1, 2, 'context_key' );
			$indexes[] = self::index_row( 'deployment_decisive', 1, 3, 'completed_at' );
			$indexes[] = self::index_row( 'deployment_decisive', 1, 4, 'id' );
		}
		return $indexes;
	}

	/** @return array{Field:string,Type:string,Null:string,Default:?string,Extra:string} */
	public static function column_row( string $field, string $type, string $nullable = 'NO', ?string $default_value = null, string $extra = '' ): array {
		return array(
			'Field'   => $field,
			'Type'    => $type,
			'Null'    => $nullable,
			'Default' => $default_value,
			'Extra'   => $extra,
		);
	}

	/** @return array{Key_name:string,Non_unique:int,Seq_in_index:int,Column_name:string,Sub_part:?int} */
	public static function index_row( string $key_name, int $non_unique, int $seq, string $column, ?int $sub_part = null ): array {
		return array(
			'Key_name'     => $key_name,
			'Non_unique'   => $non_unique,
			'Seq_in_index' => $seq,
			'Column_name'  => $column,
			'Sub_part'     => $sub_part,
		);
	}

	public function get_charset_collate(): string {
		return $this->charset_collate;
	}

	/** @param string $value */
	public function esc_like( $value ): string {
		return addcslashes( (string) $value, '_%\\' );
	}

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		$query            = (string) $query;
		$this->prepared[] = array(
			'sql'  => $query,
			'args' => array_values( $arguments ),
		);
		if ( str_starts_with( $query, 'SHOW TABLE STATUS ' ) ) {
			$name = is_string( $arguments[ count( $arguments ) - 1 ] ?? null ) ? $arguments[ count( $arguments ) - 1 ] : '';
			return str_replace( '%s', "'" . $name . "'", $query );
		}
		if ( str_starts_with( $query, 'SHOW COLUMNS ' ) || str_starts_with( $query, 'SHOW INDEX ' ) ) {
			$name = is_string( $arguments[ count( $arguments ) - 1 ] ?? null ) ? $arguments[ count( $arguments ) - 1 ] : '';
			return str_replace( '%i', '`' . $name . '`', $query );
		}
		return $query;
	}

	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ): ?string {
		unset( $x, $y );
		$query           = (string) $query;
		$this->queries[] = $query;
		if ( 'SELECT @@lower_case_table_names' === $query ) {
			return (string) $this->lower_case_table_names;
		}
		return null;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @param int         $y
	 */
	public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
		unset( $output, $y );
		$query           = (string) $query;
		$this->queries[] = $query;
		if ( $this->read_failure instanceof \Throwable ) {
			throw $this->read_failure;
		}
		if ( 1 === preg_match( "/^SHOW TABLE STATUS WHERE (LOWER\\(Name\\)|Name) = '([^']+)'$/", $query, $match ) ) {
			$queried = $match[2];
			$actual  = $this->stored_table_name ?? ( 1 === $this->lower_case_table_names ? strtolower( $queried ) : $queried );
			$matches = 'LOWER(Name)' === $match[1]
				? strtolower( $actual ) === $queried
				: $actual === $queried;
			if ( ! $matches ) {
				return null;
			}
			return (object) array(
				'Name'   => $actual,
				'Engine' => $this->engine,
			);
		}
		return null;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): mixed {
		unset( $output );
		$query           = (string) $query;
		$this->queries[] = $query;
		if ( $this->read_failure instanceof \Throwable ) {
			throw $this->read_failure;
		}
		if ( str_starts_with( $query, 'SHOW COLUMNS ' ) ) {
			return null === $this->columns ? false : array_map( static fn ( array $row ): object => (object) $row, $this->columns );
		}
		if ( str_starts_with( $query, 'SHOW INDEX ' ) ) {
			return null === $this->indexes ? false : array_map( static fn ( array $row ): object => (object) $row, $this->indexes );
		}
		if ( str_starts_with( $query, 'SELECT id FROM ' ) && str_contains( $query, 'correlation =' ) ) {
			return array( (object) array( 'id' => count( $this->inserted ) ) );
		}
		$rows = array_shift( $this->read_results ) ?? array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_object( $row ) && self::WRITTEN === ( $row->completed_at ?? null ) ) {
				$row->completed_at = $this->written_completion( $row->correlation ?? null );
			}
			if ( is_object( $row ) && self::WRITTEN === ( $row->facts ?? null ) ) {
				$completion = array_values( array_filter( $this->prepared, static fn ( array $write ): bool => str_contains( $write['sql'], 'completed_at = %s' ) ) );
				$row->facts = array() === $completion ? null : (string) end( $completion )['args'][4];
			}
		}
		return $rows;
	}

	/** The completion time of the latest write addressed to $correlation, or of the latest write by id. */
	public function written_completion( mixed $correlation = null ): ?string {
		foreach ( array_reverse( $this->prepared ) as $write ) {
			$value = end( $write['args'] );
			if ( null !== $correlation && is_string( $value ) && 32 === strlen( $value ) && $value !== $correlation ) {
				continue;
			}
			if ( str_contains( $write['sql'], 'completed_at = %s' ) ) {
				$prefix = explode( 'completed_at = %s', $write['sql'], 2 )[0];
				$index  = (int) preg_match_all( '/%[isd]/', $prefix );
				return isset( $write['args'][ $index ] ) ? (string) $write['args'][ $index ] : null;
			}
		}
		return null;
	}

	/**
	 * @param string $query
	 * @return int|bool
	 */
	public function query( $query ) {
		$this->queries[] = (string) $query;
		return array_shift( $this->query_results ) ?? 1;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 */
	public function insert( $table, $data, $format = null ): int|false {
		unset( $format );
		if ( $this->fail_insert ) {
			return false;
		}
		$this->insert_tables[] = (string) $table;
		$this->inserted[]      = $data;
		return 1;
	}
}
