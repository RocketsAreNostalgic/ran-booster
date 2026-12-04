<?php

declare(strict_types=1);

namespace RAN\Tests\Uninstall;

final class UninstallDatabase extends \RAN\Storage\SchemaConnection {

	public string $prefix                          = 'wp_';
	public string $base_prefix                     = 'wp_';
	public string $options                         = 'wp_options';
	public string $usermeta                        = 'wp_usermeta';
	public int|string|null $lower_case_table_names = 0;
	/** Optional override to simulate an unexpected table-name row returned by information_schema. */
	public ?string $forced_information_schema_table = null;
	public bool $omit_information_schema_mode       = false;
	public bool $errors_suppressed                  = false;
	public ?bool $lower_case_read_suppressed        = null;

	/** @var list<string> */
	public array $tables = array();

	/** @var array<string, list<int>> */
	public array $user_meta = array();

	public ?string $failure_contains      = null;
	public ?string $read_failure_contains = null;
	/** @var list<array{state:?string,resolved_at:mixed,resolved_by:mixed,provider:string}> */
	public array $attempts = array();
	/** @var list<array{package_type:int,package:string,source:string}> */
	public array $packages = array();
	/** @var list<string> */
	public array $reads = array();
	/** @var list<string> */
	public array $writes = array();

	public function get_charset_collate(): string {
		return '';
	}
	public function esc_like( string $value ): string {
		return addcslashes( $value, '_%\\' );
	}
	public function get_var( string $query ): mixed {
		$this->reads[]    = $query;
		$this->last_error = '';
		if ( 'SELECT @@lower_case_table_names' === $query ) {
			return $this->lower_case_table_names;
		}
		if ( null !== $this->read_failure_contains && str_contains( $query, $this->read_failure_contains ) ) {
			$this->last_error = 'synthetic read failure';
			return null;
		}
		if ( preg_match( "/^SELECT 1 FROM `wp_options` WHERE option_name = '([^']+)' LIMIT 1$/", $query, $matches ) === 1 ) {
			$name = stripslashes( $matches[1] );
			return array_key_exists( $name, $GLOBALS['ran_booster_uninstall_options'] ) ? '1' : null;
		}
		return null;
	}
	public function get_row( string $query ): mixed {
		unset( $query );
		return (object) array(
			'Name'   => match ( $this->lower_case_table_names ) {
				1 => strtolower( $this->options ),
				default => $this->options,
			},
			'Engine' => 'InnoDB',
		);
	}

	public function suppress_errors( bool $suppress = true ): bool {
		$previous                = $this->errors_suppressed;
		$this->errors_suppressed = $suppress;
		return $previous;
	}

