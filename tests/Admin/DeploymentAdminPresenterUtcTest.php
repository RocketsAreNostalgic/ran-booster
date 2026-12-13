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

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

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
		$evidence        = new \RAN\Deployment\RepositoryBranchCheckEvidenceStore();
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

	public function test_package_activity_preserves_healthy_chunks_when_a_later_activity_chunk_fails(): void {
		$packages = array();
		$evidence = new \RAN\Deployment\RepositoryBranchCheckEvidenceStore();
		$captures = array();
		for ( $index = 1; $index <= 51; ++$index ) {
			$slug       = 'chunk-pkg-' . $index;
			$identifier = $slug . '/' . $slug . '.php';
			$repo_id    = (string) ( 6000 + $index );
			$token      = sprintf( 'gh:%s:22222222-2222-4222-8222-%012d', $repo_id, $index );
			$plugin     = \RAN\Plugin::from_wp_array(
				$identifier,
				array(
					'Name'        => 'Chunk Package ' . $index,
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Chunk Package ' . $index,
					'AuthorName'  => '',
				)
			);
			$plugin->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/' . $slug, $repo_id, 'main' ) );
			$plugin->set_adoption_token( $token );
			$plugin->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
			$plugin->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::DISABLED );
			$packages[]              = $plugin;
			$captures[ $identifier ] = $evidence->activity_context( 'plugin', $plugin, 'release.check' );
		}

		$pkg1_id      = 'chunk-pkg-1/chunk-pkg-1.php';
		$pkg51_id     = 'chunk-pkg-51/chunk-pkg-51.php';
		$pkg1_capture = $captures[ $pkg1_id ];
		$pkg1_ctx_key = hash( 'sha256', 'plugin' . "\0" . $pkg1_capture['subject_identity'] . "\0" . (string) $pkg1_capture['adoption_token'] . "\0" . $pkg1_capture['context'] );

		// 1) Partial chunk failure inside ActivityStore::summaries(): chunk 1 succeeds, chunk 2 fails.
		$summary_conn               = new ActivityConnection();
		$summary_conn->read_results = array(
			array(
				(object) array(
					'id'               => '201',
					'context_key'      => $pkg1_ctx_key,
					'subject_type'     => 'plugin',
					'subject_identity' => $pkg1_capture['subject_identity'],
					'adoption_token'   => $pkg1_capture['adoption_token'],
					'context'          => $pkg1_capture['context'],
					'purpose'          => 'release.check',
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-02 10:00:00',
				),
			),
			array(), // Chunk 1 observed.
			false,   // Chunk 2 latest fails -> chunk 2 targets marked unavailable without discarding chunk 1.
			array(), // Established fallback for chunk 1's 50 disabled releases.
			array(), // Earlier fallback for chunk 1's 49 packages without latest.
		);
		$summary_presenter          = new DeploymentAdminPresenter(
			attempts: new DeploymentAttemptRepository(
				new AttemptRepositoryDatabase(),
				'wp_ran_booster_deployment_attempts',
				database_lifecycle: $this->createStub( Database::class )
			),
			activity_store: new ActivityStore( $summary_conn )
		);
		$summary_result             = $summary_presenter->package_activity( $packages, 'plugin' );

		self::assertFalse( $summary_result['unavailable'] );
		self::assertTrue( $summary_result['items'][ $pkg1_id ]['check']['available'] ?? false );
		self::assertSame( '2026-08-02 10:00:00', $summary_result['items'][ $pkg1_id ]['check']['latest']['sort_at'] ?? null );
		self::assertFalse( $summary_result['items'][ $pkg51_id ]['check']['available'] ?? true );
		self::assertArrayHasKey( 'latest', $summary_result['items'][ $pkg51_id ]['check'] ?? array() );
		self::assertNull( $summary_result['items'][ $pkg51_id ]['check']['latest'] );

		// 2) Partial chunk failure inside ActivityStore::latest_for_adoptions() for both established and earlier fallbacks.
		$fallback_conn               = new ActivityConnection();
		$fallback_conn->read_results = array(
			array(), // Summaries chunk 1 latest (empty -> all 50 need fallback).
			array(), // Summaries chunk 1 observed.
			array(), // Summaries chunk 2 latest (empty -> pkg 51 needs fallback).
			array(), // Summaries chunk 2 observed.
			array(   // Established fallback chunk 1 succeeds for pkg-1.
				(object) array(
					'id'               => '301',
					'subject_type'     => 'plugin',
					'subject_identity' => $pkg1_capture['subject_identity'],
					'adoption_token'   => $pkg1_capture['adoption_token'],
					'purpose'          => 'release.check',
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-02 11:00:00',
				),
			),
			false,   // Established fallback chunk 2 fails.
			array(   // Earlier fallback chunk 1 succeeds for pkg-1.
				(object) array(
					'id'               => '401',
					'subject_type'     => 'plugin',
					'subject_identity' => $pkg1_capture['subject_identity'],
					'adoption_token'   => $pkg1_capture['adoption_token'],
					'purpose'          => 'release.check',
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-02 12:00:00',
				),
			),
			false,   // Earlier fallback chunk 2 fails -> only chunk 2 (pkg-51) becomes unavailable.
		);
		$fallback_presenter          = new DeploymentAdminPresenter(
			attempts: new DeploymentAttemptRepository(
				new AttemptRepositoryDatabase(),
				'wp_ran_booster_deployment_attempts',
				database_lifecycle: $this->createStub( Database::class )
			),
			activity_store: new ActivityStore( $fallback_conn )
		);
		$fallback_result             = $fallback_presenter->package_activity( $packages, 'plugin' );

		self::assertFalse( $fallback_result['unavailable'] );
		self::assertTrue( $fallback_result['items'][ $pkg1_id ]['check']['available'] ?? false );
		self::assertSame( '2026-08-02 11:00:00', $fallback_result['items'][ $pkg1_id ]['check']['earlier_observation']['sort_at'] ?? null );
		self::assertSame( '2026-08-02 12:00:00', $fallback_result['items'][ $pkg1_id ]['check']['earlier']['sort_at'] ?? null );
		self::assertFalse( $fallback_result['items'][ $pkg51_id ]['check']['available'] ?? true );
		self::assertArrayNotHasKey( 'earlier_observation', $fallback_result['items'][ $pkg51_id ]['check'] ?? array() );
		self::assertArrayNotHasKey( 'earlier', $fallback_result['items'][ $pkg51_id ]['check'] ?? array() );

		// 3) Established-only partial chunk failure: established chunk 2 fails while general earlier chunk 2 succeeds.
		$established_only_conn               = new ActivityConnection();
		$established_only_conn->read_results = array(
			array(), // Summaries chunk 1 latest.
			array(), // Summaries chunk 1 observed.
			array(), // Summaries chunk 2 latest.
			array(), // Summaries chunk 2 observed.
			array(   // Established fallback chunk 1 succeeds for pkg-1.
				(object) array(
					'id'               => '501',
					'subject_type'     => 'plugin',
					'subject_identity' => $pkg1_capture['subject_identity'],
					'adoption_token'   => $pkg1_capture['adoption_token'],
					'purpose'          => 'release.check',
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-03 11:00:00',
				),
			),
			false,   // Established fallback chunk 2 fails -> pkg-51 must remain available: false.
			array(   // Earlier fallback chunk 1 succeeds for pkg-1.
				(object) array(
					'id'               => '601',
					'subject_type'     => 'plugin',
					'subject_identity' => $pkg1_capture['subject_identity'],
					'adoption_token'   => $pkg1_capture['adoption_token'],
					'purpose'          => 'release.check',
					'status'           => 'succeeded',
					'sort_at'          => '2026-08-03 12:00:00',
				),
			),
			array(), // Earlier fallback chunk 2 succeeds, but must not clear pkg-51's established-query unavailability.
		);
		$established_only_presenter          = new DeploymentAdminPresenter(
			attempts: new DeploymentAttemptRepository(
				new AttemptRepositoryDatabase(),
				'wp_ran_booster_deployment_attempts',
				database_lifecycle: $this->createStub( Database::class )
			),
			activity_store: new ActivityStore( $established_only_conn )
		);
		$established_only_result             = $established_only_presenter->package_activity( $packages, 'plugin' );

		self::assertFalse( $established_only_result['unavailable'] );
		self::assertTrue( $established_only_result['items'][ $pkg1_id ]['check']['available'] ?? false );
		self::assertSame( '2026-08-03 11:00:00', $established_only_result['items'][ $pkg1_id ]['check']['earlier_observation']['sort_at'] ?? null );
		self::assertSame( '2026-08-03 12:00:00', $established_only_result['items'][ $pkg1_id ]['check']['earlier']['sort_at'] ?? null );
		self::assertFalse( $established_only_result['items'][ $pkg51_id ]['check']['available'] ?? true );
		self::assertArrayNotHasKey( 'earlier_observation', $established_only_result['items'][ $pkg51_id ]['check'] ?? array() );
	}
}
