<?php
/**
 * Regression tests for held webhook pushes during unresolved needs_attention
 * and unresolved needs_attention precedence in single and batched summaries.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\WordPress\WordPressUpdaterLock;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/**
 * Verifies bounded Activity recording for held webhook pushes and
 * unresolved needs_attention precedence over drained stale_event rows.
 */
final class HeldPushesAndNeedsAttentionSummaryTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $repository;
	private Database $database_lifecycle;
	private int $random_byte = 1;

	#[Before]
	protected function set_up(): void {
		$this->database                               = new AttemptRepositoryDatabase();
		$this->database_lifecycle                     = $this->createStub( Database::class );
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$GLOBALS['ran_booster_activity_options']      = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->repository                             = $this->make_repository();
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_attempt_cache_deletes'], $GLOBALS['ran_booster_activity_options'] );
	}

	public function test_held_push_during_needs_attention_records_bounded_package_activity_and_debounces_repeats(): void {
		$activity_connection = new ActivityConnection();
		$repository          = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );
		$attention           = $this->finish_webhook_as( $repository, 'alpha', 'delivery-alpha-1' );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );

		$this->reset_activity_connection( $activity_connection );

		// First held push records one skipped webhook.push Activity observation scoped to the package.
		$held_digest = hash( 'sha256', 'delivery-alpha-held-1' );
		$admitted    = $repository->admit_webhook_batch( 'gh', 'delivery-alpha-held-1', $held_digest, array( $this->target( 'alpha' ) ) );
		self::assertSame( array(), $admitted );
		self::assertFalse( $repository->last_webhook_admission_replayed() );
		self::assertCount( 1, $activity_connection->inserted );

		$inserted = $activity_connection->inserted[0];
		$expected = array(
			'subject_type'     => 'plugin',
			'subject_identity' => 'alpha/alpha.php',
			'adoption_token'   => $this->token( 'alpha' ),
			'purpose'          => null,
			'provenance'       => 'core',
			'provider'         => 'gh',
			'operation'        => 'webhook.push',
		);
		self::assertSame( $expected, array_intersect_key( $inserted, $expected ) );
		$complete = $activity_connection->prepared[ count( $activity_connection->prepared ) - 1 ];
		self::assertStringContainsString( 'SET status = %s, reason = %s', $complete['sql'] );
		self::assertSame( array( 'skipped', 'webhook.skipped.needs_attention' ), array_slice( $complete['args'], 0, 2 ) );

		// Replaying the same delivery ID must NOT write another Activity row.
		$queries_before_replay = count( $activity_connection->queries );
		$replayed              = $repository->admit_webhook_batch( 'gh', 'delivery-alpha-held-1', $held_digest, array( $this->target( 'alpha' ) ) );
		self::assertSame( array(), $replayed );
		self::assertTrue( $repository->last_webhook_admission_replayed() );
		self::assertCount( 1, $activity_connection->inserted );
		self::assertCount( $queries_before_replay, $activity_connection->queries );

		// A second fresh delivery in the same UTC hour hits has_recent_outcome() and executes zero SQL writes.
		$queries_before_second             = count( $activity_connection->queries );
		$activity_connection->read_results = array(
			array(
				(object) array(
					'status'     => 'skipped',
					'reason'     => 'webhook.skipped.needs_attention',
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			),
		);
		$second_held                       = $this->admit_webhook_delivery( $repository, 'delivery-alpha-held-2', 'alpha' );
		self::assertSame( array(), $second_held );
		self::assertFalse( $repository->last_webhook_admission_replayed() );
		self::assertCount( 1, $activity_connection->inserted );
		self::assertCount( 1, array_slice( $activity_connection->queries, $queries_before_second ) );
		self::assertStringStartsWith( 'SELECT status,reason,started_at FROM', $activity_connection->queries[ $queries_before_second ] );
		self::assertNotSame( 0, $attention->get_id() );
	}

	public function test_mixed_and_multi_blocked_deliveries_record_each_held_package_independently(): void {
		$activity_connection = new ActivityConnection();
		$repository          = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );

		$this->finish_webhook_as( $repository, 'alpha', 'delivery-alpha-1' );
		$this->reset_activity_connection( $activity_connection );

		// Mixed delivery: alpha is held and recorded as skipped; healthy sibling beta is queued normally.
		$mixed = $this->admit_webhook_delivery( $repository, 'delivery-mixed-1', 'alpha', 'beta' );
		self::assertCount( 1, $mixed );
		self::assertSame( 'beta', $mixed[0]->safe_data()['package_slug'] );
		$held_rows = array_values( array_filter( $activity_connection->inserted, static fn ( array $row ): bool => 'webhook.push' === $row['operation'] ) );
		self::assertCount( 1, $held_rows );
		self::assertSame( 'alpha/alpha.php', $held_rows[0]['subject_identity'] );

		// Put beta into needs_attention as well; a delivery targeting both records distinct Activity rows for both.
		$this->claim_and_finish( $repository, DeploymentOutcome::CODE_INTERRUPTED );
		$this->reset_activity_connection( $activity_connection );

		$both_held = $this->admit_webhook_delivery( $repository, 'delivery-both-held', 'alpha', 'beta' );
		self::assertSame( array(), $both_held );
		self::assertCount( 2, $activity_connection->inserted );
		$subjects = array_column( $activity_connection->inserted, 'subject_identity' );
		sort( $subjects );
		self::assertSame( array( 'alpha/alpha.php', 'beta/beta.php' ), $subjects );
	}

	public function test_held_push_activity_write_failure_never_breaks_webhook_admission(): void {
		$activity_connection               = new ActivityConnection();
		$activity_connection->read_failure = new \RuntimeException( 'Simulated Activity write failure.' );
		$activity_connection->fail_insert  = true;
		$this->finish_webhook_as( $this->repository, 'alpha', 'delivery-alpha-1' );

		$failing_activity_repo = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );
		$digest                = hash( 'sha256', 'delivery-alpha-resilient' );
		self::assertSame( array(), $failing_activity_repo->admit_webhook_batch( 'gh', 'delivery-alpha-resilient', $digest, array( $this->target( 'alpha' ) ) ) );
		self::assertTrue( $failing_activity_repo->last_webhook_admission_commit_attempted() );
		// Delivery acknowledgement row was committed durably so replay is still recognized.
		self::assertSame( array(), $failing_activity_repo->admit_webhook_batch( 'gh', 'delivery-alpha-resilient', $digest, array( $this->target( 'alpha' ) ) ) );
		self::assertTrue( $failing_activity_repo->last_webhook_admission_replayed() );
	}

	public function test_coordinator_reports_fresh_held_delivery_as_accepted_and_replay_as_duplicate(): void {
		$activity_connection = new ActivityConnection();
		$repository          = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );
		$this->finish_webhook_as( $repository, 'alpha', 'delivery-alpha-1' );

		$plugin = Plugin::from_wp_array(
			'alpha/alpha.php',
			array(
				'Name'    => 'Alpha',
				'Version' => '1.0.0',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'org/alpha', 'R_alpha', 'main', true, 'profile_1' ) );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugin->set_adoption_token( $this->token( 'alpha' ) );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $plugin ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'get_webhook_policy' )->willReturn( new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-sig' ) ) );

		$coordinator = new DeploymentCoordinator(
			$repository,
			$plugins,
			$themes,
			new ProviderRegistry( array( $provider ) ),
			new WordPressWorkerWakeup( $repository ),
			'/tmp/ran-booster-held-push-test-maintenance',
			$this->createStub( WordPressUpdaterLock::class )
		);

		$activity_connection->inserted = array();
		$event                         = new PushEvent( ProviderCode::parse( 'gh' ), 'org/alpha', 'R_alpha', 'main', str_repeat( 'b', 40 ), 'delivery-held-via-coordinator' );
		$digest                        = hash( 'sha256', 'delivery-held-via-coordinator' );

		$first = $coordinator->accept_webhook( array( $event ), $digest );
		self::assertSame( array( 'accepted', 0, 'not_required' ), array( $first['status'], $first['accepted_targets'], $first['runner_status'] ) );
		self::assertCount( 1, $activity_connection->inserted );

		$replay = $coordinator->accept_webhook( array( $event ), $digest );
		self::assertSame( array( 'duplicate', 0, 'not_required' ), array( $replay['status'], $replay['accepted_targets'], $replay['runner_status'] ) );
		self::assertCount( 1, $activity_connection->inserted );
	}

	public function test_package_activity_summary_surfaces_unresolved_needs_attention_over_drained_stale_event_rows(): void {
		// 1. Earlier succeeded attempt, then 3 queued webhooks where the first enters needs_attention and drains the rest.
		$succeeded                          = $this->finish_manual_attempt( 'alpha', DeploymentOutcome::CODE_DEPLOYED, str_repeat( '1', 40 ) );
		$drained                            = $this->admit_and_drain_webhooks( 'alpha', 'delivery-alpha', 3 );
		$attention                          = $drained['attention'];
		list( , $second_push, $third_push ) = $drained['queued'];

		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $this->repository->find_exact( $second_push->get_id() )?->get_outcome()?->get_code() );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $this->repository->find_exact( $third_push->get_id() )?->get_outcome()?->get_code() );
		self::assertGreaterThan( $attention->get_id(), $third_push->get_id() );

		// Single-package summary must surface the blocking unresolved needs_attention row in one bounded query.
		$this->database->queries = array();
		$summary                 = $this->repository->package_activity_summary( 'plugin', 'alpha', $this->token( 'alpha' ) );
		self::assertCount( 1, $this->database->queries );
		self::assertStringContainsString( 'MAX(attention.id)', $this->recorded_queries()[0] );
		self::assertStringContainsString( 'ORDER BY attempts.id DESC LIMIT 3', $this->recorded_queries()[0] );
		self::assertSame( $attention->get_id(), $summary['latest']?->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $summary['latest'] );
		self::assertTrue( $summary['latest']->requires_operator_resolution() );
		self::assertSame( $succeeded->get_id(), $summary['last_successful']?->get_id() );

		// Once operator resolves needs_attention, summary returns the newest row again.
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$after = $this->repository->package_activity_summary( 'plugin', 'alpha', $this->token( 'alpha' ) );
		self::assertSame( $third_push->get_id(), $after['latest']?->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $after['latest'] );
		self::assertFalse( $after['latest']->requires_operator_resolution() );
		self::assertSame( $succeeded->get_id(), $after['last_successful']?->get_id() );
	}

	public function test_package_activity_summaries_surfaces_unresolved_needs_attention_over_drained_rows_in_one_batched_query(): void {
		// Alpha: earlier success + unresolved needs_attention + newer drained stale_event.
		$alpha_ok = $this->finish_manual_attempt( 'alpha', DeploymentOutcome::CODE_DEPLOYED );
		$alpha    = $this->admit_and_drain_webhooks( 'alpha', 'delivery-alpha' );

		// Beta: normal success + newer failure (no needs_attention).
		$beta_ok   = $this->finish_manual_attempt( 'beta', DeploymentOutcome::CODE_DEPLOYED );
		$beta_fail = $this->finish_manual_attempt( 'beta', DeploymentOutcome::CODE_PREFLIGHT_FAILED );

		// Gamma: unresolved needs_attention with no prior success, plus drained stale_event.
		$gamma = $this->admit_and_drain_webhooks( 'gamma', 'delivery-gamma', 2, DeploymentOutcome::CODE_INTERRUPTED );

		// Delta: resolved needs_attention + newer drained stale_event -> must show newest row, not resolved attention.
		$delta = $this->admit_and_drain_webhooks( 'delta', 'delivery-delta', 2, DeploymentOutcome::CODE_INTERRUPTED );
		$this->repository->resolve_needs_attention( $delta['attention']->get_id(), $delta['attention']->get_correlation_id(), 7 );

		$targets                 = $this->summary_targets( 'alpha', 'beta', 'gamma', 'delta' );
		$this->database->queries = array();
		$summaries               = $this->repository->package_activity_summaries( 'plugin', $targets );

		self::assertCount( 1, $this->database->queries );
		self::assertStringContainsString( 'attention_rn = 1', $this->recorded_queries()[0] );

		self::assertSame( $alpha['attention']->get_id(), $summaries['alpha/alpha.php']['latest']?->get_id() );
		self::assertSame( $alpha_ok->get_id(), $summaries['alpha/alpha.php']['last_successful']?->get_id() );
		self::assertSame( $beta_fail->get_id(), $summaries['beta/beta.php']['latest']?->get_id() );
		self::assertSame( $beta_ok->get_id(), $summaries['beta/beta.php']['last_successful']?->get_id() );
		self::assertSame( $gamma['attention']->get_id(), $summaries['gamma/gamma.php']['latest']?->get_id() );
		self::assertNull( $summaries['gamma/gamma.php']['last_successful'] );
		self::assertSame( $delta['queued'][1]->get_id(), $summaries['delta/delta.php']['latest']?->get_id() );
		self::assertNull( $summaries['delta/delta.php']['last_successful'] );

		// Resolving alpha clears its attention override in batched reads too.
		$this->repository->resolve_needs_attention( $alpha['attention']->get_id(), $alpha['attention']->get_correlation_id(), 7 );
		$after = $this->repository->package_activity_summaries( 'plugin', $targets );
		self::assertSame( $alpha['queued'][1]->get_id(), $after['alpha/alpha.php']['latest']?->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $after['gamma/gamma.php']['latest'] );
		self::assertSame( $gamma['attention']->get_id(), $after['gamma/gamma.php']['latest']->get_id() );
		self::assertNotSame( $gamma['queued'][1]->get_id(), $after['gamma/gamma.php']['latest']->get_id() );
	}

	public function test_departed_lifetime_needs_attention_never_bleeds_into_current_summary(): void {
		$old_token = 'gh:R_alpha:22222222-2222-4222-8222-222222222222';
		$attention = $this->finish_webhook_as( $this->repository, 'alpha', 'delivery-old-1' );
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$ok = $this->finish_manual_attempt( 'alpha', DeploymentOutcome::CODE_DEPLOYED );

		// Reassign row 0 to a departed adoption lifetime and leave it unresolved.
		$this->database->rows[0]['request_json'] = str_replace( $this->token( 'alpha' ), $old_token, (string) $this->database->rows[0]['request_json'] );
		$this->database->rows[0]['resolved_at']  = null;
		$this->database->rows[0]['resolved_by']  = null;

		$single = $this->repository->package_activity_summary( 'plugin', 'alpha', $this->token( 'alpha' ) );
		self::assertSame( $ok->get_id(), $single['latest']?->get_id() );

		$batched = $this->repository->package_activity_summaries( 'plugin', $this->summary_targets( 'alpha', 'beta' ) );
		self::assertSame( $ok->get_id(), $batched['alpha/alpha.php']['latest']?->get_id() );
	}

	public function test_half_resolved_needs_attention_row_fails_closed_in_single_and_batched_summaries(): void {
		$drained = $this->admit_and_drain_webhooks( 'alpha', 'delivery-half' );
		self::assertNotNull( $this->repository->find_exact( $drained['queued'][1]->get_id() ) );

		// Corrupt the needs_attention row with resolved_at set but resolved_by NULL.
		$this->database->rows[0]['resolved_at'] = '2026-07-19 00:05:00';
		$this->database->rows[0]['resolved_by'] = null;

		try {
			$this->repository->package_activity_summary( 'plugin', 'alpha', $this->token( 'alpha' ) );
			self::fail( 'Single summary must fail closed on half-resolved needs_attention rows.' );
		} catch ( DeploymentStorageFailure $failure ) {
			self::assertSame( DeploymentStorageFailure::invalid_record()->getMessage(), $failure->getMessage() );
		}

		try {
			$this->repository->package_activity_summaries( 'plugin', $this->summary_targets( 'alpha', 'beta' ) );
			self::fail( 'Batched summary must fail closed on half-resolved needs_attention rows.' );
		} catch ( DeploymentStorageFailure $failure ) {
			self::assertSame( DeploymentStorageFailure::invalid_record()->getMessage(), $failure->getMessage() );
		}
	}

	private function reset_activity_connection( ActivityConnection $connection ): void {
		$connection->inserted = array();
		$connection->prepared = array();
		$connection->queries  = array();
	}

	private function make_repository( ?ActivityStore $activity = null ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-07-19 00:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->database_lifecycle,
			configured_max_attempt_rows: 200,
			activity: $activity
		);
	}

	/** @return list<DeploymentAttempt> */
	private function admit_webhook_delivery( DeploymentAttemptRepository $repository, string $delivery_id, string ...$slugs ): array {
		return $repository->admit_webhook_batch(
			'gh',
			$delivery_id,
			hash( 'sha256', $delivery_id ),
			array_map( fn ( string $slug ): array => $this->target( $slug ), array_values( $slugs ) )
		);
	}

	private function claim_and_finish( DeploymentAttemptRepository $repository, string $outcome_code = DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ): DeploymentAttempt {
		$running = $repository->claim_next();
		self::assertNotNull( $running );

		return $repository->finish( $running->get_id(), DeploymentOutcome::from_code( $outcome_code ) );
	}

	private function finish_webhook_as( DeploymentAttemptRepository $repository, string $slug, string $delivery_id, string $outcome_code = DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ): DeploymentAttempt {
		$admitted = $this->admit_webhook_delivery( $repository, $delivery_id, $slug )[0];
		$finished = $this->claim_and_finish( $repository, $outcome_code );
		self::assertSame( $admitted->get_id(), $finished->get_id() );

		return $finished;
	}

	/** @return array{attention: DeploymentAttempt, queued: list<DeploymentAttempt>} */
	private function admit_and_drain_webhooks( string $slug, string $prefix, int $count = 2, string $outcome_code = DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ): array {
		$queued = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$queued[] = $this->admit_webhook_delivery( $this->repository, $prefix . '-' . $i, $slug )[0];
		}
		$attention = $this->claim_and_finish( $this->repository, $outcome_code );
		self::assertSame( $queued[0]->get_id(), $attention->get_id() );

		return array(
			'attention' => $attention,
			'queued'    => $queued,
		);
	}

	private function finish_manual_attempt( string $slug, string $outcome_code, ?string $resolved_ref = null ): DeploymentAttempt {
		$attempt = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_' . $slug, $this->request( $slug ), 'main', 'branch', 1 );
		if ( null !== $resolved_ref ) {
			$this->repository->record_resolved_ref( $attempt->get_id(), $resolved_ref );
		}

		return $this->repository->finish( $attempt->get_id(), DeploymentOutcome::from_code( $outcome_code ) );
	}

	/** @return array<string, array{slug: string, adoption_token: string}> */
	private function summary_targets( string ...$slugs ): array {
		$targets = array();
		foreach ( $slugs as $slug ) {
			$targets[ $slug . '/' . $slug . '.php' ] = array(
				'slug'           => $slug,
				'adoption_token' => $this->token( $slug ),
			);
		}

		return $targets;
	}

	private function token( string $slug ): string {
		return 'gh:R_' . $slug . ':11111111-1111-4111-8111-111111111111';
	}

	/** @return array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest} */
	private function target( string $slug ): array {
		return array(
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'provider_repository_id'  => 'R_' . $slug,
			'requested_ref'           => str_repeat( 'a', 40 ),
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'request'                 => $this->request( $slug ),
		);
	}

	private function request( string $slug ): DeploymentRequest {
		$identifier                                = $slug . '/' . $slug . '.php';
		$token                                     = $this->token( $slug );
		$this->database->management[ $identifier ] = $token;
		$this->database->management_rows[ $identifier ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_' . $slug,
			'repository'             => 'org/' . $slug,
			'branch'                 => 'main',
			'private'                => 1,
			'credential_id'          => 'profile_1',
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);

		return new DeploymentRequest( 'org/' . $slug, 'profile_1', true, 'main', $slug, null, DeploymentPolicy::AUTOMATIC, 1, null, $identifier, $token );
	}

	/**
	 * Read the recorded SQL again; repository calls add to it.
	 *
	 * @return array<int, string>
	 */
	private function recorded_queries(): array {
		return $this->database->queries;
	}
}
