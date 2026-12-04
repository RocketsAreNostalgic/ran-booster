<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

use RAN\Storage\DeploymentWriteConnection;

/** Scripted connection makes failed reads and conditional-write races explicit. */
final class ActivityConnection implements DeploymentWriteConnection {
	/** A scripted row's completion time that stands for the one the store's own write took from the clock. */
	public const WRITTEN = '(written)';
	/** @var list<array{sql:string,args:list<mixed>}> */
	public array $prepared = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>> */
	public array $inserted = array();
	/** @var list<mixed> */
	public array $read_results = array();
	/** @var list<int|false> */
	public array $query_results = array();
	/** @var list<string> */
	public array $insert_tables      = array();
	public ?\Throwable $read_failure = null;
	public bool $fail_insert         = false;
	public string|null $engine       = 'InnoDB';
	/** @var list<array{index_name:string,non_unique:int,columns:string,prefixes:int}>|null */
	public ?array $indexes = array(
		array(
			'index_name' => 'PRIMARY',
			'non_unique' => 0,
			'columns'    => 'id',
			'prefixes'   => 0,
		),
		array(
			'index_name' => 'correlation',
			'non_unique' => 0,
			'columns'    => 'correlation',
			'prefixes'   => 0,
		),
		array(
			'index_name' => 'history',
			'non_unique' => 1,
			'columns'    => 'sort_at,id',
			'prefixes'   => 0,
		),
		array(
			'index_name' => 'summary',
			'non_unique' => 1,
			'columns'    => 'context_key,purpose,id',
			'prefixes'   => 0,
		),
	);

	public function prepare( string $query, mixed ...$arguments ): mixed {
		$this->prepared[] = array(
			'sql'  => $query,
			'args' => array_values( $arguments ),
		);
		return $query;
	}

	public function get_results( string $query ): mixed {
		$this->queries[] = $query;
		if ( null !== $this->read_failure ) {
			throw $this->read_failure;
		}
		if ( str_contains( $query, 'information_schema.TABLES' ) ) {
			return array( (object) array( 'engine' => $this->engine ) );
		}
		if ( str_contains( $query, 'information_schema.STATISTICS' ) ) {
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
				// A deployment needing attention sets only its completion time after the stage, message and facts.
				return (string) $write['args'][ str_contains( $write['sql'], 'completed_at IS NULL' ) ? 3 : 6 ];
			}
		}
		return null;
	}

	public function query( string $query ): mixed {
		$this->queries[] = $query;
		return array_shift( $this->query_results ) ?? 1;
	}

	public function insert( string $table, array $data ): mixed {
		if ( $this->fail_insert ) {
			return false;
		}
		$this->insert_tables[] = $table;
		$this->inserted[]      = $data;
		return 1;
	}
}
