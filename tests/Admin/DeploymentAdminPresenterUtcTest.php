<?php
/**
 * UTC cursor parsing, query batching, and partial-chunk resilience tests for DeploymentAdminPresenter.
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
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
			$activity                 = $this->activity_connection( array( array(), array(), array() ) );
			$presenter                = $this->presenter( $activity );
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
			$invalid_presenter = $this->presenter( $this->activity_connection( array( array(), array() ) ) );
			$_GET['before']    = 'v1|' . $filter_key . '|2026-02-30 12:00:00|activity|42';
			$invalid_result    = $invalid_presenter->activity();

			self::assertTrue( $invalid_result['unavailable'] );
			self::assertSame( array(), $invalid_result['items'] );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $previous_timezone );
		}
	}

	public function test_package_activity_batches_queries_across_multiple_packages_and_past_fifty(): void {
		$packages         = array();
		$attempt_db       = new AttemptRepositoryDatabase();
		$evidence         = new RepositoryBranchCheckEvidenceStore();
		$chunk1_latest    = array();
		$chunk1_estab     = array();
		$chunk2_earlier   = array();
		$release_outcomes = array();

		for ( $index = 1; $index <= 55; ++$index ) {
			$slug       = 'pkg-' . $index;
			$repo_id    = (string) ( 5000 + $index );
			$token      = sprintf( 'gh:%s:11111111-1111-4111-8111-%012d', $repo_id, $index );
			$is_release = 0 === $index % 5;
			$plugin     = $this->managed_plugin(
				$slug,
				'Package ' . $index,
				$repo_id,
				$token,
				$is_release ? PackageSource::RELEASE_ASSET : PackageSource::BRANCH,
				$is_release ? DeploymentPolicy::DISABLED : DeploymentPolicy::MANUAL
			);
			$packages[] = $plugin;

			$purpose = $is_release ? 'release.check' : 'branch.check';
			$capture = $evidence->activity_context( 'plugin', $plugin, $purpose );
			if ( 1 === $index ) {
				$chunk1_latest[] = $this->activity_row( '101', $capture, $purpose, '2026-08-01 10:00:00', $this->context_key( $capture ) );
			}
			if ( 5 === $index ) {
				$chunk1_estab[]     = $this->activity_row( '105', $capture, $purpose, '2026-08-01 11:00:00' );
				$release_outcomes[] = $this->release_outcome_row( '205', $capture, 'failed', 'upgrader_failed', '{"offered_version":"2.4.0"}' );
			}
			if ( 10 === $index ) {
				$release_outcomes[] = $this->release_outcome_row( '210', $capture, 'incomplete', '', '{"offered_version":"3.0.0"}', 'release_update.unconfirmed' );
			}
			if ( 55 === $index ) {
				$chunk2_earlier[] = $this->activity_row( '155', $capture, $purpose, '2026-08-01 12:00:00' );
			}
		}

		// Two summary chunks (50 + 5), one established fallback chunk (11 disabled releases), two earlier fallback chunks (50 + 4), plus one batched decisive release-outcome query.
		$activity_conn = $this->activity_connection(
			array( $chunk1_latest, array(), array(), array(), $chunk1_estab, array(), $chunk2_earlier, $release_outcomes )
		);
		$result        = $this->presenter( $activity_conn, $attempt_db )->package_activity( $packages, 'plugin' );

		self::assertFalse( $result['unavailable'] );
		self::assertCount( 55, $result['items'] );
		self::assertCount( 2, $attempt_db->queries, '55 packages must batch into 2 attempt queries (50 + 5), not 55.' );
		self::assertCount( 8, $activity_conn->queries, '55 packages must batch check and decisive release-outcome reads into 8 queries total, not 220.' );
		self::assertSame( '2026-08-01 10:00:00', $result['items']['pkg-1/pkg-1.php']['check']['latest']['sort_at'] ?? null );
		self::assertSame( '2026-08-01 11:00:00', $result['items']['pkg-5/pkg-5.php']['check']['earlier_observation']['sort_at'] ?? null );
		self::assertSame( '2026-08-01 12:00:00', $result['items']['pkg-55/pkg-55.php']['check']['earlier']['sort_at'] ?? null );
		self::assertSame( 'failed', $result['items']['pkg-5/pkg-5.php']['release_update']['state'] ?? null );
		self::assertSame( 'needs_review', $result['items']['pkg-10/pkg-10.php']['release_update']['state'] ?? null );
		self::assertArrayNotHasKey( 'release_update', $result['items']['pkg-15/pkg-15.php'] );
		self::assertArrayNotHasKey( 'release_update', $result['items']['pkg-1/pkg-1.php'] );
	}

	public function test_package_activity_preserves_healthy_chunks_when_a_later_activity_chunk_fails(): void {
		$packages = array();
		$evidence = new RepositoryBranchCheckEvidenceStore();
		for ( $index = 1; $index <= 51; ++$index ) {
			$repo_id    = (string) ( 6000 + $index );
			$token      = sprintf( 'gh:%s:22222222-2222-4222-8222-%012d', $repo_id, $index );
			$packages[] = $this->managed_plugin(
				'chunk-pkg-' . $index,
				'Chunk Package ' . $index,
				$repo_id,
				$token,
				PackageSource::RELEASE_ASSET,
				DeploymentPolicy::DISABLED
			);
		}

		$pkg1_id      = 'chunk-pkg-1/chunk-pkg-1.php';
		$pkg51_id     = 'chunk-pkg-51/chunk-pkg-51.php';
		$pkg1_capture = $evidence->activity_context( 'plugin', $packages[0], 'release.check' );

		// 1) Partial chunk failure inside ActivityStore::summaries(): chunk 1 succeeds, chunk 2 fails.
		$summary_conn   = $this->activity_connection(
			array(
				array( $this->activity_row( '201', $pkg1_capture, 'release.check', '2026-08-02 10:00:00', $this->context_key( $pkg1_capture ) ) ),
				array(), // Chunk 1 observed.
				false,   // Chunk 2 latest fails -> chunk 2 targets marked unavailable without discarding chunk 1.
				array(), // Established fallback for chunk 1's 50 disabled releases.
				array(), // Earlier fallback for chunk 1's 49 packages without latest.
			)
		);
		$summary_result = $this->presenter( $summary_conn )->package_activity( $packages, 'plugin' );

		self::assertFalse( $summary_result['unavailable'] );
		self::assertTrue( $summary_result['items'][ $pkg1_id ]['check']['available'] ?? false );
		self::assertSame( '2026-08-02 10:00:00', $summary_result['items'][ $pkg1_id ]['check']['latest']['sort_at'] ?? null );
		self::assertFalse( $summary_result['items'][ $pkg51_id ]['check']['available'] ?? true );
		self::assertArrayHasKey( 'latest', $summary_result['items'][ $pkg51_id ]['check'] ?? array() );
		self::assertNull( $summary_result['items'][ $pkg51_id ]['check']['latest'] );

		// 2) Partial chunk failure inside ActivityStore::latest_for_adoptions() for both established and earlier fallbacks.
		$fallback_conn   = $this->activity_connection(
			array(
				array(), // Summaries chunk 1 latest (empty -> all 50 need fallback).
				array(), // Summaries chunk 1 observed.
				array(), // Summaries chunk 2 latest (empty -> pkg 51 needs fallback).
				array(), // Summaries chunk 2 observed.
				array( $this->activity_row( '301', $pkg1_capture, 'release.check', '2026-08-02 11:00:00' ) ), // Established fallback chunk 1 succeeds for pkg-1.
				false,   // Established fallback chunk 2 fails.
				array( $this->activity_row( '401', $pkg1_capture, 'release.check', '2026-08-02 12:00:00' ) ), // Earlier fallback chunk 1 succeeds for pkg-1.
				false,   // Earlier fallback chunk 2 fails -> only chunk 2 (pkg-51) becomes unavailable.
			)
		);
		$fallback_result = $this->presenter( $fallback_conn )->package_activity( $packages, 'plugin' );

		self::assertFalse( $fallback_result['unavailable'] );
		self::assertTrue( $fallback_result['items'][ $pkg1_id ]['check']['available'] ?? false );
		self::assertSame( '2026-08-02 11:00:00', $fallback_result['items'][ $pkg1_id ]['check']['earlier_observation']['sort_at'] ?? null );
		self::assertSame( '2026-08-02 12:00:00', $fallback_result['items'][ $pkg1_id ]['check']['earlier']['sort_at'] ?? null );
		self::assertFalse( $fallback_result['items'][ $pkg51_id ]['check']['available'] ?? true );
		self::assertArrayNotHasKey( 'earlier_observation', $fallback_result['items'][ $pkg51_id ]['check'] ?? array() );
		self::assertArrayNotHasKey( 'earlier', $fallback_result['items'][ $pkg51_id ]['check'] ?? array() );

		// 3) Established-only partial chunk failure: established chunk 2 fails while general earlier chunk 2 succeeds.
		$established_only_conn   = $this->activity_connection(
			array(
				array(), // Summaries chunk 1 latest.
				array(), // Summaries chunk 1 observed.
				array(), // Summaries chunk 2 latest.
				array(), // Summaries chunk 2 observed.
				array( $this->activity_row( '501', $pkg1_capture, 'release.check', '2026-08-03 11:00:00' ) ), // Established fallback chunk 1 succeeds for pkg-1.
				false,   // Established fallback chunk 2 fails -> pkg-51 must remain available: false.
				array( $this->activity_row( '601', $pkg1_capture, 'release.check', '2026-08-03 12:00:00' ) ), // Earlier fallback chunk 1 succeeds for pkg-1.
				array(), // Earlier fallback chunk 2 succeeds, but must not clear pkg-51's established-query unavailability.
			)
		);
		$established_only_result = $this->presenter( $established_only_conn )->package_activity( $packages, 'plugin' );

		self::assertFalse( $established_only_result['unavailable'] );
		self::assertTrue( $established_only_result['items'][ $pkg1_id ]['check']['available'] ?? false );
		self::assertSame( '2026-08-03 11:00:00', $established_only_result['items'][ $pkg1_id ]['check']['earlier_observation']['sort_at'] ?? null );
		self::assertSame( '2026-08-03 12:00:00', $established_only_result['items'][ $pkg1_id ]['check']['earlier']['sort_at'] ?? null );
		self::assertFalse( $established_only_result['items'][ $pkg51_id ]['check']['available'] ?? true );
		self::assertArrayNotHasKey( 'earlier_observation', $established_only_result['items'][ $pkg51_id ]['check'] ?? array() );
	}

	/** @param list<mixed> $read_results */
	private function activity_connection( array $read_results ): ActivityConnection {
		$connection               = new ActivityConnection();
		$connection->read_results = $read_results;

		return $connection;
	}

	private function presenter( ActivityConnection $activity, ?AttemptRepositoryDatabase $attempt_db = null ): DeploymentAdminPresenter {
		return new DeploymentAdminPresenter(
			attempts: new DeploymentAttemptRepository(
				$attempt_db ?? new AttemptRepositoryDatabase(),
				'wp_ran_booster_deployment_attempts',
				database_lifecycle: $this->createStub( Database::class )
			),
			activity_store: new ActivityStore( $activity )
		);
	}

	private function managed_plugin( string $slug, string $name, string $repo_id, string $token, PackageSource $source, DeploymentPolicy $policy ): Plugin {
		$plugin = Plugin::from_wp_array(
			$slug . '/' . $slug . '.php',
			array(
				'Name'        => $name,
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => $name,
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/' . $slug, $repo_id, 'main' ) );
		$plugin->set_adoption_token( $token );
		$plugin->set_source( $source, 1 );
		$plugin->set_deployment_policy( $policy );

		return $plugin;
	}

	/** @param array{subject_identity: string, adoption_token: ?string, context: string} $capture */
	private function context_key( array $capture ): string {
		return hash( 'sha256', 'plugin' . "\0" . $capture['subject_identity'] . "\0" . (string) $capture['adoption_token'] . "\0" . $capture['context'] );
	}

	/** @param array{subject_identity: string, adoption_token: ?string, context: string} $capture */
	private function activity_row( string $id, array $capture, string $purpose, string $sort_at, ?string $context_key = null ): object {
		$row = array(
			'id'               => $id,
			'subject_type'     => 'plugin',
			'subject_identity' => $capture['subject_identity'],
			'adoption_token'   => $capture['adoption_token'],
			'purpose'          => $purpose,
			'status'           => 'succeeded',
			'sort_at'          => $sort_at,
		);
		if ( null !== $context_key ) {
			$row['context_key'] = $context_key;
			$row['context']     = $capture['context'];
		}

		return (object) $row;
	}

	/** @param array{subject_identity: string, adoption_token: ?string, context: string} $capture */
	private function release_outcome_row( string $id, array $capture, string $status, string $reason, string $facts, string $stage = '' ): object {
		return (object) array(
			'id'               => $id,
			'context_key'      => hash( 'sha256', 'plugin' . "\0" . $capture['subject_identity'] . "\0" . (string) $capture['adoption_token'] . "\0" ),
			'subject_type'     => 'plugin',
			'subject_identity' => $capture['subject_identity'],
			'adoption_token'   => $capture['adoption_token'],
			'operation'        => 'package.update',
			'status'           => $status,
			'reason'           => $reason,
			'stage'            => $stage,
			'facts'            => $facts,
			'sort_at'          => '2026-08-01 13:00:00',
			'completed_at'     => '2026-08-01 13:00:00',
		);
	}
}
