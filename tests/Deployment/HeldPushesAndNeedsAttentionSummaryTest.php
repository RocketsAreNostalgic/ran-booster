<?php
/**
 * Regression tests for held pushes during unresolved needs_attention (#1806)
 * and surfacing unresolved needs_attention over drained stale_event rows (#1837).
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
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
 * Verifies #1806 (bounded Activity recording for held webhook pushes) and
 * #1837 (unresolved needs_attention precedence in single and batched summaries).
 */
final class HeldPushesAndNeedsAttentionSummaryTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $repository;
	private Database $database_lifecycle;
	private int $random_byte = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->database                               = new AttemptRepositoryDatabase();
		$this->database_lifecycle                     = $this->createStub( Database::class );
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$GLOBALS['ran_booster_activity_options']      = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->repository                             = $this->make_repository();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_attempt_cache_deletes'],
			$GLOBALS['ran_booster_activity_options']
		);
	}

	public function test_held_push_during_needs_attention_records_bounded_package_activity_and_debounces_repeats(): void {
		$activity_connection = new ActivityConnection();
		$repository          = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );

		$initial = $this->admit_single_webhook( $repository, 'alpha', 'delivery-alpha-1' );
		$running = $repository->claim_next();
		self::assertNotNull( $running );
		$attention = $repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );

		$this->reset_activity_connection( $activity_connection );

		// First held push records one skipped webhook.push Activity observation scoped to the package.
		$held_digest = hash( 'sha256', 'delivery-alpha-held-1' );
		$admitted    = $repository->admit_webhook_batch( 'gh', 'delivery-alpha-held-1', $held_digest, array( $this->target( 'alpha' ) ) );
		self::assertSame( array(), $admitted );
		self::assertFalse( $repository->last_webhook_admission_replayed() );
		self::assertCount( 1, $activity_connection->inserted );

		$inserted = $activity_connection->inserted[0];
		self::assertSame(
			array(
				'gh',
				'plugin',
				'alpha/alpha.php',
				$this->token( 'alpha' ),
				null,
				'core',
				'webhook.push',
			),
			array(
				$inserted['provider'],
				$inserted['subject_type'],
				$inserted['subject_identity'],
				$inserted['adoption_token'],
				$inserted['purpose'],
				$inserted['provenance'],
				$inserted['operation'],
			)
		);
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
		$second_held                       = $repository->admit_webhook_batch(
			'gh',
			'delivery-alpha-held-2',
			hash( 'sha256', 'delivery-alpha-held-2' ),
			array( $this->target( 'alpha' ) )
		);
		self::assertSame( array(), $second_held );
		self::assertFalse( $repository->last_webhook_admission_replayed() );
		self::assertCount( 1, $activity_connection->inserted );
		self::assertCount( 1, array_slice( $activity_connection->queries, $queries_before_second ) );
		self::assertStringStartsWith( 'SELECT status,reason,started_at FROM', $activity_connection->queries[ $queries_before_second ] );
		self::assertNotSame( 0, $initial->get_id() );
	}

	public function test_mixed_and_multi_blocked_deliveries_record_each_held_package_independently(): void {
		$activity_connection = new ActivityConnection();
		$repository          = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );

		$this->admit_single_webhook( $repository, 'alpha', 'delivery-alpha-1' );
		$alpha_running = $repository->claim_next();
		self::assertNotNull( $alpha_running );
		$repository->finish( $alpha_running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );

		$this->reset_activity_connection( $activity_connection );

		// Mixed delivery: alpha is held and recorded as skipped; healthy sibling beta is queued normally.
		$mixed = $repository->admit_webhook_batch(
			'gh',
			'delivery-mixed-1',
			hash( 'sha256', 'delivery-mixed-1' ),
			array( $this->target( 'alpha' ), $this->target( 'beta' ) )
		);
		self::assertCount( 1, $mixed );
		self::assertSame( 'beta', $mixed[0]->safe_data()['package_slug'] );
		$held_rows = array_values(
			array_filter(
				$activity_connection->inserted,
				static fn ( array $row ): bool => 'webhook.push' === $row['operation']
			)
		);
		self::assertCount( 1, $held_rows );
		self::assertSame( 'alpha/alpha.php', $held_rows[0]['subject_identity'] );

		// Put beta into needs_attention as well; a delivery targeting both records distinct Activity rows for both.
		$beta_running = $repository->claim_next();
		self::assertNotNull( $beta_running );
		$repository->finish( $beta_running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );

		$this->reset_activity_connection( $activity_connection );
		$both_held = $repository->admit_webhook_batch(
			'gh',
			'delivery-both-held',
			hash( 'sha256', 'delivery-both-held' ),
			array( $this->target( 'alpha' ), $this->target( 'beta' ) )
		);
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
		$repository                        = $this->make_repository();
		$this->admit_single_webhook( $repository, 'alpha', 'delivery-alpha-1' );
		$running = $repository->claim_next();
		self::assertNotNull( $running );
		$repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );

		$failing_activity_repo = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );
		$digest                = hash( 'sha256', 'delivery-alpha-resilient' );
		self::assertSame(
			array(),
			$failing_activity_repo->admit_webhook_batch( 'gh', 'delivery-alpha-resilient', $digest, array( $this->target( 'alpha' ) ) )
		);
		self::assertTrue( $failing_activity_repo->last_webhook_admission_commit_attempted() );
		// Delivery acknowledgement row was committed durably so replay is still recognized.
		self::assertSame(
			array(),
			$failing_activity_repo->admit_webhook_batch( 'gh', 'delivery-alpha-resilient', $digest, array( $this->target( 'alpha' ) ) )
		);
		self::assertTrue( $failing_activity_repo->last_webhook_admission_replayed() );
	}

	public function test_coordinator_reports_fresh_held_delivery_as_accepted_and_replay_as_duplicate(): void {
		$activity_connection = new ActivityConnection();
		$repository          = $this->make_repository( new ActivityStore( $activity_connection, 'wp_ran_booster_activity' ) );

		$this->admit_single_webhook( $repository, 'alpha', 'delivery-alpha-1' );
		$running = $repository->claim_next();
		self::assertNotNull( $running );
		$repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );

		$plugin = Plugin::from_wp_array(
			'alpha/alpha.php',
			array(
				'Name'        => 'Alpha',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Alpha',
				'AuthorName'  => '',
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
		self::assertSame( 'accepted', $first['status'] );
		self::assertSame( 0, $first['accepted_targets'] );
		self::assertSame( 'not_required', $first['runner_status'] );
		self::assertCount( 1, $activity_connection->inserted );

		$replay = $coordinator->accept_webhook( array( $event ), $digest );
		self::assertSame( 'duplicate', $replay['status'] );
		self::assertSame( 0, $replay['accepted_targets'] );
		self::assertSame( 'not_required', $replay['runner_status'] );
		self::assertCount( 1, $activity_connection->inserted );
	}

	public function test_package_activity_summary_surfaces_unresolved_needs_attention_over_drained_stale_event_rows(): void {
		// 1. Earlier succeeded attempt.
		$succeeded = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_alpha', $this->request( 'alpha' ), 'main', 'branch', 1 );
		$this->repository->record_resolved_ref( $succeeded->get_id(), str_repeat( '1', 40 ) );
		$succeeded = $this->repository->finish( $succeeded->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		// 2. Webhook queued and claimed, plus two newer queued webhooks waiting behind it.
		$first_push  = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-alpha-1' );
		$second_push = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-alpha-2' );
		$third_push  = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-alpha-3' );
		$running     = $this->repository->claim_next();
		self::assertSame( $first_push->get_id(), $running?->get_id() );

		// 3. Running attempt enters needs_attention, draining newer queued rows to failed (stale_event).
		$attention = $this->repository->finish( $first_push->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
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
		$alpha_ok      = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_alpha', $this->request( 'alpha' ), 'main', 'branch', 1 );
		$alpha_ok      = $this->repository->finish( $alpha_ok->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		$alpha_w1      = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-alpha-1' );
		$alpha_w2      = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-alpha-2' );
		$alpha_claimed = $this->repository->claim_next();
		self::assertSame( $alpha_w1->get_id(), $alpha_claimed?->get_id() );
		$alpha_attention = $this->repository->finish( $alpha_w1->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );

		// Beta: normal success + newer failure (no needs_attention).
		$beta_ok   = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_beta', $this->request( 'beta' ), 'main', 'branch', 1 );
		$beta_ok   = $this->repository->finish( $beta_ok->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		$beta_fail = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_beta', $this->request( 'beta' ), 'main', 'branch', 1 );
		$beta_fail = $this->repository->finish( $beta_fail->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_PREFLIGHT_FAILED ) );

		// Gamma: unresolved needs_attention with no prior success, plus drained stale_event.
		$gamma_w1      = $this->admit_single_webhook( $this->repository, 'gamma', 'delivery-gamma-1' );
		$gamma_w2      = $this->admit_single_webhook( $this->repository, 'gamma', 'delivery-gamma-2' );
		$gamma_claimed = $this->repository->claim_next();
		self::assertSame( $gamma_w1->get_id(), $gamma_claimed?->get_id() );
		$gamma_attention = $this->repository->finish( $gamma_w1->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );

		// Delta: resolved needs_attention + newer drained stale_event -> must show newest row, not resolved attention.
		$delta_w1      = $this->admit_single_webhook( $this->repository, 'delta', 'delivery-delta-1' );
		$delta_w2      = $this->admit_single_webhook( $this->repository, 'delta', 'delivery-delta-2' );
		$delta_claimed = $this->repository->claim_next();
		self::assertSame( $delta_w1->get_id(), $delta_claimed?->get_id() );
		$delta_attention = $this->repository->finish( $delta_w1->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );
		$this->repository->resolve_needs_attention( $delta_attention->get_id(), $delta_attention->get_correlation_id(), 7 );

		$targets = array(
			'alpha/alpha.php' => array(
				'slug'           => 'alpha',
				'adoption_token' => $this->token( 'alpha' ),
			),
			'beta/beta.php'   => array(
				'slug'           => 'beta',
				'adoption_token' => $this->token( 'beta' ),
			),
			'gamma/gamma.php' => array(
				'slug'           => 'gamma',
				'adoption_token' => $this->token( 'gamma' ),
			),
			'delta/delta.php' => array(
				'slug'           => 'delta',
				'adoption_token' => $this->token( 'delta' ),
			),
		);

		$this->database->queries = array();
		$summaries               = $this->repository->package_activity_summaries( 'plugin', $targets );

		self::assertCount( 1, $this->database->queries );
		self::assertStringContainsString( 'attention_rn = 1', $this->recorded_queries()[0] );

		self::assertSame( $alpha_attention->get_id(), $summaries['alpha/alpha.php']['latest']?->get_id() );
		self::assertSame( $alpha_ok->get_id(), $summaries['alpha/alpha.php']['last_successful']?->get_id() );

		self::assertSame( $beta_fail->get_id(), $summaries['beta/beta.php']['latest']?->get_id() );
		self::assertSame( $beta_ok->get_id(), $summaries['beta/beta.php']['last_successful']?->get_id() );

		self::assertSame( $gamma_attention->get_id(), $summaries['gamma/gamma.php']['latest']?->get_id() );
		self::assertNull( $summaries['gamma/gamma.php']['last_successful'] );

		self::assertSame( $delta_w2->get_id(), $summaries['delta/delta.php']['latest']?->get_id() );
		self::assertNull( $summaries['delta/delta.php']['last_successful'] );

		// Resolving alpha clears its attention override in batched reads too.
		$this->repository->resolve_needs_attention( $alpha_attention->get_id(), $alpha_attention->get_correlation_id(), 7 );
		$after = $this->repository->package_activity_summaries( 'plugin', $targets );
		self::assertSame( $alpha_w2->get_id(), $after['alpha/alpha.php']['latest']?->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $after['gamma/gamma.php']['latest'] );
		self::assertSame( $gamma_attention->get_id(), $after['gamma/gamma.php']['latest']->get_id() );
		self::assertNotSame( $gamma_w2->get_id(), $after['gamma/gamma.php']['latest']->get_id() );
	}

	public function test_departed_lifetime_needs_attention_never_bleeds_into_current_summary(): void {
		$old_token = 'gh:R_alpha:22222222-2222-4222-8222-222222222222';
		$w1        = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-old-1' );
		self::assertSame( $w1->get_id(), $this->repository->claim_next()?->get_id() );
		$attention = $this->repository->finish( $w1->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );

		$ok = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_alpha', $this->request( 'alpha' ), 'main', 'branch', 1 );
		$ok = $this->repository->finish( $ok->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		// Reassign row 0 to a departed adoption lifetime and leave it unresolved.
		$this->database->rows[0]['request_json'] = str_replace( $this->token( 'alpha' ), $old_token, (string) $this->database->rows[0]['request_json'] );
		$this->database->rows[0]['resolved_at']  = null;
		$this->database->rows[0]['resolved_by']  = null;

		$single = $this->repository->package_activity_summary( 'plugin', 'alpha', $this->token( 'alpha' ) );
		self::assertSame( $ok->get_id(), $single['latest']?->get_id() );

		$batched = $this->repository->package_activity_summaries(
			'plugin',
			array(
				'alpha/alpha.php' => array(
					'slug'           => 'alpha',
					'adoption_token' => $this->token( 'alpha' ),
				),
				'beta/beta.php'   => array(
					'slug'           => 'beta',
					'adoption_token' => $this->token( 'beta' ),
				),
			)
		);
		self::assertSame( $ok->get_id(), $batched['alpha/alpha.php']['latest']?->get_id() );
	}

	public function test_half_resolved_needs_attention_row_fails_closed_in_single_and_batched_summaries(): void {
		$w1 = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-half-1' );
		$w2 = $this->admit_single_webhook( $this->repository, 'alpha', 'delivery-half-2' );
		self::assertSame( $w1->get_id(), $this->repository->claim_next()?->get_id() );
		$this->repository->finish( $w1->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		self::assertNotNull( $this->repository->find_exact( $w2->get_id() ) );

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
			$this->repository->package_activity_summaries(
				'plugin',
				array(
					'alpha/alpha.php' => array(
						'slug'           => 'alpha',
						'adoption_token' => $this->token( 'alpha' ),
					),
					'beta/beta.php'   => array(
						'slug'           => 'beta',
						'adoption_token' => $this->token( 'beta' ),
					),
				)
			);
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
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->database_lifecycle,
			configured_max_attempt_rows: 200,
			activity: $activity
		);
	}

	private function admit_single_webhook( DeploymentAttemptRepository $repository, string $slug, string $delivery_id ): DeploymentAttempt {
		return $repository->admit_webhook_batch(
			'gh',
			$delivery_id,
			hash( 'sha256', $delivery_id ),
			array( $this->target( $slug ) )
		)[0];
	}

	private function token( string $slug ): string {
		return 'gh:R_' . $slug . ':11111111-1111-4111-8111-111111111111';
	}

	/** @return array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest} */
	private function target( string $slug, string $type = 'plugin' ): array {
		return array(
			'operation'               => 'update',
			'package_type'            => $type,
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

		return new DeploymentRequest(
			'org/' . $slug,
			'profile_1',
			true,
			'main',
			$slug,
			null,
			DeploymentPolicy::AUTOMATIC,
			1,
			null,
			$identifier,
			$token
		);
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
