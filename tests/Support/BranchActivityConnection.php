<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

/** In-memory SQL boundary for branch verification and history lifecycle tests. */
final class BranchActivityConnection extends \wpdb {
	/** @var array<int,array<string,mixed>> */
	public array $records = array();
	/** @var array<string,list<mixed>> */
	private array $arguments   = array();
	public bool $fail_read     = false;
	public bool $fail_insert   = false;
	public bool $fail_complete = false;

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		$query                     = (string) $query;
		$this->arguments[ $query ] = array_values( $arguments );
		return $query;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 */
	public function insert( $table, $data, $format = null ): int|false {
		unset( $format );
		if ( 'test_activity' !== $table ) {
			throw new \RuntimeException( 'Unexpected activity table.' );
		}
		if ( $this->fail_insert ) {
			return false;
		}
		$id                   = count( $this->records ) + 1;
		$this->records[ $id ] = $data + array( 'id' => $id );
		return 1;
	}

	/**
	 * @param string $query
	 * @return int|false
	 */
	public function query( $query ) {
		$query = (string) $query;
		$args  = $this->arguments[ $query ] ?? array();
		if ( str_contains( $query, 'SET status =' ) ) {
			if ( $this->fail_complete ) {
				return false;
			}
			$id = (int) $args[7];
			foreach ( array( 'status', 'reason', 'message', 'remediation', 'facts', 'effect', 'completed_at' ) as $index => $key ) {
				$this->records[ $id ][ $key ] = $args[ $index ];
			}
		}
		return 1;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): mixed {
		unset( $output );
		$query = (string) $query;
		if ( $this->fail_read ) {
			return false;
		}
		$args = $this->arguments[ $query ] ?? end( $this->arguments );
		$args = is_array( $args ) ? $args : array();
		if ( str_contains( $query, 'WHERE correlation =' ) ) {
			return array( array( 'id' => count( $this->records ) ) );
		}
		$rows = array_reverse( $this->records );
		return array_slice(
			array_values(
				array_filter(
					$rows,
					static function ( array $row ) use ( $args, $query ): bool {
						if ( str_contains( $query, "effect <> 'none'" ) && 'none' === ( $row['effect'] ?? 'none' ) ) {
							return false;
						}
						foreach ( array(
							'subject_type'     => 1,
							'subject_identity' => 2,
							'adoption_token'   => 3,
							'context'          => 4,
							'purpose'          => 5,
						) as $key => $index ) {
							if ( ( $row[ $key ] ?? null ) !== ( $args[ $index ] ?? null ) ) {
								return false;
							}
						}
						return true;
					}
				)
			),
			0,
			1
		);
	}
}
