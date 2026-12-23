<?php
/**
 * Repository-level regression tests for Standard Webhooks replay-claim commit boundaries.
 *
 * Exercises DeploymentAttemptRepository, DeploymentCoordinator, SignedWebhookVerifier,
 * and WebhookProcessor together against transactional and wp_options CAS doubles.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Webhook;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\OptionsLeaseDatabase;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookProcessor;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

/**
 * Verifies real DeploymentAttemptRepository + DeploymentCoordinator + WebhookProcessor
 * replay-claim retention across COMMIT throws, post-commit logging throws, and pre-commit failures.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class WebhookAdmissionReplayBoundaryTest extends TestCase {

	private const NOW = 1700000000;

	private AttemptRepositoryDatabase $attempt_database;
	private OptionsLeaseDatabase $replay_database;
	private string $secret;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
		require_once __DIR__ . '/WebhookAdmissionLoggingFunctions.php';

		$this->attempt_database                             = new AttemptRepositoryDatabase();
		$this->replay_database                              = new OptionsLeaseDatabase();
		$this->secret                                       = $this->standard_webhook_secret( 'real-repo-boundary-test-key-0032' );
		$GLOBALS['ran_booster_test_fail_log_json_encode']   = false;
		$GLOBALS['ran_booster_test_log_json_encode_throws'] = 0;
		$GLOBALS['ran_booster_attempt_cache_deletes']       = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = $this->replay_database;
		BoosterLogger::configure_capture( null );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );
		unset( $GLOBALS['ran_booster_test_fail_log_json_encode'], $GLOBALS['ran_booster_test_log_json_encode_throws'], $GLOBALS['wpdb'] );
	}

	public function test_commit_throw_classifies_as_commit_failure_and_retains_replay_claim(): void {
		$stack                                       = $this->build_stack();
		$original_failure                            = new RuntimeException( 'simulated connection drop during COMMIT' );
		$this->attempt_database->fail_query_contains = 'COMMIT';
		$this->attempt_database->query_failure       = $original_failure;

		$body    = '{"ref":"refs/heads/main"}';
		$id      = 'msg_real_commit_throw';
		$headers = $this->signed_headers( $id, $body );

		$response = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers ) );

		self::assertSame( 500, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook processing failed.' ), $response->get_data() );
		self::assertTrue( $stack['attempts']->last_webhook_admission_commit_attempted() );
		self::assertTrue( $stack['coordinator']->last_webhook_admission_committed() );
		self::assertCount( 1, $this->replay_database->rows, 'Replay claim must be retained when COMMIT throws.' );

		// Replaying the exact same delivery is rejected with 401 and does not re-enter admission.
		$queries_before = count( $this->attempt_database->queries );
		$replay         = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers ) );
		self::assertSame( 401, $replay->get_status() );
		self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $replay->get_data() );
		self::assertSame( $queries_before, count( $this->attempt_database->queries ) );

		// Direct repository call confirms COMMIT throw is converted to DeploymentStorageFailure::transaction_commit_failed().
		$direct_throw                                = new RuntimeException( 'direct COMMIT throw' );
		$this->attempt_database->fail_query_contains = 'COMMIT';
		$this->attempt_database->query_failure       = $direct_throw;
		try {
			$stack['attempts']->admit_webhook_batch( 'gh', 'msg_direct_commit_throw', hash( 'sha256', $body ), array() );
			self::fail( 'COMMIT throw must be converted into DeploymentStorageFailure.' );
		} catch ( DeploymentStorageFailure $failure ) {
			self::assertTrue( $failure->is_commit_failure() );
			self::assertSame( $direct_throw, $failure->getPrevious() );
			self::assertTrue( $stack['attempts']->last_webhook_admission_commit_attempted() );
		}
	}

	public function test_post_commit_logging_throw_retains_replay_claim(): void {
		$stack = $this->build_stack();
		BoosterLogger::configure_capture( new TemporaryDebugCapture( null ) );
		$GLOBALS['ran_booster_test_fail_log_json_encode'] = true;

		$body    = '{"ref":"refs/heads/main"}';
		$id      = 'msg_real_post_commit_log_throw';
		$headers = $this->signed_headers( $id, $body );

		$response = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers ) );

		self::assertSame( 500, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook processing failed.' ), $response->get_data() );
		self::assertSame( 1, $GLOBALS['ran_booster_test_log_json_encode_throws'] );
		self::assertCount( 1, $this->attempt_database->rows, 'Webhook attempt must already be durably committed before post-commit logging.' );
		self::assertSame( 'queued', $this->attempt_database->rows[0]['state'] );
		self::assertTrue( $stack['attempts']->last_webhook_admission_commit_attempted() );
		self::assertTrue( $stack['coordinator']->last_webhook_admission_committed() );
		self::assertCount( 1, $this->replay_database->rows, 'Replay claim must be retained when post-commit logging throws.' );

		// Even after logging recovers, replaying the same delivery must be rejected with 401.
		$GLOBALS['ran_booster_test_fail_log_json_encode'] = false;
		$replay = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers ) );
		self::assertSame( 401, $replay->get_status() );
		self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $replay->get_data() );
		self::assertCount( 1, $this->attempt_database->rows );
	}

	public function test_confirmed_pre_commit_500_and_503_failures_release_replay_claim_so_retries_succeed(): void {
		$body = '{"ref":"refs/heads/main"}';

		// 1. Pre-commit 500: INSERT fails inside DeploymentAttemptRepository::admit_webhook_batch().
		$stack                               = $this->build_stack();
		$this->attempt_database->fail_insert = true;
		$id_insert                           = 'msg_real_pre_commit_insert_500';
		$headers_insert                      = $this->signed_headers( $id_insert, $body );
		$failed_insert                       = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_insert ) );
		self::assertSame( 500, $failed_insert->get_status() );
		self::assertFalse( $stack['attempts']->last_webhook_admission_commit_attempted() );
		self::assertFalse( $stack['coordinator']->last_webhook_admission_committed() );
		self::assertSame( array(), $this->attempt_database->rows );
		self::assertSame( array(), $this->replay_database->rows, 'Pre-commit 500 INSERT failure must release the replay claim.' );

		$this->attempt_database->fail_insert = false;
		$retry_insert                        = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_insert ) );
		self::assertSame( 202, $retry_insert->get_status() );
		self::assertCount( 1, $this->attempt_database->rows );
		self::assertCount( 1, $this->replay_database->rows );
		self::assertSame( 401, $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_insert ) )->get_status() );

		// 2. Pre-commit 500: START TRANSACTION throws a Throwable before COMMIT is attempted.
		$this->attempt_database->rows                = array();
		$this->replay_database->rows                 = array();
		$this->attempt_database->fail_query_contains = 'START TRANSACTION';
		$this->attempt_database->query_failure       = new RuntimeException( 'transient pre-commit transaction error' );
		$id_start                                    = 'msg_real_pre_commit_start_500';
		$headers_start                               = $this->signed_headers( $id_start, $body );
		$failed_start                                = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_start ) );
		self::assertSame( 500, $failed_start->get_status() );
		self::assertFalse( $stack['attempts']->last_webhook_admission_commit_attempted() );
		self::assertFalse( $stack['coordinator']->last_webhook_admission_committed() );
		self::assertSame( array(), $this->attempt_database->rows );
		self::assertSame( array(), $this->replay_database->rows, 'Pre-commit START TRANSACTION throw must release the replay claim.' );

		$retry_start = $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_start ) );
		self::assertSame( 202, $retry_start->get_status() );
		self::assertCount( 1, $this->attempt_database->rows );
		self::assertSame( 401, $stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_start ) )->get_status() );

		// 3. Pre-commit 503: unsupported database fails before transaction starts and releases claim cleanly.
		$this->attempt_database->rows           = array();
		$this->replay_database->rows            = array();
		$this->attempt_database->innodb_support = 'NO';
		$unsupported_stack                      = $this->build_stack( use_real_database_lifecycle: true );
		$id_503                                 = 'msg_real_pre_commit_unsupported_503';
		$headers_503                            = $this->signed_headers( $id_503, $body );
		$failed_503                             = $unsupported_stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_503 ) );
		self::assertSame( 503, $failed_503->get_status() );
		self::assertFalse( $unsupported_stack['attempts']->last_webhook_admission_commit_attempted() );
		self::assertFalse( $unsupported_stack['coordinator']->last_webhook_admission_committed() );
		self::assertSame( array(), $this->attempt_database->rows );
		self::assertSame( array(), $this->replay_database->rows, 'Pre-commit 503 unsupported_database failure must release the replay claim.' );

		$this->attempt_database->innodb_support = 'DEFAULT';
		$recovered_stack                        = $this->build_stack( use_real_database_lifecycle: true );
		$retry_503                              = $recovered_stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_503 ) );
		self::assertSame( 202, $retry_503->get_status() );
		self::assertCount( 1, $this->attempt_database->rows );
		self::assertSame( 401, $recovered_stack['processor']->handle( 'gh', $this->request_callback( $body, $headers_503 ) )->get_status() );
	}

	public function test_per_target_webhook_push_cooldown_skips_bursts_allows_other_targets_expiry_and_manual_reinstall(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$capture_dir                             = sys_get_temp_dir() . '/ran-booster-cooldown-capture-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $capture_dir, 0700 ) );
		$capture = new TemporaryDebugCapture(
			$capture_dir . '/secrets.php',
			static fn (): int => strtotime( '2026-12-12T12:00:00Z' )
		);
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		try {
			$now   = new DateTimeImmutable( '2026-12-12 12:00:00 UTC' );
			$stack = $this->build_stack(
				clock: static function () use ( &$now ): DateTimeImmutable {
					return $now;
				},
				activity: new ActivityStore( $this->attempt_database, 'wp_ran_booster_activity' ),
				include_beta: true
			);

			$commit_a = str_repeat( 'a', 40 );
			$commit_b = str_repeat( 'b', 40 );
			$commit_c = str_repeat( 'c', 40 );
			$commit_d = str_repeat( 'd', 40 );
			$commit_e = str_repeat( 'e', 40 );
			$alpha    = static fn ( string $commit ): string => '{"repository":"owner/repository","repository_id":"1001","commit":"' . $commit . '"}';
			$beta     = static fn ( string $commit ): string => '{"repository":"owner/beta","repository_id":"2002","commit":"' . $commit . '"}';

			// 1. First signed push (Commit A) for example is admitted and queued at T=0.
			$body_a = $alpha( $commit_a );
			$first  = $stack['processor']->handle( 'gh', $this->request_callback( $body_a, $this->signed_headers( 'msg_cd_a1', $body_a ) ) );
			self::assertSame( 202, $first->get_status() );
			self::assertSame( array( 'message' => 'Webhook accepted.' ), $first->get_data() );
			self::assertCount( 1, $this->attempt_database->rows );
			self::assertCount( 1, $this->attempt_database->activity_rows );

			// 2. While Commit A is queued: duplicate push of Commit A at T+10s is cooled down; distinct Commit B at T+15s IS admitted.
			$now   = new DateTimeImmutable( '2026-12-12 12:00:10 UTC' );
			$dup_a = $stack['processor']->handle( 'gh', $this->request_callback( $body_a, $this->signed_headers( 'msg_cd_a_dup', $body_a ) ) );
			self::assertSame( 202, $dup_a->get_status() );
			self::assertSame( array( 'message' => 'Webhook accepted.' ), $dup_a->get_data() );
			self::assertCount( 1, $this->attempt_database->rows );
			self::assertCount( 1, $this->attempt_database->activity_rows );
			$response_text = implode( ' ', array_map( 'strval', $dup_a->get_data() ) );
			self::assertStringNotContainsString( $this->secret, $response_text );
			self::assertStringNotContainsString( 'example', $response_text );

			$now    = new DateTimeImmutable( '2026-12-12 12:00:15 UTC' );
			$body_b = $alpha( $commit_b );
			$push_b = $stack['processor']->handle( 'gh', $this->request_callback( $body_b, $this->signed_headers( 'msg_cd_b1', $body_b ) ) );
			self::assertSame( 202, $push_b->get_status() );
			self::assertCount( 2, $this->attempt_database->rows );
			self::assertSame( $commit_b, $this->attempt_database->rows[1]['requested_ref'] );
			self::assertCount( 2, $this->attempt_database->activity_rows );

			// 3. While Commit A is running: duplicate push of newest SHA (Commit B) is cooled down; distinct Commit C IS admitted.
			$running_a = $stack['attempts']->claim_next();
			self::assertNotNull( $running_a );
			$now   = new DateTimeImmutable( '2026-12-12 12:00:20 UTC' );
			$dup_b = $stack['processor']->handle( 'gh', $this->request_callback( $body_b, $this->signed_headers( 'msg_cd_b_dup', $body_b ) ) );
			self::assertSame( 202, $dup_b->get_status() );
			self::assertCount( 2, $this->attempt_database->rows );
			self::assertCount( 2, $this->attempt_database->activity_rows );

			$body_c = $alpha( $commit_c );
			$push_c = $stack['processor']->handle( 'gh', $this->request_callback( $body_c, $this->signed_headers( 'msg_cd_c1', $body_c ) ) );
			self::assertSame( 202, $push_c->get_status() );
			self::assertCount( 3, $this->attempt_database->rows );
			self::assertSame( $commit_c, $this->attempt_database->rows[2]['requested_ref'] );

			// 4. Finish A (succeeded), B (succeeded), and C (failed): duplicate Commit C is cooled down; quick-fix Commit D IS admitted.
			$stack['attempts']->finish( $running_a->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
			$claimed_b = $stack['attempts']->claim_next();
			self::assertNotNull( $claimed_b );
			$stack['attempts']->finish( $claimed_b->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
			$claimed_c = $stack['attempts']->claim_next();
			self::assertNotNull( $claimed_c );
			$stack['attempts']->finish( $claimed_c->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE ) );

			$now   = new DateTimeImmutable( '2026-12-12 12:00:30 UTC' );
			$dup_c = $stack['processor']->handle( 'gh', $this->request_callback( $body_c, $this->signed_headers( 'msg_cd_c_dup', $body_c ) ) );
			self::assertSame( 202, $dup_c->get_status() );
			self::assertCount( 3, $this->attempt_database->rows );

			$body_d = $alpha( $commit_d );
			$push_d = $stack['processor']->handle( 'gh', $this->request_callback( $body_d, $this->signed_headers( 'msg_cd_d1', $body_d ) ) );
			self::assertSame( 202, $push_d->get_status() );
			self::assertCount( 4, $this->attempt_database->rows );
			self::assertSame( $commit_d, $this->attempt_database->rows[3]['requested_ref'] );

			// 5. After Commit D succeeds: duplicate Commit D is cooled down; different target (beta) and new Commit E ARE admitted.
			$claimed_d = $stack['attempts']->claim_next();
			self::assertNotNull( $claimed_d );
			$stack['attempts']->finish( $claimed_d->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

			$now   = new DateTimeImmutable( '2026-12-12 12:00:40 UTC' );
			$dup_d = $stack['processor']->handle( 'gh', $this->request_callback( $body_d, $this->signed_headers( 'msg_cd_d_dup', $body_d ) ) );
			self::assertSame( 202, $dup_d->get_status() );
			self::assertCount( 4, $this->attempt_database->rows );

			$beta_body = $beta( $commit_d );
			$push_beta = $stack['processor']->handle( 'gh', $this->request_callback( $beta_body, $this->signed_headers( 'msg_cd_beta', $beta_body ) ) );
			self::assertSame( 202, $push_beta->get_status() );
			self::assertCount( 5, $this->attempt_database->rows );
			self::assertSame( 'beta', $this->attempt_database->rows[4]['package_slug'] );

			$body_e = $alpha( $commit_e );
			$push_e = $stack['processor']->handle( 'gh', $this->request_callback( $body_e, $this->signed_headers( 'msg_cd_e1', $body_e ) ) );
			self::assertSame( 202, $push_e->get_status() );
			self::assertCount( 6, $this->attempt_database->rows );
			self::assertSame( $commit_e, $this->attempt_database->rows[5]['requested_ref'] );

			// Finish Commit E (and beta); within 60s of Commit E (T+99s), duplicate Commit E is cooled down while Manual Reinstall bypasses.
			$claimed_beta = $stack['attempts']->claim_next();
			self::assertNotNull( $claimed_beta );
			$stack['attempts']->finish( $claimed_beta->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
			$claimed_e = $stack['attempts']->claim_next();
			self::assertNotNull( $claimed_e );
			$stack['attempts']->finish( $claimed_e->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

			$now   = new DateTimeImmutable( '2026-12-12 12:01:39 UTC' );
			$dup_e = $stack['processor']->handle( 'gh', $this->request_callback( $body_e, $this->signed_headers( 'msg_cd_e_dup', $body_e ) ) );
			self::assertSame( 202, $dup_e->get_status() );
			self::assertCount( 6, $this->attempt_database->rows );

			$manual_request = new DeploymentRequest(
				'owner/repository',
				'profile_1',
				true,
				'main',
				'example',
				null,
				DeploymentPolicy::AUTOMATIC,
				7,
				installed_identifier: 'example/example.php',
				adoption_token: 'gh:1001:11111111-1111-4111-8111-111111111111'
			);
			$manual_batch   = $stack['coordinator']->queue_manual_updates(
				array(
					array(
						'package_type'            => 'plugin',
						'provider'                => 'gh',
						'provider_repository_id'  => '1001',
						'requested_ref'           => 'main',
						'package_source'          => 'branch',
						'package_source_revision' => 1,
						'request'                 => $manual_request,
					),
				)
			);
			self::assertSame( 1, $manual_batch['queued'] );
			self::assertCount( 7, $this->attempt_database->rows );
			self::assertSame( 'manual', $this->attempt_database->rows[6]['source'] );

			// 6. At T+100s (exact 60s after Commit E's admission at T+40s), a fresh push of Commit E proceeds normally.
			$now     = new DateTimeImmutable( '2026-12-12 12:01:40 UTC' );
			$after_e = $stack['processor']->handle( 'gh', $this->request_callback( $body_e, $this->signed_headers( 'msg_cd_e_after', $body_e ) ) );
			self::assertSame( 202, $after_e->get_status() );
			self::assertCount( 8, $this->attempt_database->rows );
			self::assertSame( 'webhook', $this->attempt_database->rows[7]['source'] );
			self::assertSame( $commit_e, $this->attempt_database->rows[7]['requested_ref'] );

			$log_text = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
			self::assertSame(
				5,
				substr_count( $log_text, '[ran-booster] webhook target skipped (cooldown) {"operation":"update","package_slug":"example","provider":"gh","source":"webhook"}' )
			);
			self::assertStringNotContainsString( $this->secret, $log_text );
			self::assertStringNotContainsString( $capture_dir, $log_text );
		} finally {
			BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'] );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $capture_dir . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $capture_dir . $file );
				}
			}
			if ( is_dir( $capture_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
				rmdir( $capture_dir );
			}
		}
	}

	/**
	 * @param (callable(): DateTimeImmutable)|null $clock
	 * @return array{attempts: DeploymentAttemptRepository, coordinator: DeploymentCoordinator, processor: WebhookProcessor}
	 */
	private function build_stack( bool $use_real_database_lifecycle = false, ?callable $clock = null, ?ActivityStore $activity = null, bool $include_beta = false ): array {
		$slug       = 'example';
		$identifier = $slug . '/' . $slug . '.php';
		$token      = 'gh:1001:11111111-1111-4111-8111-111111111111';

		$this->attempt_database->management[ $identifier ]      = $token;
		$this->attempt_database->management_rows[ $identifier ] = array(
			'package'                => $identifier,
			'adoption_token'         => $token,
			'provider'               => 'gh',
			'provider_repository_id' => '1001',
			'repository'             => 'owner/repository',
			'branch'                 => 'main',
			'private'                => 1,
			'credential_id'          => 'profile_1',
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);

		$package = Plugin::from_wp_array(
			$slug . '/' . $slug . '.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/repository', '1001', 'main', true, 'profile_1' ) );
		$package->set_adoption_token( $token );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		$packages = array( $package );
		if ( $include_beta ) {
			$beta_identifier = 'beta/beta.php';
			$beta_token      = 'gh:2002:22222222-2222-4222-8222-222222222222';
			$this->attempt_database->management[ $beta_identifier ]      = $beta_token;
			$this->attempt_database->management_rows[ $beta_identifier ] = array(
				'package'                => $beta_identifier,
				'adoption_token'         => $beta_token,
				'provider'               => 'gh',
				'provider_repository_id' => '2002',
				'repository'             => 'owner/beta',
				'branch'                 => 'main',
				'private'                => 1,
				'credential_id'          => 'profile_1',
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => 'branch',
				'source_revision'        => 1,
			);
			$beta = Plugin::from_wp_array(
				$beta_identifier,
				array(
					'Name'        => 'Beta',
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Beta',
					'AuthorName'  => '',
				)
			);
			$beta->set_repository( new ManagedRepository( 'gh', 'owner/beta', '2002', 'main', true, 'profile_1' ) );
			$beta->set_adoption_token( $beta_token );
			$beta->set_source( PackageSource::BRANCH, 1 );
			$beta->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
			$packages[] = $beta;
		}

		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$policy   = $this->standard_policy();
		$provider = new WebhookAdmissionBoundaryProvider( $policy );
		$registry = new ProviderRegistry( array( $provider ) );

		if ( $use_real_database_lifecycle ) {
			require_once dirname( __DIR__ ) . '/Storage/StorageTestWpdb.php';
			$lifecycle_database                 = \RAN\Tests\Storage\StorageTestWpdb::create();
			$lifecycle_database->innodb_support = $this->attempt_database->innodb_support;
			$lifecycle                          = new Database( $lifecycle_database );
		} else {
			$lifecycle = $this->createStub( Database::class );
		}
		$attempts = new DeploymentAttemptRepository(
			$this->attempt_database,
			'wp_ran_booster_deployment_attempts',
			$clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-12 12:00:00 UTC' ),
			database_lifecycle: $lifecycle,
			activity: $activity
		);
		$lock     = $this->createMock( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willThrowException( new RuntimeException( 'Execution lock unused in admission boundary test.' ) );

		$coordinator = new DeploymentCoordinator(
			$attempts,
			$plugins,
			$themes,
			$registry,
			new WordPressWorkerWakeup( $attempts ),
			'/unused/maintenance',
			$lock
		);

		$materials = array(
			'repo-profile' => array(
				'scope'        => 'repository',
				'target'       => 'owner/repository',
				'authority_id' => '1001',
				'secret'       => $this->secret,
			),
		);
		if ( $include_beta ) {
			$materials['beta-profile'] = array(
				'scope'        => 'repository',
				'target'       => 'owner/beta',
				'authority_id' => '2002',
				'secret'       => $this->secret,
			);
		}
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_materials' )->willReturn( $materials );

		$verifier  = new SignedWebhookVerifier( $secrets, static fn (): int => self::NOW );
		$processor = new WebhookProcessor( $registry, $coordinator, $verifier );

		return array(
			'attempts'    => $attempts,
			'coordinator' => $coordinator,
			'processor'   => $processor,
		);
	}

	/** @return array<string, string> */
	private function signed_headers( string $webhook_id, string $body ): array {
		$ts = (string) self::NOW;

		return array(
			'webhook-id'        => $webhook_id,
			'webhook-timestamp' => $ts,
			'webhook-signature' => $this->standard_webhook_signature( $webhook_id, $ts, $body, $this->secret ),
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return callable(): array{body: string, headers: array<string, string>}
	 */
	private function request_callback( string $body, array $headers ): callable {
		return static fn (): array => array(
			'body'    => $body,
			'headers' => $headers,
		);
	}

	private function standard_webhook_secret( string $raw_bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Build synthetic test signing keys at runtime.
		return 'whsec_' . base64_encode( $raw_bytes );
	}

	private function standard_webhook_signature( string $id, string $ts, string $payload, string $key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode test signing fixture key.
		$raw = base64_decode( substr( $key, 6 ), true );
		self::assertIsString( $raw );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Standard Webhooks v1 signature fixture.
		return 'v1,' . base64_encode( hash_hmac( 'sha256', $id . '.' . $ts . '.' . $payload, $raw, true ) );
	}

	private function standard_policy(): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return new class() implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
			public function get_provider(): ProviderCode {
				return ProviderCode::parse( 'gh' );
			}

			public function get_retained_headers(): array {
				return array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' );
			}

			public function get_signature_header(): string {
				return 'webhook-signature';
			}

			public function get_verification_scheme(): string {
				return WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS;
			}

			public function normalize_webhook( array $metadata, mixed $secret ): array {
				unset( $metadata, $secret );

				return array(
					'label'        => '',
					'scope'        => 'repository',
					'target'       => '',
					'authority_id' => '',
					'secret'       => '',
				);
			}

			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );

				return null;
			}

			public function authorize_webhook( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
				foreach ( $verification->get_profiles() as $profile ) {
					if ( 'repository' === $profile['scope'] && $profile['authority_id'] === $repository_authority_id && $profile['target'] === $repository ) {
						return true;
					}
				}

				return false;
			}

			public function repository_target_matches( string $target, string $repository_locator ): bool {
				return 0 === strcasecmp( $target, $repository_locator );
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test that consumes it.
final readonly class WebhookAdmissionBoundaryProvider implements RepositoryProvider, WebhookNormalizer {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public function __construct( private ProviderWebhookPolicy $policy ) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_decode_json_decode -- Isolated test fixture decodes its own synthetic payload.
		$decoded       = json_decode( $request->get_body(), true );
		$repository    = is_array( $decoded ) && is_string( $decoded['repository'] ?? null ) ? $decoded['repository'] : 'owner/repository';
		$repository_id = is_array( $decoded ) && is_string( $decoded['repository_id'] ?? null ) ? $decoded['repository_id'] : '1001';
		$commit        = is_array( $decoded ) && is_string( $decoded['commit'] ?? null ) ? $decoded['commit'] : str_repeat( 'a', 40 );

		return WebhookEnvelope::events(
			new PushEvent(
				ProviderCode::parse( 'gh' ),
				$repository,
				$repository_id,
				'main',
				$commit,
				(string) $request->get_header( 'webhook-id' )
			)
		);
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->policy;
	}

	public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
		return new \RAN\RepositoryProvider\ProviderDiagnosticResult(
			\RAN\RepositoryProvider\ProviderDiagnosticResult::WARNING,
			'test.webhook.delivery_unverified',
			'Test webhook delivery is not verified.',
			'Use a provider test delivery.'
		);
	}
}
