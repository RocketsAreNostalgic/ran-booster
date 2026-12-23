<?php

declare(strict_types=1);

// Focused database and WordPress cache doubles.

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Global namespace is required for the WordPress function doubles in this isolated fixture.
namespace {
	$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
	if ( ! function_exists( 'ran_booster_table_name' ) ) {
		function ran_booster_table_name(): string {
			return 'wp_ran_booster';
		}
	}

	if ( ! function_exists( 'wp_cache_delete' ) ) {
		/**
		 * @param int|string $key
		 * @param string $group
		 * @return true
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
		function wp_cache_delete( $key, $group = '' ) {
			$GLOBALS['ran_booster_attempt_cache_deletes'][] = array( $key, $group );
			if ( isset( $GLOBALS['ran_booster_attempt_on_cache_delete'] ) && is_callable( $GLOBALS['ran_booster_attempt_on_cache_delete'] ) ) {
				( $GLOBALS['ran_booster_attempt_on_cache_delete'] )( $key, $group );
			}

			return true;
		}
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- The global WordPress doubles and namespaced database fake are loaded together by this fixture.
namespace RAN\Tests\Deployment {

	require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

	/** In-memory transactional double for deployment-attempt and management storage queries. */
	// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The fixture pairs WordPress function doubles with its database class for one isolated test environment.
	final class AttemptRepositoryDatabase extends \wpdb {

		/** @var \Closure():void|null */
		public ?\Closure $on_management_read = null;
		/** @var \Closure():void|null */
		public ?\Closure $on_lock_release = null;
		/** @var \Closure(string):void|null Runs before each query or read, to interleave another request. */
		public ?\Closure $before_query = null;
		public string $options         = 'wp_options';
		public \RAN\Tests\RepositoryProvider\SelectionContextDatabase $selection;
		/** @var array<string, array<string, mixed>> */
		public array $management_rows = array();

		public function __construct() {
			$this->selection = new \RAN\Tests\RepositoryProvider\SelectionContextDatabase();
		}

		public function get_charset_collate(): string {
			return '';
		}

		/** @param string $value */
		public function esc_like( $value ): string {
			return (string) $value;
		}

		/**
		 * @param string|null $query
		 * @param string      $output
		 * @param int         $y
		 */
		public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
			unset( $y );
			$query = (string) $query;
			if ( preg_match( "/^SELECT option_value FROM `wp_options` WHERE option_name = '([^']+)'$/", $query, $matches ) === 1 ) {
				$this->before_query?->__invoke( $query );
				$this->queries[] = $query;
				if ( $this->fail_reads ) {
					$this->last_error = 'database details must not escape';

					return null;
				}
				$name = stripslashes( $matches[1] );
				if ( ! array_key_exists( $name, $this->option_rows ) ) {
					return null;
				}
				$row = array( 'option_value' => $this->option_rows[ $name ] );
				return 'ARRAY_A' === $output ? $row : (object) $row;
			}
			if ( "SHOW TABLE STATUS WHERE Name = 'wp_ran_booster_activity'" === $query ) {
				return (object) array(
					'Name'   => 'wp_ran_booster_activity',
					'Engine' => 'InnoDB',
				);
			}
			return $this->selection->get_row( $query );
		}
		/** @var array<int, array<string, mixed>> */
		public array $rows = array();
		/** @var list<array<string,mixed>> */
		public array $activity_rows = array();
		/** @var array<string, string> Exact installed identifier to stored lifetime. */
		public array $management = array();
		/** @var array<string, string> */
		public array $option_rows = array();
		/** @var list<string> */
		public array $queries                      = array();
		public ?string $fail_query_contains        = null;
		public ?\Throwable $query_failure          = null;
		public ?string $zero_query_contains        = null;
		public bool $fail_insert                   = false;
		public ?int $fail_insert_number            = null;
		public bool $fail_reads                    = false;
		public ?int $abort_authority_read          = null;
		public int $authority_reads                = 0;
		public bool $deadlock_next_management_lock = false;
		public int $deadlock_inserts_remaining     = 0;
		public int $automatic_rollbacks            = 0;
		public bool $fail_commit                   = false;
		public bool $fail_rollback                 = false;
		public bool $throw_rollback                = false;
		public ?string $tamper_insert_column       = null;
		public mixed $tamper_insert_value          = null;
		public ?string $tamper_update_column       = null;
		public mixed $tamper_update_value          = null;
		private ?string $deployment_session        = null;
		/** @var array{rows: array<int, array<string, mixed>>, options: array<string, string>, activity: list<array<string,mixed>>}|null */
		private ?array $snapshot      = null;
		private int $insert_calls     = 0;
		public string $server_info    = '8.4.6';
		public string $innodb_support = 'DEFAULT';
		public int $capability_reads  = 0;

		public function db_server_info(): string {
			return $this->server_info;
		}

		/**
		 * @param string $query
		 * @param mixed  ...$arguments
		 */
		public function prepare( $query, ...$arguments ): string {
			$query = (string) $query;
			if ( in_array( 'active_plugins', $arguments, true )
				|| ( str_starts_with( $query, 'SHOW ' ) && ! in_array( 'wp_ran_booster_activity', $arguments, true ) ) ) {
				return $this->selection->prepare( $query, ...$arguments );
			}
			foreach ( $arguments as $argument ) {
				$query = (string) preg_replace_callback(
					'/%[dis]/',
					static fn ( array $matches ): string => match ( $matches[0] ) {
						'%i' => '`' . str_replace( '`', '``', (string) $argument ) . '`',
						'%d' => (string) (int) $argument,
						default => "'" . addslashes( (string) $argument ) . "'",
					},
					$query,
					1
				);
			}

			return $query;
		}

		/**
		 * @param string                    $table
		 * @param array<string, mixed>      $data
		 * @param array<string>|string|null $format
		 */
		public function insert( $table, $data, $format = null ): int|false {
			unset( $format );
			$table = (string) $table;
			if ( 'wp_ran_booster_activity' === $table ) {
				$data['id']            = count( $this->activity_rows ) + 1;
				$this->activity_rows[] = $data;
				return 1;
			}
			++$this->insert_calls;
			if ( $this->deadlock_inserts_remaining > 0 ) {
				--$this->deadlock_inserts_remaining;
				$this->rollback_snapshot();
				++$this->automatic_rollbacks;
				$this->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
				return false;
			}
			if ( $this->fail_insert || $this->insert_calls === $this->fail_insert_number ) {
				return false;
			}
			foreach ( $this->rows as $row ) {
				if ( ( $row['correlation_id'] ?? null ) === $data['correlation_id'] ) {
					return false;
				}
				if ( null !== $data['delivery_id']
					&& ( $row['provider'] ?? null ) === $data['provider']
					&& ( $row['delivery_id'] ?? null ) === $data['delivery_id']
					&& ( $row['package_type'] ?? null ) === $data['package_type']
					&& ( $row['package_slug'] ?? null ) === $data['package_slug'] ) {
					return false;
				}
			}
			$data['id'] = array_reduce(
				$this->rows,
				static fn ( int $maximum, array $row ): int => max( $maximum, (int) ( $row['id'] ?? 0 ) ),
				0
			) + 1;
			if ( null !== $this->tamper_insert_column ) {
				$data[ $this->tamper_insert_column ] = $this->tamper_insert_value;
			}
			$this->rows[] = $data;

			return 1;
		}

		/**
		 * @param string $query
		 * @return int|false
		 */
		public function query( $query ) {
			$query = (string) $query;
			$this->before_query?->__invoke( $query );
			if ( str_starts_with( $query, '[' ) ) {
				$result           = $this->selection->query( $query );
				$this->last_error = $this->selection->last_error;
				return false === $result ? false : (int) $result;
			}
			$this->queries[] = $query;
			if ( null !== $this->fail_query_contains && str_contains( $query, $this->fail_query_contains ) ) {
				if ( null !== $this->query_failure ) {
					$failure                   = $this->query_failure;
					$this->query_failure       = null;
					$this->fail_query_contains = null;
					throw $failure;
				}
				$this->last_error = 'database details must not escape';

				return false;
			}
			if ( null !== $this->zero_query_contains && str_contains( $query, $this->zero_query_contains ) ) {
				return 0;
			}
			if ( preg_match( "/^SET @ran_booster_deployment_session = '([a-f0-9]{32})'$/", $query, $match ) === 1 ) {
				$this->deployment_session = $match[1];
				return 0;
			}
			if ( preg_match( "/^SELECT 1 WHERE @ran_booster_deployment_session = '([a-f0-9]{32})'$/", $query, $match ) === 1 ) {
				return $match[1] === $this->deployment_session ? 1 : 0;
			}
			if ( 'START TRANSACTION' === $query ) {
				$this->selection->query( $query );
				$this->snapshot = array(
					'rows'     => $this->rows,
					'options'  => $this->option_rows,
					'activity' => $this->activity_rows,
				);

				return 1;
			}
			if ( 'COMMIT' === $query ) {
				if ( $this->fail_commit ) {
					return false;
				}
				$this->selection->query( $query );
				$this->snapshot = null;

				return 1;
			}
			if ( 'ROLLBACK' === $query ) {
				if ( $this->throw_rollback ) {
					throw new \RuntimeException( 'rollback threw' );
				}
				if ( $this->fail_rollback ) {
					return false;
				}
				$this->rollback_snapshot();

				return 1;
			}
			if ( preg_match( "/^UPDATE wp_ran_booster_activity SET (.+) WHERE correlation = '([a-f0-9]{32})' AND status = 'incomplete'$/", $query, $matches ) === 1 ) {
				foreach ( $this->activity_rows as &$activity ) {
					if ( $activity['correlation'] !== $matches[2] || 'incomplete' !== $activity['status'] ) {
						continue;
					}
					$set_sql = $matches[1];
					if ( preg_match( "/,\s*sort_at = CASE WHEN deployment_state = 'queued' THEN '([^']+)' ELSE sort_at END/", $set_sql, $case_match ) === 1 ) {
						if ( 'queued' === ( $activity['deployment_state'] ?? null ) ) {
							$activity['sort_at'] = stripslashes( $case_match[1] );
						}
						$set_sql = (string) preg_replace( "/,\s*sort_at = CASE WHEN deployment_state = 'queued' THEN '[^']+' ELSE sort_at END/", '', $set_sql, 1 );
					}
					preg_match_all( "/([a-z_]+) = (?:'((?:\\\\.|[^'])*)'|(NULL)|([0-9]+))/", $set_sql, $assignments, PREG_SET_ORDER );
					foreach ( $assignments as $assignment ) {
						$activity[ $assignment[1] ] = '' !== ( $assignment[3] ?? '' )
							? null
							: ( '' !== ( $assignment[4] ?? '' ) ? (int) $assignment[4] : stripslashes( $assignment[2] ?? '' ) );
					}
					unset( $activity );
					return 1;
				}
				unset( $activity );
				return 0;
			}
			if ( preg_match( "/^INSERT INTO `wp_options` .* SELECT '(ran_booster_updater_lock_owner)', '([^']+)', 'off' FROM `wp_options` AS held WHERE held.option_name = '([^']+)' AND CAST\\(held.option_value AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\) FOR UPDATE ON DUPLICATE KEY UPDATE option_value = '\\2', autoload = 'off'$/", $query, $matches ) === 1 ) {
				if ( ( $this->option_rows[ $matches[3] ] ?? null ) !== $matches[4] ) {
					return 0;
				}
				$this->option_rows[ $matches[1] ] = $matches[2];
				return 1;
			}
			if ( preg_match( "/^INSERT IGNORE INTO `wp_options` .* VALUES \('([^']+)', '([^']+)', 'off'\)$/", $query, $matches ) === 1 ) {
				if ( isset( $this->option_rows[ stripslashes( $matches[1] ) ] ) ) {
					return 0;
				}
				$this->option_rows[ stripslashes( $matches[1] ) ] = stripslashes( $matches[2] );

				return 1;
			}
			if ( preg_match( "/^UPDATE `wp_options` SET option_value = '([^']*)' WHERE option_name = '([^']*)' AND CAST\\(option_value AS BINARY\\) = CAST\\('([^']*)' AS BINARY\\)$/", $query, $matches ) === 1 ) {
				$replacement = stripslashes( $matches[1] );
				$name        = stripslashes( $matches[2] );
				$expected    = stripslashes( $matches[3] );
				if ( ! isset( $this->option_rows[ $name ] ) || ! hash_equals( $expected, $this->option_rows[ $name ] ) ) {
					return 0;
				}
				$this->option_rows[ $name ] = $replacement;

				return 1;
			}
			if ( preg_match( "/^DELETE FROM `wp_options` WHERE option_name = '([^']+)' AND (?:option_value = '([^']+)'|CAST\\(option_value AS BINARY\\) = (?:CAST\\()?'([^']+)'(?: AS BINARY\\))?)$/", $query, $matches ) === 1 ) {
				$name      = stripslashes( $matches[1] );
				$raw_value = $matches[2] ?? '';
				$value     = stripslashes( '' !== $raw_value ? $raw_value : ( $matches[3] ?? '' ) );
				if ( ! isset( $this->option_rows[ $name ] ) || ! hash_equals( $value, $this->option_rows[ $name ] ) ) {
					return 0;
				}
				unset( $this->option_rows[ $name ] );
				if ( null !== $this->on_lock_release ) {
					( $this->on_lock_release )();
				}

				return 1;
			}
			if ( preg_match( '/^UPDATE `[^`]+` SET (.+) WHERE id = (\d+) AND state = \'([^\']+)\'$/', $query, $matches ) === 1 ) {
				$id = (int) $matches[2];
				foreach ( $this->rows as &$row ) {
					if ( (int) $row['id'] !== $id || stripslashes( $matches[3] ) !== $row['state'] ) {
						continue;
					}
					foreach ( explode( ', ', $matches[1] ) as $assignment ) {
						if ( 1 !== preg_match( '/^([a-z_]+) = (NULL|\'(.*)\')$/', $assignment, $parts ) ) {
							\PHPUnit\Framework\Assert::fail( 'Expected a supported SQL assignment.' );
						}
						if ( 'NULL' === $parts[2] ) {
							$row[ $parts[1] ] = null;
						} else {
							if ( ! isset( $parts[3] ) ) {
								\PHPUnit\Framework\Assert::fail( 'Expected the quoted SQL assignment value.' );
							}
							$row[ $parts[1] ] = stripslashes( $parts[3] );
						}
					}
					if ( null !== $this->tamper_update_column ) {
						$row[ $this->tamper_update_column ] = $this->tamper_update_value;
					}
					unset( $row );

					return 1;
				}
				unset( $row );

				return 0;
			}
			if ( preg_match( "/^DELETE FROM `[^`]+` WHERE id IN \\(([\\d, ]+)\\) AND \\(state IN \\('succeeded','failed'\\) OR \\(state = 'needs_attention' AND resolved_at IS NOT NULL AND resolved_by IS NOT NULL\\)\\)$/", $query, $matches ) === 1 ) {
				$ids     = array_map( 'intval', explode( ',', $matches[1] ) );
				$deleted = 0;
				foreach ( $this->rows as $index => $row ) {
					$resolved_attention = 'needs_attention' === $row['state']
						&& null !== ( $row['resolved_at'] ?? null )
						&& null !== ( $row['resolved_by'] ?? null );
					if ( in_array( (int) $row['id'], $ids, true )
						&& ( in_array( $row['state'], array( 'succeeded', 'failed' ), true ) || $resolved_attention ) ) {
						unset( $this->rows[ $index ] );
						++$deleted;
					}
				}
				$this->rows = array_values( $this->rows );

				return $deleted;
			}

			return 0;
		}

		public function in_transaction(): bool {
			return null !== $this->snapshot;
		}

		public function reconnect(): void {
			$this->rollback_snapshot();
			$this->deployment_session = null;
		}

		private function rollback_snapshot(): void {
			$this->selection->query( 'ROLLBACK' );
			if ( null !== $this->snapshot ) {
				$this->rows          = $this->snapshot['rows'];
				$this->option_rows   = $this->snapshot['options'];
				$this->activity_rows = $this->snapshot['activity'];
			}
			$this->snapshot = null;
		}

		/**
		 * @param string|null $query
		 * @param int         $x
		 * @param int         $y
		 */
		public function get_var( $query = null, $x = 0, $y = 0 ): ?string {
			unset( $x, $y );
			$query = (string) $query;
			$this->before_query?->__invoke( $query );
			$this->queries[] = $query;
			if ( 'SELECT @@lower_case_table_names' === $query ) {
				return $this->selection->get_var( $query );
			}
			if ( $this->fail_reads ) {
				$this->last_error = 'database details must not escape';

				return null;
			}
			if ( preg_match( "/FROM `wp_options` WHERE option_name = '([^']+)'/", $query, $matches ) === 1 ) {
				// Mirror WordPress wpdb::get_var(), which returns null for an empty-string column value.
				$value = $this->option_rows[ stripslashes( $matches[1] ) ] ?? null;
				return '' === $value ? null : $value;
			}

			return null;
		}

		/**
		 * @param string|null $query
		 * @param string      $output
		 * @return list<object>|null
		 */
		public function get_results( $query = null, $output = 'OBJECT' ): ?array {
			unset( $output );
			$query = (string) $query;
			if ( str_starts_with( $query, '[' ) ) {
				$data = json_decode( $query, true, 8, JSON_THROW_ON_ERROR );
				if ( 'active_plugins' === ( $data[1][1] ?? null )
					&& ++$this->authority_reads === $this->abort_authority_read ) {
					$this->abort_authority_read = null; // All later reads work again.
					$this->rollback_snapshot(); // InnoDB deadlock victims lose the whole transaction.
					++$this->automatic_rollbacks;
					$this->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
					return null;
				}
				$result           = $this->selection->get_results( $query );
				$this->last_error = $this->selection->last_error;
				return $result;
			}
			if ( 'SHOW COLUMNS FROM `wp_ran_booster_activity`' === $query ) {
				return array_map(
					static fn ( array $column ): object => (object) array(
						'Field'   => $column[0],
						'Type'    => $column[1],
						'Null'    => $column[2],
						'Default' => $column[3],
						'Extra'   => $column[4],
					),
					array(
						array( 'id', 'bigint(20) unsigned', 'NO', null, 'auto_increment' ),
						array( 'correlation', 'char(32)', 'NO', null, '' ),
						array( 'sort_at', 'datetime', 'NO', null, '' ),
						array( 'started_at', 'datetime', 'NO', null, '' ),
						array( 'completed_at', 'datetime', 'YES', null, '' ),
						array( 'provider', 'varchar(32)', 'NO', null, '' ),
						array( 'subject_type', 'varchar(16)', 'NO', null, '' ),
						array( 'subject_identity', 'varbinary(255)', 'NO', null, '' ),
						array( 'adoption_token', 'varbinary(643)', 'YES', null, '' ),
						array( 'context', 'varbinary(2048)', 'NO', null, '' ),
						array( 'context_key', 'char(64)', 'NO', null, '' ),
						array( 'operation', 'varchar(96)', 'NO', null, '' ),
						array( 'purpose', 'varchar(32)', 'YES', null, '' ),
						array( 'provenance', 'varchar(16)', 'NO', null, '' ),
						array( 'actor', 'bigint(20) unsigned', 'NO', null, '' ),
						array( 'status', 'varchar(16)', 'NO', null, '' ),
						array( 'stage', 'varchar(96)', 'NO', '', '' ),
						array( 'reason', 'varchar(96)', 'NO', '', '' ),
						array( 'message', 'text', 'NO', null, '' ),
						array( 'remediation', 'text', 'NO', null, '' ),
						array( 'facts', 'text', 'NO', null, '' ),
						array( 'effect', 'varchar(16)', 'NO', 'none', '' ),
						array( 'deployment_attempt_id', 'bigint(20) unsigned', 'YES', null, '' ),
						array( 'deployment_state', 'varchar(20)', 'YES', null, '' ),
						array( 'deployment_resolved_at', 'datetime', 'YES', null, '' ),
					)
				);
			}
			if ( 'SHOW INDEX FROM `wp_ran_booster_activity`' === $query ) {
				return array_map(
					static fn ( array $index ): object => (object) array(
						'Key_name'     => $index[0],
						'Non_unique'   => $index[1],
						'Seq_in_index' => $index[2],
						'Column_name'  => $index[3],
						'Sub_part'     => null,
					),
					array(
						array( 'PRIMARY', 0, 1, 'id' ),
						array( 'correlation', 0, 1, 'correlation' ),
						array( 'history', 1, 1, 'sort_at' ),
						array( 'history', 1, 2, 'id' ),
						array( 'summary', 1, 1, 'context_key' ),
						array( 'summary', 1, 2, 'purpose' ),
						array( 'summary', 1, 3, 'id' ),
						array( 'deployment_state', 1, 1, 'deployment_state' ),
						array( 'deployment_state', 1, 2, 'deployment_resolved_at' ),
						array( 'deployment_state', 1, 3, 'deployment_attempt_id' ),
						array( 'deployment_state', 1, 4, 'id' ),
						array( 'deployment_decisive', 1, 1, 'deployment_attempt_id' ),
						array( 'deployment_decisive', 1, 2, 'context_key' ),
						array( 'deployment_decisive', 1, 3, 'completed_at' ),
						array( 'deployment_decisive', 1, 4, 'id' ),
					)
				);
			}
			if ( preg_match( "/^SELECT id FROM wp_ran_booster_activity WHERE correlation = '([a-f0-9]{32})'$/", $query, $match ) === 1 ) {
				return array_map( static fn ( array $row ): object => (object) array( 'id' => $row['id'] ), array_values( array_filter( $this->activity_rows, static fn ( array $row ): bool => $row['correlation'] === $match[1] ) ) );
			}
			if ( preg_match( "/^SELECT correlation,operation,provider,subject_type,subject_identity,status,stage,reason,actor,started_at,completed_at,facts,provenance FROM wp_ran_booster_activity WHERE correlation = '([a-f0-9]{32})'$/", $query, $match ) === 1 ) {
				$columns = array( 'correlation', 'operation', 'provider', 'subject_type', 'subject_identity', 'status', 'stage', 'reason', 'actor', 'started_at', 'completed_at', 'facts', 'provenance' );
				return array_map(
					static function ( array $row ) use ( $columns ): object {
						$selected = array();
						foreach ( $columns as $column ) {
							$selected[ $column ] = $row[ $column ] ?? null;
						}
						return (object) $selected;
					},
					array_values( array_filter( $this->activity_rows, static fn ( array $row ): bool => $row['correlation'] === $match[1] ) )
				);
			}
			if ( preg_match( "/^SELECT LEFT\\(facts,4096\\) AS facts FROM wp_ran_booster_activity WHERE correlation = '([a-f0-9]{32})' AND status = 'incomplete' LIMIT 1$/", $query, $match ) === 1 ) {
				$matching = array_values(
					array_filter(
						$this->activity_rows,
						static fn ( array $row ): bool => $row['correlation'] === $match[1] && 'incomplete' === $row['status']
					)
				);
				return array() === $matching ? array() : array( (object) array( 'facts' => substr( (string) ( $matching[0]['facts'] ?? '' ), 0, 4096 ) ) );
			}
			if ( str_contains( $query, 'FROM wp_ran_booster_activity AS activity WHERE' ) && str_contains( $query, 'ORDER BY activity.sort_at DESC,activity.id DESC LIMIT 101' ) ) {
				return array_map( static fn ( array $row ): object => (object) $row, array_reverse( $this->activity_rows ) );
			}
			if ( 'SELECT id FROM wp_ran_booster_activity WHERE id = 0' === $query ) {
				return array();
			}
			if ( 'SHOW ENGINES' === $query ) {
				++$this->capability_reads;

				return array(
					(object) array(
						'Engine'  => 'InnoDB',
						'Support' => $this->innodb_support,
					),
				);
			}
			$this->queries[] = $query;
			if ( $this->fail_reads ) {
				$this->last_error = 'database details must not escape';

				return null;
			}
			if ( preg_match( '/^SELECT \* FROM `[^`]+` WHERE package_type = [12] FOR UPDATE$/', $query ) === 1 ) {
				return array_map( static fn ( string $package, array $row ): object => (object) array_merge( $row, array( 'package' => $package ) ), array_keys( $this->management_rows ), array_values( $this->management_rows ) );
			}
			if ( ( str_starts_with( $query, 'SELECT package, adoption_token' ) || str_starts_with( $query, 'SELECT *' ) ) && preg_match( "/package = '([^']+)' AND CAST\\(package AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $match ) === 1 && $match[1] === $match[2] ) {
				$identifier = stripslashes( $match[1] );
				if ( $this->deadlock_next_management_lock && str_ends_with( $query, ' FOR UPDATE' ) ) {
					$this->deadlock_next_management_lock = false;
					$this->rollback_snapshot(); // InnoDB deadlock victims lose the whole transaction.
					++$this->automatic_rollbacks;
					$this->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
					return null;
				}
				if ( null !== $this->on_management_read ) {
					( $this->on_management_read )();
				}
				return isset( $this->management[ $identifier ] ) ? array(
					(object) array_merge(
						$this->management_rows[ $identifier ] ?? array(),
						array(
							'package'        => $identifier,
							'adoption_token' => $this->management[ $identifier ],
						)
					),
				) : array();
			}
			if ( str_contains( $query, 'COUNT(*) AS total' ) && str_contains( $query, 'GROUP BY state' ) ) {
				$totals = array();
				foreach ( $this->rows as $row ) {
					$state = (string) $row['state'];
					if ( in_array( $state, array( 'queued', 'running' ), true )
						|| ( 'needs_attention' === $state
							&& null === ( $row['resolved_at'] ?? null )
							&& null === ( $row['resolved_by'] ?? null ) ) ) {
						$totals[ $state ] = ( $totals[ $state ] ?? 0 ) + 1;
					}
				}

				return array_map(
					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- compact() consumes both named callback parameters to construct the result row.
					static fn ( string $state, int $total ): object => (object) compact( 'state', 'total' ),
					array_keys( $totals ),
					array_values( $totals )
				);
			}
			if ( str_contains( $query, 'COUNT(*) AS total' ) ) {
				return array( (object) array( 'total' => count( $this->rows ) ) );
			}
			if ( str_contains( $query, 'MAX(created_at) AS received_at' )
				&& preg_match( "/provider = '([^']+)' AND source = 'webhook' AND package_type IN \\('plugin', 'theme'\\) AND provider_repository_id IN \\((.*)\\)\\s+GROUP BY provider_repository_id/s", $query, $matches ) === 1 ) {
				preg_match_all( "/'((?:\\\\.|[^'])*)'/", $matches[2], $id_matches );
				$wanted = array_map( 'stripslashes', $id_matches[1] );
				$latest = array();
				foreach ( $this->rows as $row ) {
					if ( stripslashes( $matches[1] ) !== $row['provider'] || 'webhook' !== $row['source'] || ! in_array( $row['package_type'], array( 'plugin', 'theme' ), true ) || ! in_array( $row['provider_repository_id'], $wanted, true ) ) {
						continue;
					}
					$latest[ $row['provider_repository_id'] ] = max( $latest[ $row['provider_repository_id'] ] ?? '', (string) $row['created_at'] );
				}

				return array_map(
					static fn ( string $id, string $received_at ): object => (object) array(
						'provider_repository_id' => $id,
						'received_at'            => $received_at,
					),
					array_keys( $latest ),
					array_values( $latest )
				);
			}
			if ( str_contains( $query, 'MAX(latest.id)' )
				&& preg_match( "/latest\\.package_type = '([^']+)' AND latest\\.package_slug = '([^']+)'/", $query, $matches ) === 1 ) {
				$rows = array_values(
					array_filter(
						$this->rows,
						static fn ( array $row ): bool => stripslashes( $matches[1] ) === $row['package_type']
							&& stripslashes( $matches[2] ) === $row['package_slug']
					)
				);
				if ( preg_match( "/LOCATE\\(CAST\\('((?:\\\\.|[^'])*)' AS BINARY\\), CAST\\(latest\\.request_json AS BINARY\\)\\)/", $query, $fragment_match ) === 1 ) {
					$fragment = stripslashes( $fragment_match[1] );
					$rows     = array_values( array_filter( $rows, static fn ( array $row ): bool => str_contains( (string) $row['request_json'], $fragment ) ) );
				}
				usort( $rows, static fn ( array $a, array $b ): int => $b['id'] <=> $a['id'] );
				$selected = array();
				if ( isset( $rows[0] ) ) {
					$selected[ $rows[0]['id'] ] = $rows[0];
				}
				foreach ( $rows as $row ) {
					if ( 'succeeded' === $row['state'] ) {
						$selected[ $row['id'] ] = $row;
						break;
					}
				}
				if ( str_contains( $query, 'MAX(attention.id)' )
					&& str_contains( $query, '(attention.resolved_at IS NULL OR attention.resolved_by IS NULL)' ) ) {
					foreach ( $rows as $row ) {
						if ( 'needs_attention' === $row['state']
							&& ( null === ( $row['resolved_at'] ?? null ) || null === ( $row['resolved_by'] ?? null ) ) ) {
							$selected[ $row['id'] ] = $row;
							break;
						}
					}
				}
				krsort( $selected, SORT_NUMERIC );

				return array_map( static fn ( array $row ): object => (object) $row, array_values( $selected ) );
			}
			if ( str_contains( $query, 'PARTITION BY target_idx' )
				&& preg_match( "/WHERE package_type = '([^']+)'/", $query, $type_match ) === 1 ) {
				preg_match_all( "/WHEN package_slug = '([^']+)' AND LOCATE\\(CAST\\('((?:\\\\.|[^'])*)' AS BINARY\\), CAST\\(request_json AS BINARY\\)\\) > 0 THEN (\\d+)/", $query, $case_matches, PREG_SET_ORDER );
				$type              = stripslashes( $type_match[1] );
				$include_attention = str_contains( $query, 'attention_rn = 1' )
					&& str_contains( $query, '(resolved_at IS NULL OR resolved_by IS NULL)' );
				$selected          = array();
				foreach ( $case_matches as $case ) {
					$slug     = stripslashes( $case[1] );
					$fragment = stripslashes( $case[2] );
					$matching = array_values(
						array_filter(
							$this->rows,
							static fn ( array $row ): bool => $type === $row['package_type']
								&& $slug === $row['package_slug']
								&& str_contains( (string) $row['request_json'], $fragment )
						)
					);
					usort( $matching, static fn ( array $a, array $b ): int => $b['id'] <=> $a['id'] );
					if ( isset( $matching[0] ) ) {
						$selected[ $matching[0]['id'] ] = $matching[0];
					}
					foreach ( $matching as $row ) {
						if ( 'succeeded' === $row['state'] ) {
							$selected[ $row['id'] ] = $row;
							break;
						}
					}
					if ( $include_attention ) {
						foreach ( $matching as $row ) {
							if ( 'needs_attention' === $row['state']
								&& ( null === ( $row['resolved_at'] ?? null ) || null === ( $row['resolved_by'] ?? null ) ) ) {
								$selected[ $row['id'] ] = $row;
								break;
							}
						}
					}
				}
				krsort( $selected, SORT_NUMERIC );

				return array_map( static fn ( array $row ): object => (object) $row, array_values( $selected ) );
			}
			if ( str_contains( $query, 'attempts.finished_at IS NOT NULL' )
				&& preg_match( "/attempts\\.package_type = '([^']+)'\\s+AND attempts\\.package_slug = '([^']+)'/", $query, $matches ) === 1 ) {
				$rows = array_values(
					array_filter(
						$this->rows,
						static fn ( array $row ): bool => stripslashes( $matches[1] ) === $row['package_type']
							&& stripslashes( $matches[2] ) === $row['package_slug']
							&& in_array( (string) $row['state'], array( 'succeeded', 'failed', 'needs_attention' ), true )
							&& null !== ( $row['finished_at'] ?? null )
					)
				);
				if ( preg_match( "/LOCATE\\(CAST\\('((?:\\\\.|[^'])*)' AS BINARY\\), CAST\\(attempts\\.request_json AS BINARY\\)\\)/", $query, $fragment_match ) === 1 ) {
					$fragment = stripslashes( $fragment_match[1] );
					$rows     = array_values( array_filter( $rows, static fn ( array $row ): bool => str_contains( (string) $row['request_json'], $fragment ) ) );
				}
				if ( preg_match( '/attempts\.outcome_code IN \(([^)]+)\)/', $query, $codes_match ) === 1 ) {
					preg_match_all( "/'((?:\\\\.|[^'])*)'/", $codes_match[1], $code_items );
					$allowed = array_map( 'stripslashes', $code_items[1] );
					$rows    = array_values( array_filter( $rows, static fn ( array $row ): bool => in_array( (string) ( $row['outcome_code'] ?? '' ), $allowed, true ) ) );
				}
				if ( preg_match( "/COALESCE\\(attempts\\.finished_at, attempts\\.created_at\\) < '([^']+)' OR \\(COALESCE\\(attempts\\.finished_at, attempts\\.created_at\\) = '([^']+)' AND attempts\\.id < (\\d+)\\)/", $query, $cursor_match ) === 1 ) {
					$before_at = stripslashes( $cursor_match[1] );
					$before_id = (int) $cursor_match[3];
					$rows      = array_values(
						array_filter(
							$rows,
							static function ( array $row ) use ( $before_at, $before_id ): bool {
								$completed = (string) ( $row['finished_at'] ?? $row['created_at'] ?? '' );
								return $completed < $before_at || ( $completed === $before_at && (int) $row['id'] < $before_id );
							}
						)
					);
				} elseif ( preg_match( '/attempts\.id < (\d+)/', $query, $before_match ) === 1 ) {
					$before_id = (int) $before_match[1];
					$rows      = array_values( array_filter( $rows, static fn ( array $row ): bool => (int) $row['id'] < $before_id ) );
				}
				if ( str_contains( $query, 'ORDER BY COALESCE(attempts.finished_at, attempts.created_at) DESC, attempts.id DESC' ) ) {
					usort(
						$rows,
						static fn ( array $a, array $b ): int => array( (string) ( $b['finished_at'] ?? $b['created_at'] ?? '' ), (int) $b['id'] )
							<=> array( (string) ( $a['finished_at'] ?? $a['created_at'] ?? '' ), (int) $a['id'] )
					);
				} else {
					usort( $rows, static fn ( array $a, array $b ): int => $b['id'] <=> $a['id'] );
				}
				if ( preg_match( '/LIMIT (\d+)/', $query, $limit_match ) === 1 ) {
					$rows = array_slice( $rows, 0, (int) $limit_match[1] );
				}

				return array_map( static fn ( array $row ): object => (object) $row, $rows );
			}
			if ( str_contains( $query, "WHERE provider = 'gh' AND (state = 'running' OR (state = 'needs_attention' AND (resolved_at IS NULL OR resolved_by IS NULL)))" ) ) {
				$blocked = array_filter( $this->rows, static fn ( array $row ): bool => 'gh' === $row['provider'] && self::is_blocking_attempt( $row ) );
				return array_map( static fn ( array $row ): object => (object) array( 'id' => $row['id'] ), array_slice( array_values( $blocked ), 0, 1 ) );
			}
			if ( str_contains( $query, "WHERE queued.state = 'queued'" )
				&& str_contains( $query, 'AND NOT EXISTS' )
				&& str_contains( $query, 'blocker.package_type = queued.package_type' )
				&& str_contains( $query, 'blocker.package_slug = queued.package_slug' ) ) {
				$blocked = array();
				foreach ( $this->rows as $row ) {
					if ( self::is_blocking_attempt( $row ) ) {
						$blocked[ $row['package_type'] . "\0" . $row['package_slug'] ] = true;
					}
				}
				$rows = array_values(
					array_filter(
						$this->rows,
						static fn ( array $row ): bool => 'queued' === $row['state']
							&& ! isset( $blocked[ $row['package_type'] . "\0" . $row['package_slug'] ] )
					)
				);
				usort( $rows, static fn ( array $a, array $b ): int => array( $a['created_at'], $a['id'] ) <=> array( $b['created_at'], $b['id'] ) );
				if ( preg_match( '/LIMIT (\d+)/', $query, $matches ) === 1 ) {
					$rows = array_slice( $rows, 0, (int) $matches[1] );
				}

				return array_map( static fn ( array $row ): object => (object) $row, $rows );
			}
			$rows = $this->rows;
			if ( preg_match( "/correlation_id = '([^']+)'/", $query, $matches ) === 1 ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => stripslashes( $matches[1] ) === $row['correlation_id'] );
			}
			if ( preg_match( '/\bid = (\d+)/', $query, $matches ) === 1 ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => (int) $row['id'] === (int) $matches[1] );
			}
			if ( preg_match( '/\bid IN \(([\d, ]+)\)/', $query, $matches ) === 1 ) {
				$ids  = array_map( 'intval', explode( ',', $matches[1] ) );
				$rows = array_filter( $rows, static fn ( array $row ): bool => in_array( (int) $row['id'], $ids, true ) );
			}
			if ( preg_match( "/provider = '([^']+)'/", $query, $matches ) === 1 ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => stripslashes( $matches[1] ) === $row['provider'] );
			}
			if ( preg_match( "/provider = '([^']+)' AND delivery_id = '([^']+)'/", $query, $matches ) === 1 ) {
				$rows = array_filter(
					$rows,
					static fn ( array $row ): bool => stripslashes( $matches[1] ) === $row['provider']
						&& stripslashes( $matches[2] ) === $row['delivery_id']
				);
			}
			if ( str_contains( $query, "state = 'queued'" ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => 'queued' === $row['state'] );
			}
			if ( str_contains( $query, "state = 'running' OR (state = 'needs_attention' AND (resolved_at IS NULL OR resolved_by IS NULL))" ) ) {
				$rows = array_filter( $rows, self::is_blocking_attempt( ... ) );
			} elseif ( str_contains( $query, "state = 'needs_attention' AND (resolved_at IS NULL OR resolved_by IS NULL)" ) ) {
				$rows = array_filter( $rows, self::is_unresolved_needs_attention( ... ) );
			}
			if ( str_contains( $query, "state IN ('queued','running')" ) ) {
				$rows = array_filter(
					$rows,
					static fn ( array $row ): bool => in_array( $row['state'], array( 'queued', 'running' ), true )
						|| ( 'needs_attention' === $row['state']
							&& null === ( $row['resolved_at'] ?? null )
							&& null === ( $row['resolved_by'] ?? null ) )
				);
			}
			if ( str_contains( $query, "state IN ('succeeded','failed')" ) ) {
				$rows = array_filter(
					$rows,
					static fn ( array $row ): bool => in_array( $row['state'], array( 'succeeded', 'failed' ), true )
						|| ( 'needs_attention' === $row['state']
							&& null !== ( $row['resolved_at'] ?? null )
							&& null !== ( $row['resolved_by'] ?? null ) )
				);
			}
			if ( str_contains( $query, "source = 'webhook'" ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => 'webhook' === $row['source'] );
			}
			if ( str_contains( $query, "package_type IN ('plugin', 'theme')" ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => in_array( $row['package_type'], array( 'plugin', 'theme' ), true ) );
			}
			if ( preg_match( "/package_type = '([^']+)'/", $query, $type_match ) === 1 ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => stripslashes( $type_match[1] ) === $row['package_type'] );
			}
			if ( preg_match( "/package_type = '([^']+)' AND package_slug = '([^']+)'/", $query, $matches ) === 1 ) {
				$rows = array_filter(
					$rows,
					static fn ( array $row ): bool => stripslashes( $matches[1] ) === $row['package_type']
						&& stripslashes( $matches[2] ) === $row['package_slug']
				);
			}
			if ( preg_match( "/created_at < '([^']+)'/", $query, $matches ) === 1 ) {
				$cutoff = stripslashes( $matches[1] );
				$rows   = array_filter( $rows, static fn ( array $row ): bool => $row['created_at'] < $cutoff );
			}
			if ( preg_match( '/id < (\d+)/', $query, $matches ) === 1 ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => (int) $row['id'] < (int) $matches[1] );
			}
			if ( preg_match( '/id > (\d+)/', $query, $matches ) === 1 ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => (int) $row['id'] > (int) $matches[1] );
			}
			if ( str_contains( $query, 'mutation_started_at IS NOT NULL' ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => null !== ( $row['mutation_started_at'] ?? null ) );
			}
			if ( str_contains( $query, 'ORDER BY created_at, id' ) || str_contains( $query, 'ORDER BY created_at ASC, id ASC' ) ) {
				usort( $rows, static fn ( array $a, array $b ): int => array( $a['created_at'], $a['id'] ) <=> array( $b['created_at'], $b['id'] ) );
			} elseif ( str_contains( $query, 'ORDER BY created_at DESC, id DESC' ) ) {
				usort( $rows, static fn ( array $a, array $b ): int => array( $b['created_at'], $b['id'] ) <=> array( $a['created_at'], $a['id'] ) );
			} elseif ( str_contains( $query, 'ORDER BY id DESC' ) ) {
				usort( $rows, static fn ( array $a, array $b ): int => $b['id'] <=> $a['id'] );
			} elseif ( str_contains( $query, 'ORDER BY id' ) ) {
				usort( $rows, static fn ( array $a, array $b ): int => $a['id'] <=> $b['id'] );
			} elseif ( str_contains( $query, 'ORDER BY package_type, package_slug' ) ) {
				usort( $rows, static fn ( array $a, array $b ): int => array( $a['package_type'], $a['package_slug'] ) <=> array( $b['package_type'], $b['package_slug'] ) );
			}
			if ( preg_match( '/LIMIT (\d+)/', $query, $matches ) === 1 ) {
				$rows = array_slice( array_values( $rows ), 0, (int) $matches[1] );
			}

			return array_map( static fn ( array $row ): object => (object) $row, array_values( $rows ) );
		}

		/** @param array<string, mixed> $row */
		private static function is_blocking_attempt( array $row ): bool {
			return 'running' === $row['state'] || self::is_unresolved_needs_attention( $row );
		}

		/** @param array<string, mixed> $row */
		private static function is_unresolved_needs_attention( array $row ): bool {
			return 'needs_attention' === $row['state']
				&& ( null === ( $row['resolved_at'] ?? null ) || null === ( $row['resolved_by'] ?? null ) );
		}
	}
}
