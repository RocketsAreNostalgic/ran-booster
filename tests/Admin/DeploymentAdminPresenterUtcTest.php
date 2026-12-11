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

	public function test_package_activity_batches_queries_across_multiple_packages_and_past_fifty(): void {
		$packages        = array();
		$attempt_db      = new AttemptRepositoryDatabase();
		$activity_conn   = new ActivityConnection();
		$evidence        = new \RAN\Admin\RepositoryBranchCheckEvidenceStore();
		$chunk1_latest   = array();
		$chunk1_observed = array();
		$chunk1_estab    = array();
		$chunk1_earlier  = array();
		$chunk2_latest   = array();
		$chunk2_observed = array();
		$chunk2_estab    = array();
		$chunk2_earlier  = array();

		for ( $index = 1; $index <= 55; ++$index ) {
			$slug       = 'pkg-' . $index;
			$identifier = $slug . '/' . $slug . '.php';
			$repo_id    = (string) ( 5000 + $index );
			$token      = sprintf( 'gh:%s:11111111-1111-4111-8111-%012d', $repo_id, $index );
			$is_release = 0 === $index % 5;
			$plugin     = \RAN\Plugin::from_wp_array(
				$identifier,
				array(
					'Name'        => 'Package ' . $index,
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Package ' . $index,
					'AuthorName'  => '',
				)
			);
			$plugin->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/' . $slug, $repo_id, 'main' ) );
			$plugin->set_adoption_token( $token );
			$plugin->set_source( $is_release ? \RAN\PackageSource::RELEASE_ASSET : \RAN\PackageSource::BRANCH, 1 );
			$plugin->set_deployment_policy( $is_release ? \RAN\Deployment\DeploymentPolicy::DISABLED : \RAN\Deployment\DeploymentPolicy::MANUAL );
			$packages[] = $plugin;

			$purpose = $is_release ? 'release.check' : 'branch.check';
			$capture = $evidence->activity_context( 'plugin', $plugin, $purpose );
			$ctx_key = hash( 'sha256', 'plugin' . "\0" . $capture['subject_identity'] . "\0" . (string) $capture['adoption_token'] . "\0" . $capture['context'] );
			if ( 1 === $index ) {
				$chunk1_latest[] = (object) array(
					'id'               => '101',
					'context_key'      => $ctx_key,
					'subject_type'     => 'plugin',
					'subject_identity' => $capture['subject_identity'],
					'adoption_token'   => $capture['adoption_token'],
					'context'          => $capture['context'],
					'purpose'          => $purpose,
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-01 10:00:00',
				);
			}
			if ( 5 === $index ) {
				$chunk1_estab[] = (object) array(
					'id'               => '105',
					'subject_type'     => 'plugin',
					'subject_identity' => $capture['subject_identity'],
					'adoption_token'   => $capture['adoption_token'],
					'purpose'          => $purpose,
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-01 11:00:00',
				);
			}
			if ( 55 === $index ) {
				$chunk2_earlier[] = (object) array(
					'id'               => '155',
					'subject_type'     => 'plugin',
					'subject_identity' => $capture['subject_identity'],
					'adoption_token'   => $capture['adoption_token'],
					'purpose'          => $purpose,
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-01 12:00:00',
				);
			}
		}

		// Two summary chunks (50 + 5), one established fallback chunk (11 disabled releases), two earlier fallback chunks (50 + 4).
		$activity_conn->read_results = array(
			$chunk1_latest,
			$chunk1_observed,
			$chunk2_latest,
			$chunk2_observed,
			$chunk1_estab,
			$chunk1_earlier,
			$chunk2_earlier,
		);
		$attempts                    = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);
		$presenter                   = new DeploymentAdminPresenter(
			attempts: $attempts,
			activity_store: new ActivityStore( $activity_conn )
		);

		$result = $presenter->package_activity( $packages, 'plugin' );

		self::assertFalse( $result['unavailable'] );
		self::assertCount( 55, $result['items'] );
		self::assertCount( 2, $attempt_db->queries, '55 packages must batch into 2 attempt queries (50 + 5), not 55.' );
		self::assertCount( 7, $activity_conn->queries, '55 packages must batch check reads into 7 queries total, not 220.' );
		self::assertSame( '2026-08-01 10:00:00', $result['items']['pkg-1/pkg-1.php']['check']['latest']['sort_at'] ?? null );
		self::assertSame( '2026-08-01 11:00:00', $result['items']['pkg-5/pkg-5.php']['check']['earlier_observation']['sort_at'] ?? null );
		self::assertSame( '2026-08-01 12:00:00', $result['items']['pkg-55/pkg-55.php']['check']['earlier']['sort_at'] ?? null );
	}
}
