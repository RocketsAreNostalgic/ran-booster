<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use RAN\Tests\Storage\SelectionDatabase;

/** Adds the independently mutable authoritative WordPress active list to the SQL double. */
final class SelectionContextDatabase extends \wpdb {
	public SelectionDatabase $selection;
	public string $active_bytes = 'a:0:{}';
	public bool $fail_active    = false;
	public int $active_reads    = 0;
	/** @var list<object> */
	public array $attempt_rows = array();
	/** @var \Closure():void|null */
	public ?\Closure $on_active_read = null;
	public function __construct() {
		$this->selection = new SelectionDatabase();
	}
	/**
	 * @param string $query
	 * @return int|bool
	 */
	public function query( $query ) {
		return $this->selection->query( $query );
	}
	public function get_charset_collate(): string {
		return '';
	}
	/** @param string $value */
	public function esc_like( $value ): string {
		return (string) $value;
	}
	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		return $this->selection->prepare( $query, ...$arguments );
	}
	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ): string {
		return $this->selection->get_var( $query, $x, $y );
	}
	/**
	 * @param string|null $query
	 * @param string      $output
	 * @param int         $y
	 */
	public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): object {
		return $this->selection->get_row( $query, $output, $y );
	}
	/**
	 * @param string|null $query
	 * @param string      $output
	 * @return list<object>
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): array {
		unset( $output );
		$query = (string) $query;
		$data  = json_decode( $query, true, 8, JSON_THROW_ON_ERROR );
		if ( is_array( $data ) && 'wp_ran_booster_deployment_attempts' === ( $data[1][0] ?? null ) ) {
			return $this->attempt_rows;
		}
		if ( is_array( $data ) && is_array( $data[1] ?? null ) && 'active_plugins' === ( $data[1][1] ?? null ) ) {
			++$this->active_reads;
			if ( null !== $this->on_active_read ) {
				( $this->on_active_read )();
			}
			if ( $this->fail_active ) {
				$this->last_error = 'fixture read failure';
			}
			return array(
				(object) array(
					'option_name'  => 'active_plugins',
					'option_value' => $this->active_bytes,
				),
			);
		}
		return $this->selection->get_results( $query );
	}
}
