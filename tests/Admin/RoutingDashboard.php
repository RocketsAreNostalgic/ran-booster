<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use RAN\Dashboard;

final class RoutingDashboard extends Dashboard {

	/** @var list<array{view: string, data: array<string, mixed>}> */
	private array $rendered = array();

	/**
	 * @param array<string, mixed> $data
	 * @return array{view: string, data: array<string, mixed>}
	 */
	protected function render( string $view, array $data = array() ): array {
		$this->rendered[] = array(
			'view' => $view,
			'data' => $data,
		);

		return $this->rendered[ array_key_last( $this->rendered ) ];
	}
}