	public function get_results( string $query ): mixed {
		$this->reads[] = $query;
		if ( 'SELECT @@lower_case_table_names AS lower_case_table_names' === $query ) {
			$this->lower_case_read_suppressed = $this->errors_suppressed;
		}
		if ( null !== $this->read_failure_contains && str_contains( $query, $this->read_failure_contains ) ) {
			$this->last_error = 'synthetic read failure';
			return null;
		}
		if ( str_starts_with( $query, 'SHOW COLUMNS' ) ) {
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
		if ( str_starts_with( $query, 'SHOW INDEX' ) ) {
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
		$options = $GLOBALS['ran_booster_uninstall_options'];
		if ( preg_match( '/^SELECT option_name FROM `([^`]+)` WHERE BINARY option_name = BINARY \'([^\']+)\' LIMIT 1$/', $query, $matches ) === 1 && $matches[1] === $this->options ) {
			$name = stripslashes( $matches[2] );
			return array_key_exists( $name, $options ) ? array( (object) array( 'option_name' => $name ) ) : array();
		}
		if ( preg_match( '/^SELECT option_name FROM `([^`]+)` WHERE option_name LIKE \'([^\']+)\'$/', $query, $matches ) === 1 && $matches[1] === $this->options ) {
			$pattern = self::like_to_regex( stripslashes( $matches[2] ) );
			$rows    = array();
			foreach ( array_keys( $options ) as $name ) {
				if ( is_string( $name ) && 1 === preg_match( $pattern, $name ) ) {
					$rows[] = (object) array( 'option_name' => $name );
				}
			}
			return $rows;
		}
		if ( str_starts_with( $query, 'SELECT option_name FROM ' ) ) {
			return array_key_exists( \RAN\Storage\Database::VERSION_OPTION, $options ) ? array( (object) array( 'option_name' => \RAN\Storage\Database::VERSION_OPTION ) ) : array();
		}
		if ( preg_match( '/^SELECT umeta_id FROM `([^`]+)` WHERE CAST\(meta_key AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) LIMIT 1$/', $query, $matches ) === 1 && $matches[1] === $this->usermeta ) {
			$meta_key = stripslashes( $matches[2] );
			return array_key_exists( $meta_key, $this->user_meta ) && array() !== $this->user_meta[ $meta_key ]
				? array( (object) array( 'umeta_id' => 1 ) )
				: array();
		}
		if ( 'SELECT @@lower_case_table_names AS lower_case_table_names' === $query ) {
			return array(
				(object) ( $this->omit_information_schema_mode ? array() : array( 'lower_case_table_names' => $this->lower_case_table_names ) ),
			);
		}
		if ( str_contains( $query, 'information_schema.TABLES' ) ) {
			$column  = 2 === $this->lower_case_table_names ? 'LOWER(TABLE_NAME)' : 'TABLE_NAME';
			$matched = null;
			foreach ( array( 'ran_booster_deployment_attempts', 'ran_booster_packages' ) as $suffix ) {
				$table    = $this->prefix . $suffix;
				$needle   = 0 === $this->lower_case_table_names ? $table : strtolower( $table );
				$expected = "SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND CAST($column AS BINARY) = CAST('" . addslashes( $needle ) . "' AS BINARY)";
				if ( $expected === $query ) {
					$matched = $table;
					break;
				}
			}
			if ( null === $matched ) {
				throw new \LogicException( 'Unexpected information_schema custody predicate.' );
			}
			if ( null !== $this->forced_information_schema_table && $this->prefix . 'ran_booster_deployment_attempts' === $matched ) {
				return array( (object) array( 'table_name' => $this->forced_information_schema_table ) );
			}
			$lower = strtolower( $matched );
			foreach ( $this->tables as $existing ) {
				$found = match ( $this->lower_case_table_names ) {
					0 => hash_equals( $matched, $existing ),
					1 => hash_equals( $lower, $existing ),
					2 => 0 === strcasecmp( $existing, $matched ),
					default => false,
				};
				if ( $found ) {
					return array( (object) array( 'table_name' => $existing ) );
				}
			}
			return array();
		}
		if ( preg_match( '/^SELECT package_type, package FROM `([^`]+)` WHERE source = \'([^\']+)\'$/', $query, $matches ) === 1 && $matches[1] === $this->prefix . 'ran_booster_packages' ) {
			$source = stripslashes( $matches[2] );
			$rows   = array();
			foreach ( $this->packages as $package ) {
				if ( $package['source'] === $source ) {
					$rows[] = (object) array(
						'package_type' => $package['package_type'],
						'package'      => $package['package'],
					);
				}
			}
			return $rows;
		}
		if ( str_starts_with( $query, 'SELECT id FROM ' ) ) {
			$expected = "SELECT id FROM `{$this->prefix}ran_booster_deployment_attempts` WHERE state IS NULL OR BINARY state NOT IN (BINARY 'succeeded', BINARY 'failed', BINARY 'needs_attention') OR (BINARY state = BINARY 'needs_attention' AND (resolved_at IS NULL OR resolved_by IS NULL)) LIMIT 1";
			if ( $expected !== $query ) {
				throw new \LogicException( 'Unexpected custody predicate.' ); }
			foreach ( $this->attempts as $attempt ) {
				if ( ! in_array( $attempt['state'], array( 'succeeded', 'failed', 'needs_attention' ), true ) || ( 'needs_attention' === $attempt['state'] && ( null === $attempt['resolved_at'] || null === $attempt['resolved_by'] ) ) ) {
					return array( (object) array( 'id' => 1 ) );
				}
			}
			return array();
		}
		throw new \LogicException( 'Unexpected cleanup read.' );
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
		$this->writes[] = $query;
		if ( null !== $this->failure_contains && str_contains( $query, $this->failure_contains ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`$/', $query, $matches ) ) {
			$this->tables = array_values(
				array_filter(
					$this->tables,
					fn ( string $existing ): bool => 0 === $this->lower_case_table_names
						? $existing !== $matches[1]
						: 0 !== strcasecmp( $existing, $matches[1] )
				)
			);
			return 1;
		}
		if ( 1 === preg_match( '/^DELETE FROM `([^`]+)` WHERE meta_key = \'([^\']+)\'$/', $query, $matches ) && $matches[1] === $this->usermeta ) {
			unset( $this->user_meta[ stripslashes( $matches[2] ) ] );
			return 1;
		}

		return 0;
	}

	private static function like_to_regex( string $like ): string {
		$regex  = '/\A';
		$length = strlen( $like );
		for ( $i = 0; $i < $length; ++$i ) {
			$char = $like[ $i ];
			if ( '\\' === $char && $i + 1 < $length ) {
				$regex .= preg_quote( $like[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}

		// Model MySQL default case-insensitive LIKE collation so PHP-side exact filtering is exercised too.
		return $regex . '\z/siD';
	}
}
