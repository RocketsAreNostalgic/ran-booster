<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Storage\Database;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;

require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Logging/LoggingWordPressFunctions.php';

final class DeploymentAdminPresenterUtcTest extends TestCase {

	#[Before]
	protected function prepare_state(): void {
		$_GET                                    = array();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	#[After]
	protected function cleanup_state(): void {
		$_GET = array();
	}

	public function test_activity_cursor_parses_utc_timestamps_across_local_dst_gaps(): void {
		$filter_key        = hash( 'sha256', '' );
		$previous_timezone = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC cursor parsing is independent of the PHP process timezone.
		date_default_timezone_set( 'America/New_York' );
		try {
			// 2026-03-08 02:30:00 is valid UTC but skipped in America/New_York (spring-forward DST gap).
			$activity                 = new ActivityConnection();
			$activity->read_results   = array(
				array(),
				array(),
				array(),
			);
			$attempts                 = new DeploymentAttemptRepository(
				new AttemptRepositoryDatabase(),
				'wp_ran_booster_deployment_attempts',
				database_lifecycle: $this->createStub( Database::class )
			);
			$presenter                = new DeploymentAdminPresenter(
				attempts: $attempts,
				activity_store: new ActivityStore( $activity )
			);
			$_GET['before']           = 'v1|' . $filter_key . '|2026-03-08 02:30:00|activity|42';
			$valid_dst_gap_utc_result = $presenter->activity();

			self::assertFalse( $valid_dst_gap_utc_result['unavailable'] );
			self::assertTrue( $valid_dst_gap_utc_result['has_cursor'] );
			$history_query = end( $activity->queries );
			self::assertIsString( $history_query );
			self::assertStringContainsString( '(sort_at < %s OR (sort_at = %s AND id < %d))', $history_query );
			$last_prepared = end( $activity->prepared );
			self::assertIsArray( $last_prepared );
			self::assertSame( array( '2026-03-08 02:30:00', '2026-03-08 02:30:00', 42 ), $last_prepared['args'] );

			// Genuinely invalid UTC calendar dates are still rejected.
			$invalid_activity               = new ActivityConnection();
			$invalid_activity->read_results = array( array(), array() );
			$invalid_presenter              = new DeploymentAdminPresenter(
				attempts: $attempts,
				activity_store: new ActivityStore( $invalid_activity )
			);
			$_GET['before']                 = 'v1|' . $filter_key . '|2026-02-30 12:00:00|activity|42';
			$invalid_result                 = $invalid_presenter->activity();

			self::assertTrue( $invalid_result['unavailable'] );
			self::assertSame( array(), $invalid_result['items'] );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $previous_timezone );
		}
	}
}
