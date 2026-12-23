<?php

declare(strict_types=1);

namespace RAN\Tests\Uninstall;

final class UninstallDatabase extends \wpdb {

	public string $prefix                          = 'wp_';
	public string $base_prefix                     = 'wp_';
	public string $options                         = 'wp_options';
	public string $sitemeta                        = 'wp_sitemeta';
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

	public ?string $failure_contains          = null;
	public ?string $read_failure_contains     = null;
	public ?string $cancelled_query_contains  = null;
	public bool $duplicate_sitemeta_transient = false;
	/** @var (\Closure(string): void)|null */
	public ?\Closure $before_transient_update = null;
	/** @var list<array{state:?string,resolved_at:mixed,resolved_by:mixed,provider:string}> */
	public array $attempts = array();
	/** @var list<array{package_type:int,package:string,source:string,release_configuration?:?string}> */
	public array $packages = array();
	/** @var list<string> */
	public array $reads = array();
	/** @var list<string> */
	public array $writes = array();

	public function get_charset_collate(): string {
		return '';
	}
	/** @param string $value */
	public function esc_like( $value ): string {
		return addcslashes( (string) $value, '_%\\' );
	}
	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ): int|string|null {
		unset( $x, $y );
		$query            = (string) $query;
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
	/**
	 * @param string|null $query
	 * @param string      $output
	 * @param int         $y
	 */
	public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
		unset( $query, $output, $y );
		return (object) array(
			'Name'   => match ( $this->lower_case_table_names ) {
				1 => strtolower( $this->options ),
				default => $this->options,
			},
			'Engine' => 'InnoDB',
		);
	}

	/** @param bool $suppress */
	public function suppress_errors( $suppress = true ): bool {
		$previous                = $this->errors_suppressed;
		$this->errors_suppressed = (bool) $suppress;
		return $previous;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @return list<object>|null
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): ?array {
		unset( $output );
		$query         = (string) $query;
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
		if ( preg_match( '/^SELECT option_name FROM `([^`]+)` WHERE option_name = \'([^\']+)\' AND CAST\(option_name AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) LIMIT 1$/', $query, $matches ) === 1
			&& $matches[1] === $this->options
			&& $matches[2] === $matches[3]
		) {
			$name = stripslashes( $matches[2] );
			return array_key_exists( $name, $options ) ? array( (object) array( 'option_name' => $name ) ) : array();
		}
		if ( preg_match( '/^SELECT option_value FROM `([^`]+)` WHERE option_name = \'([^\']+)\'$/', $query, $matches ) === 1
			&& $matches[1] === $this->options
		) {
			$option_name = stripslashes( $matches[2] );
			return array_key_exists( $option_name, $options )
				? array( (object) array( 'option_value' => maybe_serialize( $options[ $option_name ] ) ) )
				: array();
		}
		if ( preg_match( '/^SELECT autoload FROM `([^`]+)` WHERE option_name = \'([^\']+)\'$/', $query, $matches ) === 1
			&& $matches[1] === $this->options
		) {
			$option_name = stripslashes( $matches[2] );
			return array_key_exists( $option_name, $options )
				? array( (object) array( 'autoload' => 'off' ) )
				: array();
		}
		if ( preg_match( '/^SELECT option_value FROM `([^`]+)` WHERE option_name = \'([^\']+)\' AND CAST\(option_name AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) LIMIT 1$/', $query, $matches ) === 1
			&& $matches[1] === $this->options
			&& $matches[2] === $matches[3]
		) {
			$option_name = stripslashes( $matches[2] );
			if ( array_key_exists( $option_name, $options ) ) {
				return array( (object) array( 'option_value' => maybe_serialize( $options[ $option_name ] ) ) );
			}
			if ( str_starts_with( $option_name, '_site_transient_' ) ) {
				$transient_name = substr( $option_name, strlen( '_site_transient_' ) );
				if ( array_key_exists( $transient_name, $GLOBALS['ran_booster_uninstall_transients'] ) ) {
					return array( (object) array( 'option_value' => maybe_serialize( $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ] ) ) );
				}
			}
			return array();
		}
		if ( preg_match( '/^SELECT meta_value FROM `([^`]+)` WHERE site_id = (\d+) AND meta_key = \'([^\']+)\' AND CAST\(meta_key AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) LIMIT 2$/', $query, $matches ) === 1
			&& $matches[1] === $this->sitemeta
			&& $matches[3] === $matches[4]
		) {
			$site_id  = (int) $matches[2];
			$meta_key = stripslashes( $matches[3] );
			$value    = null;
			if ( array_key_exists( $meta_key, $GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ] ?? array() ) ) {
				$value = maybe_serialize( $GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ][ $meta_key ] );
			} elseif ( str_starts_with( $meta_key, '_site_transient_' ) ) {
				$transient_name = substr( $meta_key, strlen( '_site_transient_' ) );
				if ( array_key_exists( $transient_name, $GLOBALS['ran_booster_uninstall_transients'] ) ) {
					$value = maybe_serialize( $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ] );
				}
			}
			if ( null === $value ) {
				return array();
			}
			$row = (object) array( 'meta_value' => $value );

			return $this->duplicate_sitemeta_transient ? array( $row, clone $row ) : array( $row );
		}
		if ( preg_match( '/^SELECT option_name FROM `([^`]+)` WHERE option_name = \'([^\']+)\' AND CAST\(option_name AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\)$/', $query, $matches ) === 1
			&& $matches[1] === $this->options
			&& $matches[2] === $matches[3]
		) {
			$name = stripslashes( $matches[2] );
			return array_key_exists( $name, $options ) ? array( (object) array( 'option_name' => $name ) ) : array();
		}
		if ( preg_match( '/^SELECT umeta_id FROM `([^`]+)` WHERE meta_key = \'([^\']+)\' AND CAST\(meta_key AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) LIMIT 1$/', $query, $matches ) === 1
			&& $matches[1] === $this->usermeta
			&& $matches[2] === $matches[3]
		) {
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
		if ( preg_match( '/^SELECT package_type, package, release_configuration FROM `([^`]+)` WHERE source = \'([^\']+)\'$/', $query, $matches ) === 1 && $matches[1] === $this->prefix . 'ran_booster_packages' ) {
			$source = stripslashes( $matches[2] );
			$rows   = array();
			foreach ( $this->packages as $package ) {
				if ( $package['source'] === $source ) {
					$rows[] = (object) array(
						'package_type'          => $package['package_type'],
						'package'               => $package['package'],
						'release_configuration' => $package['release_configuration'] ?? null,
					);
				}
			}
			return $rows;
		}
		if ( str_starts_with( $query, 'SELECT id FROM ' ) ) {
			$expected = "SELECT id FROM `{$this->prefix}ran_booster_deployment_attempts` WHERE state IS NULL OR CAST(state AS BINARY) NOT IN (CAST('succeeded' AS BINARY), CAST('failed' AS BINARY), CAST('needs_attention' AS BINARY)) OR (CAST(state AS BINARY) = CAST('needs_attention' AS BINARY) AND (resolved_at IS NULL OR resolved_by IS NULL)) LIMIT 1";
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

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		$query = (string) $query;
		foreach ( $arguments as $argument ) {
			$placeholder = substr( $query, (int) strpos( $query, '%' ), 2 );
			$replacement = match ( $placeholder ) {
				'%i' => '`' . str_replace( '`', '``', (string) $argument ) . '`',
				'%d' => (string) (int) $argument,
				default => "'" . addslashes( (string) $argument ) . "'",
			};
			$query = (string) preg_replace( '/%[isd]/', $replacement, $query, 1 );
		}

		return $query;
	}

	/**
	 * @param string $query
	 * @return int|false
	 */
	public function query( $query ) {
		$query = (string) $query;
		if ( str_starts_with( $query, 'SELECT ' ) ) {
			// Match real wpdb::query(): flush() resets last_result to array() and last_error to '' before filtering.
			$this->last_error  = '';
			$this->last_result = array();
			if ( null !== $this->cancelled_query_contains && str_contains( $query, $this->cancelled_query_contains ) ) {
				$this->reads[] = $query;
				return false;
			}
			$rows = $this->get_results( $query );
			if ( ! is_array( $rows ) ) {
				return false;
			}
			$this->last_result = array_values( $rows );

			return count( $this->last_result );
		}
		$this->writes[] = $query;
		if ( null !== $this->failure_contains && str_contains( $query, $this->failure_contains ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^UPDATE `([^`]+)` SET option_value = \'((?:\\\\.|[^\'])*)\' WHERE option_name = \'([^\']+)\' AND CAST\(option_name AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) AND CAST\(option_value AS BINARY\) = CAST\(\'((?:\\\\.|[^\'])*)\' AS BINARY\) LIMIT 1$/s', $query, $matches )
			&& $matches[1] === $this->options
			&& $matches[3] === $matches[4]
		) {
			$serialized   = stripslashes( $matches[2] );
			$option_name  = stripslashes( $matches[3] );
			$expected_raw = stripslashes( $matches[5] );
			if ( str_starts_with( $option_name, '_site_transient_' ) ) {
				$transient_name                                        = substr( $option_name, strlen( '_site_transient_' ) );
				$GLOBALS['ran_booster_uninstall_written_transients'][] = $transient_name;
				if ( null !== $this->before_transient_update ) {
					( $this->before_transient_update )( $transient_name );
				}
				if ( ( $GLOBALS['ran_booster_uninstall_unwritable_transient'] ?? null ) === $transient_name ) {
					return false;
				}
				if ( ( $GLOBALS['ran_booster_uninstall_transient_persist_noop'] ?? null ) === $transient_name ) {
					return 0;
				}
				$current_raw = array_key_exists( $option_name, $GLOBALS['ran_booster_uninstall_options'] )
					? maybe_serialize( $GLOBALS['ran_booster_uninstall_options'][ $option_name ] )
					: ( array_key_exists( $transient_name, $GLOBALS['ran_booster_uninstall_transients'] )
						? maybe_serialize( $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ] )
						: null );
				if ( ! is_string( $current_raw ) || ! hash_equals( $expected_raw, $current_raw ) ) {
					return 0;
				}
				$GLOBALS['ran_booster_uninstall_transients'][ $transient_name ] = maybe_unserialize( $serialized );
				if ( array_key_exists( $option_name, $GLOBALS['ran_booster_uninstall_options'] ) ) {
					$GLOBALS['ran_booster_uninstall_options'][ $option_name ] = $serialized;
				}
				return 1;
			}
			$GLOBALS['ran_booster_uninstall_options'][ $option_name ] = $serialized;
			return 1;
		}
		if ( 1 === preg_match( '/^UPDATE `([^`]+)` SET meta_value = \'((?:\\\\.|[^\'])*)\' WHERE site_id = (\d+) AND meta_key = \'([^\']+)\' AND CAST\(meta_key AS BINARY\) = CAST\(\'([^\']+)\' AS BINARY\) AND CAST\(meta_value AS BINARY\) = CAST\(\'((?:\\\\.|[^\'])*)\' AS BINARY\) LIMIT 1$/s', $query, $matches )
			&& $matches[1] === $this->sitemeta
			&& $matches[4] === $matches[5]
		) {
			$serialized   = stripslashes( $matches[2] );
			$site_id      = (int) $matches[3];
			$meta_key     = stripslashes( $matches[4] );
			$expected_raw = stripslashes( $matches[6] );
			if ( str_starts_with( $meta_key, '_site_transient_' ) ) {
				$transient_name                                        = substr( $meta_key, strlen( '_site_transient_' ) );
				$GLOBALS['ran_booster_uninstall_written_transients'][] = $transient_name;
				if ( null !== $this->before_transient_update ) {
					( $this->before_transient_update )( $transient_name );
				}
				if ( ( $GLOBALS['ran_booster_uninstall_unwritable_transient'] ?? null ) === $transient_name ) {
					return false;
				}
				if ( ( $GLOBALS['ran_booster_uninstall_transient_persist_noop'] ?? null ) === $transient_name ) {
					return 0;
				}
				$current_raw = array_key_exists( $meta_key, $GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ] ?? array() )
					? maybe_serialize( $GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ][ $meta_key ] )
					: ( array_key_exists( $transient_name, $GLOBALS['ran_booster_uninstall_transients'] )
						? maybe_serialize( $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ] )
						: null );
				if ( ! is_string( $current_raw ) || ! hash_equals( $expected_raw, $current_raw ) ) {
					return 0;
				}
				$GLOBALS['ran_booster_uninstall_transients'][ $transient_name ] = maybe_unserialize( $serialized );
				if ( array_key_exists( $meta_key, $GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ] ?? array() ) ) {
					$GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ][ $meta_key ] = $serialized;
				}
				return 1;
			}
			$GLOBALS['ran_booster_uninstall_sitemeta'][ $site_id ][ $meta_key ] = $serialized;
			return 1;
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
}
