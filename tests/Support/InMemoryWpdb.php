<?php
/**
 * Shared in-memory wpdb test double with callable hooks and clean subclassing points.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PDO;

require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

/** Lightweight in-memory wpdb double providing core properties, placeholder formatting, and per-method hooks. */
class InMemoryWpdb extends \wpdb {

	public string $prefix                          = 'wp_';
	public string $base_prefix                     = 'wp_';
	public string $options                         = 'wp_options';
	public string $sitemeta                        = 'wp_sitemeta';
	public string $usermeta                        = 'wp_usermeta';
	public string $last_error                      = '';
	public int $insert_id                          = 0;
	public string $charset_collate                 = '';
	public bool $errors_suppressed                 = false;
	public int|string|null $lower_case_table_names = 0;

	/** @var list<string> */
	public array $queries = array();

	/** @var (\Closure(string, list<mixed>): string)|null */
	public ?\Closure $handle_prepare = null;
	/** @var (\Closure(string, int, int): mixed)|null */
	public ?\Closure $handle_get_var = null;
	/** @var (\Closure(string, string, int): mixed)|null */
	public ?\Closure $handle_get_row = null;
	/** @var (\Closure(string, string): mixed)|null */
	public ?\Closure $handle_get_results = null;
	/** @var (\Closure(string): (int|bool))|null */
	public ?\Closure $handle_query = null;
	/** @var (\Closure(string, array<string, mixed>, array<string>|string|null): (int|false))|null */
	public ?\Closure $handle_insert = null;

	public function __construct() {
	}

	/** Build an InMemoryWpdb backed by an in-memory PDO connection. */
	public static function from_pdo( PDO $database ): self {
		$connection                     = new self();
		$connection->handle_prepare     = static fn ( string $query, array $args ): string => self::format_placeholders( $query, array_values( $args ), static fn ( string $value ): string => (string) $database->quote( $value ) );
		$connection->handle_get_results = static function ( string $query ) use ( $connection, $database ): array|false {
			$connection->queries[] = $query;
			$result                = $database->query( $query );
			return false === $result ? false : $result->fetchAll( PDO::FETCH_ASSOC );
		};
		$connection->handle_query       = static function ( string $query ) use ( $connection, $database ): int|false {
			$connection->queries[] = $query;
			return $database->exec( $query );
		};

		return $connection;
	}

	public function get_charset_collate(): string {
		return $this->charset_collate;
	}

	/** @param string $text */
	public function esc_like( $text ): string {
		return addcslashes( (string) $text, '_%\\' );
	}

	/** @param bool $suppress */
	public function suppress_errors( $suppress = true ): bool {
		$previous                = $this->errors_suppressed;
		$this->errors_suppressed = (bool) $suppress;
		return $previous;
	}

	/**
	 * @param string $query
	 * @param mixed  ...$args
	 */
	public function prepare( $query, ...$args ): string {
		$sql  = (string) $query;
		$list = array_values( $args );
		return null !== $this->handle_prepare
			? ( $this->handle_prepare )( $sql, $list )
			: self::format_placeholders( $sql, $list );
	}

	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ): mixed {
		$sql = (string) $query;
		if ( null !== $this->handle_get_var ) {
			return ( $this->handle_get_var )( $sql, (int) $x, (int) $y );
		}
		$this->queries[] = $sql;
		return 'SELECT @@lower_case_table_names' === $sql ? (string) $this->lower_case_table_names : null;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @param int         $y
	 */
	public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
		return null !== $this->handle_get_row ? ( $this->handle_get_row )( (string) $query, (string) $output, (int) $y ) : null;
	}

	/**
	 * @param string|null $query
	 * @param int         $x
	 * @return list<mixed>
	 */
	public function get_col( $query = null, $x = 0 ): array {
		unset( $query, $x );
		return array();
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): mixed {
		return null !== $this->handle_get_results ? ( $this->handle_get_results )( (string) $query, (string) $output ) : array();
	}

	/**
	 * @param string $query
	 * @return int|bool
	 */
	public function query( $query ) {
		$sql = (string) $query;
		if ( null !== $this->handle_query ) {
			return ( $this->handle_query )( $sql );
		}
		$this->queries[] = $sql;
		return 0;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 */
	public function insert( $table, $data, $format = null ): int|false {
		if ( null !== $this->handle_insert ) {
			return ( $this->handle_insert )( (string) $table, $data, $format );
		}
		++$this->insert_id;
		return 1;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string, mixed>      $where
	 * @param array<string>|string|null $format
	 * @param array<string>|string|null $where_format
	 */
	public function update( $table, $data, $where, $format = null, $where_format = null ): int|false {
		unset( $table, $data, $where, $format, $where_format );
		return 0;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $where
	 * @param array<string>|string|null $where_format
	 */
	public function delete( $table, $where, $where_format = null ): int|false {
		unset( $table, $where, $where_format );
		return 0;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 */
	public function replace( $table, $data, $format = null ): int|false {
		unset( $table, $data, $format );
		++$this->insert_id;
		return 1;
	}

	/**
	 * @param list<mixed>                     $args
	 * @param (\Closure(string): string)|null $quote
	 */
	private static function format_placeholders( string $query, array $args, ?\Closure $quote = null ): string {
		return (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $matches ) use ( &$args, $quote ): string {
				if ( array() === $args ) {
					return $matches[0];
				}
				$argument = array_shift( $args );
				return match ( $matches[0] ) {
					'%i' => '`' . str_replace( '`', '``', (string) $argument ) . '`',
					'%d' => (string) (int) $argument,
					default => null !== $quote ? $quote( (string) $argument ) : "'" . addslashes( (string) $argument ) . "'",
				};
			},
			$query
		);
	}
}
