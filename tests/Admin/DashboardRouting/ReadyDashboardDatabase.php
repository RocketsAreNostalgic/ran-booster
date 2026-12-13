<?php
/**
 * Database lifecycle double reporting a ready schema for dashboard routing tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Storage\Database;

final class ReadyDashboardDatabase extends Database {
	public function __construct() {
	}

	public function require_ready(): void {
	}
}
