<?php
/**
 * In-memory branch-check evidence store backed by an in-memory branch activity connection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Deployment\RepositoryBranchCheckEvidenceStore;

final class DashboardBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {
	public \RAN\Tests\Support\BranchActivityConnection $database;

	public function __construct() {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$this->database                          = new \RAN\Tests\Support\BranchActivityConnection();
		parent::__construct( new \RAN\Activity\ActivityStore( $this->database, 'test_activity' ) );
	}

	/** @var array<string, mixed> */
	private array $records = array();

	/** @return array<array-key, mixed> */
	protected function read_option(): array {
		return $this->records;
	}

	protected function write_option( mixed $expected, array $records ): bool {
		if ( $expected !== $this->records ) {
			return false;
		}
		$this->records = $records;
		return true;
	}
}
