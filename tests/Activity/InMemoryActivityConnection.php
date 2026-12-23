<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

/** Keeps real rows so the store's own insert, completion, discard and summary SQL decide what a test sees. */
final class InMemoryActivityConnection extends \wpdb {
	/** @var list<array<string,mixed>> */
	public array $rows       = array();
	public bool $fail_reads  = false;
	public bool $fail_insert = false;

	public function __construct() {
	}

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		return (string) preg_replace_callback(
			'/%[sd]/',
			static function () use ( &$arguments ): string {
				$value = array_shift( $arguments );
				return is_int( $value ) ? (string) $value : "'" . addslashes( (string) $value ) . "'";
			},
			(string) $query
		);
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 */
	public function insert( $table, $data, $format = null ): int|false {
		unset( $table, $format );
		if ( $this->fail_insert ) {
			return false;
		}
		$this->rows[] = array_merge(
			array(
				'stage'        => '',
				'reason'       => '',
				'effect'       => 'none',
				'completed_at' => null,
			),
			$data,
			array( 'id' => count( $this->rows ) + 1 )
		);
		return 1;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): mixed {
		unset( $output );
		$query = (string) $query;
		if ( 1 === preg_match( "/WHERE correlation = '([a-f0-9]+)'/", $query, $match ) ) {
			return array_map( static fn ( array $row ): object => (object) array( 'id' => $row['id'] ), array_values( array_filter( $this->rows, static fn ( array $row ): bool => $row['correlation'] === $match[1] ) ) );
		}
		if ( $this->fail_reads && ! str_contains( $query, 'correlation' ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^SELECT correlation,operation,\S+ FROM \S+ WHERE id = (\d+)$/', $query, $match ) ) {
			$found = array_values( array_filter( $this->rows, static fn ( array $row ): bool => $row['id'] === (int) $match[1] ) );
			return array_map( static fn ( array $row ): object => (object) ( $row + array( 'stage' => null ) ), $found );
		}
		if ( 1 === preg_match( '/AS own WHERE own\.id = (\d+)\) AND id < (\d+) ORDER BY id DESC LIMIT 1/', $query, $match ) ) {
			$key   = $this->rows[ (int) $match[1] - 1 ]['context_key'] ?? null;
			$older = array_values( array_filter( array_reverse( $this->rows ), static fn ( array $row ): bool => $row['context_key'] === $key && $row['id'] < (int) $match[2] ) );
			return array() === $older ? array() : array( (object) array_intersect_key( $older[0], array_flip( array( 'status', 'reason', 'started_at' ) ) ) );
		}
		if ( 1 === preg_match( "/WHERE context_key = '([a-f0-9]+)'/", $query, $match ) ) {
			$rows = array_filter( array_reverse( $this->rows ), static fn ( array $row ): bool => $row['context_key'] === $match[1] && ( ! str_contains( $query, "effect <> 'none'" ) || 'none' !== $row['effect'] ) );
			if ( str_contains( $query, "ORDER BY status = 'skipped', id DESC" ) ) {
				usort( $rows, static fn ( array $a, array $b ): int => 'skipped' === $a['status'] && 'skipped' !== $b['status'] ? 1 : ( 'skipped' !== $a['status'] && 'skipped' === $b['status'] ? -1 : $b['id'] <=> $a['id'] ) );
			}
			return array_map( static fn ( array $row ): object => (object) $row, array_slice( array_values( $rows ), 0, 1 ) );
		}
		return array();
	}

	/**
	 * @param string $query
	 * @return int|false
	 */
	public function query( $query ) {
		$query = (string) $query;
		if ( 1 === preg_match( "/^DELETE FROM \\S+ WHERE id = (\\d+) AND status = 'incomplete'$/", $query, $match ) ) {
			$id = (int) $match[1];
			foreach ( $this->rows as $row ) {
				if ( $row['id'] === $id && 'incomplete' === $row['status'] ) {
					$this->rows = array_values( array_filter( $this->rows, static fn ( array $kept ): bool => $kept['id'] !== $id ) );
					return 1;
				}
			}
			return 0;
		}
		if ( 1 === preg_match( "/^UPDATE \\S+ SET status = '(.*?)', reason = '(.*?)', message = '.*?', remediation = '.*?', facts = '(.*?)', effect = '(.*?)', completed_at = '(.*?)', deployment_attempt_id = (NULL|\\d+), deployment_state = (NULL|'[^']*'), deployment_resolved_at = (NULL|'[^']*') WHERE id = (\\d+) AND status = 'incomplete'$/s", $query, $match ) ) {
			foreach ( $this->rows as $index => $row ) {
				if ( $row['id'] === (int) $match[9] && 'incomplete' === $row['status'] ) {
					$this->rows[ $index ]['status']                 = $match[1];
					$this->rows[ $index ]['reason']                 = $match[2];
					$this->rows[ $index ]['facts']                  = stripslashes( $match[3] );
					$this->rows[ $index ]['effect']                 = $match[4];
					$this->rows[ $index ]['completed_at']           = $match[5];
					$this->rows[ $index ]['deployment_attempt_id']  = 'NULL' === $match[6] ? null : (int) $match[6];
					$this->rows[ $index ]['deployment_state']       = 'NULL' === $match[7] ? null : trim( $match[7], "'" );
					$this->rows[ $index ]['deployment_resolved_at'] = 'NULL' === $match[8] ? null : trim( $match[8], "'" );
					return 1;
				}
			}
			return 0;
		}
		if ( 1 === preg_match( "/^UPDATE \\S+ SET stage = '((?:[^'\\\\]|\\\\.)*)', message = '((?:[^'\\\\]|\\\\.)*)'(?:, completed_at = '(.*?)')? WHERE id = (\\d+) AND status = 'incomplete'( AND completed_at IS NULL)?$/s", $query, $match ) ) {
			foreach ( $this->rows as $index => $row ) {
				if ( $row['id'] === (int) $match[4] && 'incomplete' === $row['status'] && ( '' === ( $match[5] ?? '' ) || null === $row['completed_at'] ) ) {
					$this->rows[ $index ]['stage']   = stripslashes( $match[1] );
					$this->rows[ $index ]['message'] = stripslashes( $match[2] );
					if ( '' !== $match[3] ) {
						$this->rows[ $index ]['completed_at'] = $match[3];
					}
					return 1;
				}
			}
			return 0;
		}
		return false;
	}
}
