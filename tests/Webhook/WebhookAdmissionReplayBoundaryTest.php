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
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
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

	/**
	 * @return array{attempts: DeploymentAttemptRepository, coordinator: DeploymentCoordinator, processor: WebhookProcessor}
	 */
	private function build_stack( bool $use_real_database_lifecycle = false ): array {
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

		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$policy   = $this->standard_policy();
		$provider = new WebhookAdmissionBoundaryProvider( $policy );
		$registry = new ProviderRegistry( array( $provider ) );

		$lifecycle = $use_real_database_lifecycle
			? new Database( $this->attempt_database )
			: $this->createStub( Database::class );
		$attempts  = new DeploymentAttemptRepository(
			$this->attempt_database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-12 12:00:00 UTC' ),
			database_lifecycle: $lifecycle
		);
		$lock      = $this->createMock( WordPressUpdaterLock::class );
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

		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_materials' )->willReturn(
			array(
				'repo-profile' => array(
					'scope'        => 'repository',
					'target'       => 'owner/repository',
					'authority_id' => '1001',
					'secret'       => $this->secret,
				),
			)
		);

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

			public function get_constant_names(): array {
				return array();
			}

			public function webhook_from_constants( array $constants ): ?array {
				unset( $constants );

				return null;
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
		return WebhookEnvelope::events(
			new PushEvent(
				ProviderCode::parse( 'gh' ),
				'owner/repository',
				'1001',
				'main',
				str_repeat( 'a', 40 ),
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
