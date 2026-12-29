<?php
/**
 * Unit tests for inbound webhook intake, authentication, and log/warning isolation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Webhook;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\WebhookNormalizer as GitHubWebhookNormalizer;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy as GitHubWebhookPolicy;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\OptionsLeaseDatabase;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookProcessor;
use RAN\Webhook\WebhookResponse;
use RAN\Webhook\WebhookStateStore;
use RuntimeException;
use SensitiveParameter;
use Throwable;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies inbound webhook intake, authentication, passive verification, replay protection, and log/warning isolation. */
final class WebhookProcessorTest extends TestCase {
	use WebhookTestFixtures;

	public const WEBHOOK_SECRET = 'processor-test-webhook-secret-0001';
	private const STANDARD_NOW  = 1700000000;

	public function test_unknown_and_unsupported_providers_fail_closed(): void {
		$request_calls = 0;
		$request       = static function () use ( &$request_calls ): array {
			++$request_calls;

			return array(
				'body'    => '{}',
				'headers' => array(),
			);
		};
		$metadata_only = new class() implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}
		};

		self::assertSame( 404, $this->processor( new ProviderRegistry() )->handle( 'bb', $request )->get_status() );
		self::assertSame( 404, $this->processor( new ProviderRegistry( array( $metadata_only ) ) )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, $request_calls );
	}

	#[DataProvider( 'callback_failure_provider' )]
	public function test_callback_failure_reports_current_availability( Throwable $failure, int $expected ): void {
		$secrets     = self::default_secrets();
		$coordinator = self::stub_deployment_coordinator();
		$processor   = new WebhookProcessor( self::envelope_registry( WebhookEnvelope::probe() ), $coordinator, new SignedWebhookVerifier( $secrets ) );
		$response    = $processor->handle( 'gh', static fn (): array => throw $failure );

		self::assertSame( $expected, $response->get_status() );
		self::assertSame( 0, $secrets->calls );
		self::assertSame( 0, $coordinator->calls );
	}

	/** @return iterable<string, array{Throwable, int}> */
	public static function callback_failure_provider(): iterable {
		yield 'invalid-input' => array( new InvalidArgumentException( 'test' ), 400 );
		yield 'unknown-provider' => array( UnknownProvider::for_code(), 404 );
		yield 'unsupported-capability' => array( UnsupportedProviderCapability::for_provider(), 404 );
	}

	#[DataProvider( 'rejection_status_provider' )]
	public function test_provider_rejections_return_only_fixed_data( int $status, int $expected, string $message ): void {
		$body      = 'synthetic body for webhook';
		$profile   = 'synthetic-matched-profile';
		$failure   = 'synthetic-failure-alpha';
		$processor = $this->processor(
			self::registry(
				static function ( WebhookRequest $request ) use ( $status, &$failure, $profile ): WebhookEnvelope {
					self::assertSame( $profile, $request->require_verification()->get_profiles()[0]['id'] );
					throw new WebhookRejected( $status, $failure );
				}
			),
			materials: array( $profile => self::webhook_profile( self::WEBHOOK_SECRET, 'owner', 'synthetic-target' ) )
		);

		$this->with_debug_capture(
			'ran-webhook-rejection',
			static function ( TemporaryDebugCapture $capture, Closure $advance_clock ) use ( $processor, $body, &$failure, $expected, $message ): void {
				self::assertTrue( BoosterLogger::log( 'capture control' ) );
				foreach ( array(
					'alpha'  => 'synthetic-failure-alpha',
					'canary' => 'synthetic-failure-beta ' . self::WEBHOOK_SECRET . ' ' . hash( 'sha256', $body ) . ' https://fake:password@example.invalid/',
				) as $label => $failure ) {
					$capture->start();
					$advance_clock();
					self::assert_webhook_response( $processor->handle( 'gh', self::signed_request( $body ) ), $expected, $message, $label );
					self::assertSame( array( self::intake_log_line( 'rejected' ) ), self::capture_lines( $capture ), $label );
				}
			}
		);
	}

	/** @return iterable<string, array{int, int, string}> */
	public static function rejection_status_provider(): iterable {
		yield 'bad request' => array( 400, 400, 'Invalid webhook request.' );
		yield 'authentication' => array( 401, 401, 'Webhook authentication failed.' );
		yield 'forbidden' => array( 403, 401, 'Webhook authentication failed.' );
		yield 'too large' => array( 413, 413, 'Webhook request is too large.' );
		yield 'unavailable' => array( 503, 401, 'Webhook authentication failed.' );
		yield 'other' => array( 418, 500, 'Webhook request rejected.' );
	}

	public function test_rejection_boundaries_keep_fixed_responses_and_safe_logs(): void {
		$body      = 'synthetic-profile-text https://fake-user:fake-password@example.invalid/';
		$details   = self::WEBHOOK_SECRET . ' ' . $body . ' ' . hash( 'sha256', $body ) . ' token-canary db-canary';
		$processor = $this->processor(
			self::envelope_registry( WebhookEnvelope::probe() ),
			materials: array( 'synthetic-profile-text' => self::webhook_profile( self::WEBHOOK_SECRET, 'owner', 'synthetic-profile-text' ) )
		);
		$request   = self::signed_request( $body );
		$gh        = static fn ( callable $req ): Closure => static fn (): WebhookResponse => $processor->handle( 'gh', $req );
		$throw_cb  = static fn ( Throwable $failure ): Closure => static fn (): array => throw $failure;
		$throw_env = fn ( Throwable $failure ): WebhookProcessor => $this->processor( self::registry( static fn (): WebhookEnvelope => throw $failure ) );
		$event     = self::webhook_push_event( 'other/repository', 'other-id' );
		$denied    = $this->processor( self::envelope_registry( WebhookEnvelope::events( $event ) ) );
		$fanout    = $this->processor( self::envelope_registry( WebhookEnvelope::events( ...array_fill( 0, 33, $event ) ) ) );

		$cases = array(
			'unknown provider'     => array( static fn () => $processor->handle( 'bb', $request ), 404, 'Webhook provider not found.', 'provider_not_found' ),
			'invalid provider'     => array( static fn () => $processor->handle( 'INVALID!', $request ), 404, 'Webhook provider not found.', 'provider_not_found' ),
			'invalid input'        => array( $gh( $throw_cb( new InvalidArgumentException( $details ) ) ), 400, 'Invalid webhook request.', 'invalid_request' ),
			'callback failure'     => array( $gh( $throw_cb( new RuntimeException( $details ) ) ), 500, 'Webhook processing failed.', 'processing_failure' ),
			'provider runtime'     => array( static fn () => $throw_env( new RuntimeException( $details ) )->handle( 'gh', $request ), 500, 'Webhook processing failed.', 'processing_failure' ),
			'provider 403 mapped'  => array( static fn () => $throw_env( new WebhookRejected( 403, $details ) )->handle( 'gh', $request ), 401, 'Webhook authentication failed.', 'rejected' ),
			'configured ref'       => array( $gh( $throw_cb( new CredentialShapedRef() ) ), 400, 'Invalid webhook request.', 'configured_ref_refused' ),
			'bad signature'        => array( $gh( self::webhook_request_callback( $body, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) ), 401, 'Webhook authentication failed.', 'signature_mismatch' ),
			'oversized body'       => array( $gh( self::webhook_request_callback( $body . str_repeat( 'x', 524289 ), array() ) ), 413, 'Webhook request is too large.', 'request_too_large' ),
			'ambiguous headers'    => array( $gh( self::webhook_request_callback( $body, array( 'X-GitHub-Event' => array( 'push', 'ping' ) ) ) ), 400, 'Invalid webhook request.', 'invalid_request' ),
			'signature_missing'    => array( $gh( self::webhook_request_callback( $body, array() ) ), 401, 'Webhook authentication failed.', 'signature_missing' ),
			'signature_malformed'  => array( $gh( self::webhook_request_callback( $body, array( 'X-Hub-Signature-256' => $details ) ) ), 401, 'Webhook authentication failed.', 'signature_malformed' ),
			'authorization denied' => array( static fn () => $denied->handle( 'gh', $request ), 401, 'Webhook authentication failed.', 'scope_mismatch' ),
			'excess fan-out'       => array( static fn () => $fanout->handle( 'gh', $request ), 400, 'Invalid webhook request.', 'event_fanout_exceeded' ),
		);

		foreach ( array(
			'storage conflict'    => array( DeploymentStorageFailure::delivery_conflict(), 409, 'Webhook delivery conflict.', 'delivery_conflict' ),
			'storage unsupported' => array( DeploymentStorageFailure::unsupported_database(), 503, 'Webhook processing is temporarily unavailable.', 'database_unsupported' ),
			'storage capacity'    => array( DeploymentStorageFailure::capacity_exhausted(), 503, 'Webhook processing is temporarily unavailable.', 'capacity_exhausted' ),
			'storage unavailable' => array( DeploymentStorageFailure::unavailable(), 500, 'Webhook processing failed.', 'storage_failure' ),
			'storage throwable'   => array( new RuntimeException( $details ), 500, 'Webhook processing failed.', 'processing_failure' ),
		) as $label => [ $failure, $status, $message, $reason ] ) {
			$event_processor = $this->event_processor( self::stub_deployment_coordinator( failure: $failure ) );
			$cases[ $label ] = array( static fn () => $event_processor->handle( 'gh', $request ), $status, $message, $reason );
		}

		foreach ( array(
			'profiles_missing' => array(),
			'secret_invalid'   => array( 'private-profile' => self::webhook_profile( 'short' ) ),
		) as $reason => $materials ) {
			$invalid          = $this->processor( self::envelope_registry( WebhookEnvelope::probe() ), materials: $materials );
			$cases[ $reason ] = array( static fn () => $invalid->handle( 'gh', $request ), 401, 'Webhook authentication failed.', $reason );
		}

		foreach ( array_merge( array( null, 'unknown', "ignored_ref\n" ), WebhookRejected::REASONS ) as $reason ) {
			$is_known                       = null !== $reason && in_array( $reason, WebhookRejected::REASONS, true );
			$suffix                         = $reason ?? 'legacy';
			$ignored                        = $this->processor( self::envelope_registry( WebhookEnvelope::ignored( $reason ) ) );
			$rejected                       = $throw_env( new WebhookRejected( 400, $details, $reason ) );
			$unavail                        = 'secret_store_unavailable' === $reason;
			$cases[ 'ignored:' . $suffix ]  = array( static fn () => $ignored->handle( 'gh', $request ), 202, 'Webhook accepted.', $is_known ? $reason : 'ignored' );
			$cases[ 'rejected:' . $suffix ] = array( static fn () => $rejected->handle( 'gh', $request ), $unavail ? 503 : 400, $unavail ? 'Webhook processing is temporarily unavailable.' : 'Invalid webhook request.', $is_known ? $reason : 'rejected' );
		}
		$cases['verified probe'] = array( $gh( $request ), 200, 'Webhook verified.', 'probe_verified' );

		$this->with_debug_capture(
			'ran-webhook-boundaries',
			static function ( TemporaryDebugCapture $capture, Closure $advance_clock, ?string $php_log ) use ( $cases ): void {
				self::assertIsString( $php_log );
				self::emit_native_log( 'synthetic-direct-log-control' );
				$direct_baseline = self::read_file_contents( $php_log );
				self::assertStringContainsString( 'synthetic-direct-log-control', $direct_baseline );
				self::assertTrue( BoosterLogger::log( 'capture control' ) );
				self::assertTrue( BoosterLogger::capture_webhook( 'rejected' ) );
				self::assertTrue( BoosterLogger::capture_webhook( 'rejected' ) );
				self::assertCount( 3, $capture->snapshot()['entries'] );

				foreach ( $cases as $label => [ $invoke, $status, $message, $reason ] ) {
					$capture->start();
					self::assertTrue( BoosterLogger::log( 'capture control' ) );
					$advance_clock();
					self::assert_webhook_response( $invoke(), $status, $message, $label );
					self::assertSame( array( '[ran-booster] capture control []', self::intake_log_line( $reason ) ), self::capture_lines( $capture ), $label );
					self::assertSame( $direct_baseline, self::read_file_contents( $php_log ), $label );
				}
			},
			true
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_intake_capture_is_private_when_wordpress_debug_log_is_disabled(): void {
		$this->assert_intake_capture_privacy( false );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_intake_capture_is_private_and_storage_warnings_stay_isolated_when_wordpress_debug_log_is_enabled(): void {
		$this->assert_intake_capture_privacy( true );
		$this->assert_capture_storage_warnings_isolated();
	}

	private function assert_intake_capture_privacy( bool $enabled ): void {
		self::assertFalse( defined( 'WP_DEBUG_LOG' ) );
		define( 'WP_DEBUG_LOG', $enabled );
		$this->with_debug_capture(
			'ran-webhook-private',
			function ( TemporaryDebugCapture $capture, Closure $advance_clock, ?string $php_log ) use ( $enabled ): void {
				unset( $advance_clock );
				self::assertIsString( $php_log );
				self::emit_native_log( 'native-positive-control' );
				self::assertTrue( BoosterLogger::log( 'ordinary-positive-control' ) );
				$baseline = self::read_file_contents( $php_log );
				self::assertStringContainsString( 'native-positive-control', $baseline );
				self::assertSame( $enabled, str_contains( $baseline, 'ordinary-positive-control' ) );
				self::assertCount( 1, $capture->snapshot()['entries'] );

				$capture->start();
				$processor = $this->event_processor( self::stub_deployment_coordinator( failure: DeploymentStorageFailure::delivery_conflict() ) );
				$body      = '{"private":"body-canary"}';
				$headers   = headers_list();
				ob_start();
				try {
					$response = $processor->handle( 'gh', self::signed_request( $body ) );
				} finally {
					$output = ob_get_clean();
				}

				self::assertSame( '', $output );
				self::assertSame( $headers, headers_list() );
				self::assert_webhook_response( $response, 409, 'Webhook delivery conflict.' );
				$entries = $capture->snapshot()['entries'];
				self::assertCount( 1, $entries );
				self::assertSame( self::intake_log_line( 'delivery_conflict' ), $entries[0]['line'] );
				self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $entries[0]['at'] );
				self::assertSame( $baseline, self::read_file_contents( $php_log ) );

				$capture->start();
				self::assertSame( 202, $this->event_processor()->handle( 'gh', self::signed_request( $body ) )->get_status() );
				self::assertSame( array(), $capture->snapshot()['entries'] );
			},
			isolate_error_log: true,
			restore_process_state: false
		);
	}

	private function assert_capture_storage_warnings_isolated(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Enable native warning disclosure in the isolated subprocess.
		error_reporting( E_ALL );
		self::set_ini_values(
			array(
				'log_errors'     => '1',
				'display_errors' => '1',
				'html_errors'    => '0',
			)
		);

		foreach ( array(
			'lock open warning'                    => false,
			'missing capture directory after lock' => true,
		) as $label => $temporary_file_failure ) {
			BoosterLogger::configure_capture( null );
			$directory         = sys_get_temp_dir() . '/ran-webhook-warning-' . bin2hex( random_bytes( 8 ) );
			$capture_directory = $directory . '/capture';
			$php_log           = $directory . '/php.log';
			$capture_file      = $capture_directory . '/ran-booster-debug.php';
			$restore_capture   = static function () use ( $capture_directory ): void {
				if ( is_dir( $capture_directory . '.moved' ) ) {
					self::rename_path( $capture_directory . '.moved', $capture_directory );
				}
			};
			$run_isolated      = static function ( Closure $action ) use ( $restore_capture ): array {
				ob_start();
				try {
					$result = $action();
				} finally {
					$output = ob_get_clean();
					$restore_capture();
				}

				return array( $result, $output );
			};
			$handler_installed = false;
			self::make_directory( $directory );
			try {
				self::make_directory( $capture_directory );
				/** @var bool $armed The clock reads this shared flag after start() returns and the test arms the failure. */
				$armed   = false;
				$capture = new TemporaryDebugCapture(
					$capture_directory . '/secrets.json',
					static function () use ( &$armed, $capture_directory ): int {
						if ( $armed && is_dir( $capture_directory ) ) {
							self::rename_path( $capture_directory, $capture_directory . '.moved' );
						}

						return time();
					}
				);
				$capture->start();
				$armed = $temporary_file_failure;
				if ( ! $temporary_file_failure ) {
					self::chmod_path( $capture_file, 0400 );
				}

				self::set_ini_values( array( 'error_log' => $php_log ) );
				$diagnostics = array();
				$previous    = static function ( int $severity ) use ( &$diagnostics ): bool {
					$diagnostics[] = $severity;

					return false;
				};
				self::install_error_handler( $previous );
				$handler_installed = true;
				BoosterLogger::configure_capture( $capture );

				self::emit_native_log( 'synthetic-warning-log-control' );
				$baseline = self::read_file_contents( $php_log );
				self::assertStringContainsString( 'synthetic-warning-log-control', $baseline, $label );
				if ( ! $temporary_file_failure ) {
					self::assertFalse( BoosterLogger::capture_webhook( 'signature_missing' ), $label );
				}

				$processor             = $this->processor( self::envelope_registry( WebhookEnvelope::probe() ) );
				[ $response, $output ] = $run_isolated( static fn (): WebhookResponse => $processor->handle( 'gh', self::webhook_request_callback( '{}', array() ) ) );

				self::assert_webhook_response( $response, 401, 'Webhook authentication failed.', $label );
				self::assertSame( '', $output, $label );
				self::assertSame( $baseline, self::read_file_contents( $php_log ), $label );
				self::assertSame( array(), $diagnostics, $label );
				self::assertSame( $previous, self::install_error_handler( $previous ), $label );
				restore_error_handler();

				[ $logged, $ordinary_output ] = $run_isolated( static fn (): bool => BoosterLogger::log( 'ordinary storage warning control' ) );
				self::assertTrue( $logged, $label );
				self::assertSame( array(), $diagnostics, $label );
				self::assertSame( '', $ordinary_output, $label );
				$ordinary_log = self::read_file_contents( $php_log );
				self::assertStringNotContainsString( $capture_directory, $ordinary_log, $label );
				self::assertStringContainsString( 'ordinary storage warning control', $ordinary_log, $label );
			} finally {
				$restore_capture();
				if ( $handler_installed ) {
					restore_error_handler();
				}
				if ( ! is_link( $capture_file ) && is_file( $capture_file ) ) {
					self::chmod_path( $capture_file, 0600 );
				}
				self::remove_directory_tree( $directory );
			}
		}
	}

	public function test_pre_intake_boundaries_never_invoke_coordinator(): void {
		$coordinator = self::stub_deployment_coordinator();
		$signed      = self::signed_request( '{}' );

		self::assertSame( 200, $this->processor( self::envelope_registry( WebhookEnvelope::probe() ), $coordinator )->handle( 'gh', $signed )->get_status() );
		self::assertSame( 202, $this->processor( self::envelope_registry( WebhookEnvelope::ignored() ), $coordinator )->handle( 'gh', $signed )->get_status() );
		self::assertSame( 400, $this->processor( self::envelope_registry( WebhookEnvelope::ignored() ), $coordinator )->handle( 'gh', self::webhook_request_callback( '{}', array( 'X-GitHub-Event' => array( 'push', 'ping' ) ) ) )->get_status() );

		$out_of_scope = $this->processor(
			self::envelope_registry( WebhookEnvelope::events( self::webhook_push_event( 'other/repository', 'other-id' ) ) ),
			$coordinator,
			array( 'allowed-profile' => self::webhook_profile( self::WEBHOOK_SECRET, 'repository', 'owner/repository', 'allowed-id' ) )
		);
		self::assertSame( 401, $out_of_scope->handle( 'gh', $signed )->get_status() );

		$normalizer_calls = 0;
		$materials        = array();
		foreach ( range( 1, 16 ) as $index ) {
			$materials[ 'profile-' . $index ] = self::webhook_profile( sprintf( 'processor-test-webhook-secret-%04d', $index ) );
		}
		$false_sig = $this->processor(
			self::registry(
				static function () use ( &$normalizer_calls ): WebhookEnvelope {
					++$normalizer_calls;

					return WebhookEnvelope::ignored();
				}
			),
			$coordinator,
			$materials
		);
		self::assertSame( 401, $false_sig->handle( 'gh', self::webhook_request_callback( '{}', array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) )->get_status() );
		self::assertSame( 0, $normalizer_calls );
		self::assertSame( 0, $coordinator->calls );
	}

	/** @param array{status: 'accepted'|'duplicate', correlation_id: string, accepted_targets: int, runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'} $admission */
	#[DataProvider( 'accepted_admission_provider' )]
	public function test_admission_outcomes_return_only_the_safe_202_receipt( array $admission ): void {
		$body        = '{"secret-canary":"raw-body-canary"}';
		$coordinator = self::stub_deployment_coordinator( result: $admission );
		$response    = $this->event_processor( $coordinator )->handle( 'gh', self::signed_request( $body ) );

		self::assert_webhook_response( $response, 202, 'Webhook accepted.' );
		self::assertSame( 1, $coordinator->calls );
		$rendered = implode( ' ', array_map( 'strval', $response->get_data() ) );
		foreach ( array( 'secret-canary', 'raw-body-canary', self::WEBHOOK_SECRET ) as $canary ) {
			self::assertStringNotContainsString( $canary, $rendered, $canary );
		}
	}

	/** @return iterable<string, array{array{status: 'accepted'|'duplicate', correlation_id: string, accepted_targets: int, runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'}}> */
	public static function accepted_admission_provider(): iterable {
		yield 'accepted scheduled' => array( self::admission_result( 'accepted', str_repeat( 'a', 32 ), 1, 'scheduled' ) );
		yield 'exact duplicate already scheduled' => array( self::admission_result( 'duplicate', str_repeat( 'b', 32 ), 1, 'already_scheduled' ) );
		yield 'accepted unavailable runner' => array( self::admission_result( 'accepted', str_repeat( 'd', 32 ), 1, 'unavailable' ) );
		yield 'accepted zero targets' => array( self::admission_result( 'accepted', str_repeat( 'e', 32 ), 0, 'not_required' ) );
		yield 'duplicate zero targets' => array( self::admission_result( 'duplicate', str_repeat( 'f', 32 ), 0, 'not_required' ) );
	}

	/**
	 * @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>|Throwable $materials_or_failure
	 * @param array<string, string>                                                                               $headers
	 */
	#[DataProvider( 'operator_fixable_refusal_provider' )]
	public function test_only_operator_fixable_refusals_are_recorded_and_only_an_unreadable_store_answers503( string $reason, array|Throwable $materials_or_failure, array $headers, int $status, string $message, bool $recorded ): void {
		$registry    = self::envelope_registry( WebhookEnvelope::events( self::webhook_push_event( 'other/repository', 'other-id' ) ) );
		$coordinator = self::stub_deployment_coordinator();
		$processor   = new WebhookProcessor( $registry, $coordinator, new SignedWebhookVerifier( self::stub_secrets_file( $materials_or_failure ) ) );

		self::assert_webhook_response( $processor->handle( 'gh', self::webhook_request_callback( '{}', $headers ) ), $status, $message, $reason );
		self::assertSame( $recorded ? array( array( 'gh', $reason ) ) : array(), $coordinator->rejected, $reason );
		self::assertSame( 0, $coordinator->calls, $reason );
	}

	/** @return iterable<string, array{string, array<string, array{scope: string, target: string, authority_id: string, secret: string}>|Throwable, array<string, string>, int, string, bool}> */
	public static function operator_fixable_refusal_provider(): iterable {
		$signed = self::signed_hub_headers( '{}', self::WEBHOOK_SECRET );
		$ok     = array( 'ok' => self::webhook_profile( self::WEBHOOK_SECRET ) );

		yield 'secret_store_unavailable' => array( 'secret_store_unavailable', new RuntimeException( 'secret-canary' ), $signed, 503, 'Webhook processing is temporarily unavailable.', true );
		yield 'profile_invalid' => array( 'profile_invalid', array( '' => self::webhook_profile( self::WEBHOOK_SECRET ) ), $signed, 401, 'Webhook authentication failed.', true );
		yield 'secret_invalid' => array( 'secret_invalid', array( 'short' => self::webhook_profile( 'too-short' ) ), $signed, 401, 'Webhook authentication failed.', true );
		yield 'profiles_missing' => array( 'profiles_missing', array(), $signed, 401, 'Webhook authentication failed.', false );
		yield 'signature_mismatch' => array( 'signature_mismatch', $ok, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ), 401, 'Webhook authentication failed.', false );
		yield 'signature_missing' => array( 'signature_missing', $ok, array(), 401, 'Webhook authentication failed.', false );
		yield 'signature_malformed' => array( 'signature_malformed', $ok, array( 'X-Hub-Signature-256' => 'sha256=xyz' ), 401, 'Webhook authentication failed.', false );
		yield 'scope_mismatch' => array( 'scope_mismatch', array( 'ok' => self::webhook_profile( self::WEBHOOK_SECRET, 'repository', 'owner/repository' ) ), $signed, 401, 'Webhook authentication failed.', false );
	}

	public function test_oversized_git_hub_request_does_not_load_secrets_or_invoke_intake(): void {
		$secrets     = self::stub_secrets_file( array() );
		$normalizer  = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
		$coordinator = self::stub_deployment_coordinator();
		$state       = self::state_store();
		$processor   = new WebhookProcessor( self::registry( static fn ( WebhookRequest $request ): WebhookEnvelope => $normalizer->normalize_webhook( $request ) ), $coordinator, new SignedWebhookVerifier( $secrets ), $state->store );

		self::assert_webhook_response( $processor->handle( 'gh', self::webhook_request_callback( str_repeat( 'x', 524289 ), array() ) ), 413, 'Webhook request is too large.' );
		self::assertSame( 0, $secrets->calls );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( array(), $coordinator->rejected );
		self::assertSame( 1, $state->writes );
		self::assertSame( 'request_too_large', $state->store->find_rejection( 'gh' )['reason'] ?? null );

		// A signed delivery at the exact 512 KiB (524288-byte) cap is accepted without triggering 413.
		self::assert_webhook_response( $this->processor( self::envelope_registry( WebhookEnvelope::probe() ), $coordinator )->handle( 'gh', self::signed_request( str_repeat( 'a', 524288 ) ) ), 200, 'Webhook verified.' );
	}

	public function test_normalized_event_fan_out_is_bounded_before_intake(): void {
		$events      = array_map( static fn ( int $index ) => self::webhook_push_event( 'owner/example', '4001', 'branch-' . $index ), range( 1, 33 ) );
		$coordinator = self::stub_deployment_coordinator();
		$request     = self::signed_request( '{}' );

		self::assertSame( 400, $this->processor( self::envelope_registry( WebhookEnvelope::events( ...$events ) ), $coordinator )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 202, $this->processor( self::envelope_registry( WebhookEnvelope::events( ...array_slice( $events, 0, 32 ) ) ), $coordinator )->handle( 'gh', $request )->get_status() );
		self::assertSame( 1, $coordinator->calls );
		self::assertCount( 32, $coordinator->events );
	}

	public function test_intake_receives_only_events_and_body_digest(): void {
		$body        = '{"body-canary":"must-not-cross-intake"}';
		$event       = self::webhook_push_event();
		$coordinator = self::stub_deployment_coordinator();
		$materials   = array(
			'zeta-profile'  => self::webhook_profile( self::WEBHOOK_SECRET ),
			'alpha-profile' => self::webhook_profile( self::WEBHOOK_SECRET ),
		);
		$response    = $this->processor( self::envelope_registry( WebhookEnvelope::events( $event ) ), $coordinator, $materials )->handle( 'gh', self::signed_request( $body ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( hash( 'sha256', $body ), $coordinator->authenticated_body_digest );
		self::assertSame( array( $event ), $coordinator->events );
		$captured = implode( '|', array_merge( $event->to_array(), array( $coordinator->authenticated_body_digest ) ) );
		foreach ( array( $body, self::WEBHOOK_SECRET, 'X-Hub-Signature-256' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $captured, $canary );
		}
	}

	public function test_a_signed_delivery_records_passive_verification_for_booster_and_manual_hooks(): void {
		$body    = '{"zen":"Keep it logically awesome."}';
		$request = self::signed_request( $body );
		$probe   = static fn ( ?string $repository_id, ?string $repository = null ): ProviderRegistry => self::envelope_registry( WebhookEnvelope::probe( $repository_id, $repository ) );
		$managed = array( self::managed_repo( '4001', 'owner/example' ) );

		// Booster-created hook preserves secret provenance; hand-made hook creates a row on push.
		$existing = self::state_store( array( 'gh:4001' => self::verified_record( null, null, 'wh_0123456789abcdef01234567', 2 ) ) );
		self::assertSame( 200, $this->processor( $probe( '4001' ), state: $existing->store, managed_repositories: $managed )->handle( 'gh', $request )->get_status() );
		self::assert_verified_row( $existing->store->find( 'gh', '4001' ), 'test-profile', 'wh_0123456789abcdef01234567', 2, 'booster-created hook' );
		self::assertSame( 1, $existing->writes );

		$manual = self::state_store();
		self::assertSame( 202, $this->event_processor( state: $manual->store, managed: $managed )->handle( 'gh', $request )->get_status() );
		self::assert_verified_row( $manual->store->find( 'gh', '4001' ), 'test-profile', null, null, 'manual hook' );

		// Two-secret push & ping disambiguation: distinct bytes record whichever signed, mismatched repos are excluded, identical covering bytes leave secret ID null.
		$owner_secret = str_repeat( 'a', 40 );
		$repo_secret  = str_repeat( 'b', 40 );
		$distinct     = array(
			'owner_profile' => self::webhook_profile( $owner_secret ),
			'repo_profile'  => self::webhook_profile( $repo_secret, 'repository', 'owner/example', '4001' ),
		);
		$same_bytes   = array(
			'owner_profile' => self::webhook_profile( $owner_secret ),
			'repo_profile'  => self::webhook_profile( $owner_secret, 'repository', 'owner/example', '4001' ),
		);
		$other_repo   = array(
			'other_repo_profile' => self::webhook_profile( $owner_secret, 'repository', 'other/unrelated', '9999' ),
			'owner_profile'      => self::webhook_profile( $owner_secret ),
		);
		$event_reg    = self::envelope_registry( WebhookEnvelope::events( self::webhook_push_event( 'owner/example', '4001', 'main', '', 'delivery-two' ) ) );

		foreach ( array(
			'push by repo'           => array( $event_reg, $distinct, $repo_secret, 202, 'repo_profile' ),
			'push by owner'          => array( $event_reg, $distinct, $owner_secret, 202, 'owner_profile' ),
			'push ambiguous bytes'   => array( $event_reg, $same_bytes, $owner_secret, 202, null ),
			'ping by repo'           => array( $probe( '4001' ), $distinct, $repo_secret, 200, 'repo_profile' ),
			'ping by owner'          => array( $probe( '4001' ), $distinct, $owner_secret, 200, 'owner_profile' ),
			'ping excludes bad repo' => array( $probe( '4001' ), $other_repo, $owner_secret, 200, 'owner_profile' ),
			'ping ambiguous bytes'   => array( $probe( '4001' ), $same_bytes, $owner_secret, 200, null ),
		) as $label => [ $registry, $materials, $secret, $expected_status, $expected_secret_id ] ) {
			$state = self::state_store();
			self::assertSame( $expected_status, $this->processor( $registry, materials: $materials, state: $state->store, managed_repositories: $managed )->handle( 'gh', self::signed_request( $body, $secret ) )->get_status(), $label );
			self::assert_verified_row( $state->store->find( 'gh', '4001' ), $expected_secret_id, null, null, $label );
		}

		// Unmanaged repository push admits cleanly with zero verification writes.
		$unmanaged = self::state_store();
		$coord     = self::stub_deployment_coordinator();
		$un_reg    = self::envelope_registry( WebhookEnvelope::events( self::webhook_push_event( 'owner/unmanaged-repo', '9999', 'main', '', 'delivery-unmanaged' ) ) );
		self::assertSame( 202, $this->processor( $un_reg, $coord, array( 'owner_profile' => self::webhook_profile( $owner_secret ) ), $unmanaged->store, $managed )->handle( 'gh', self::signed_request( $body, $owner_secret ) )->get_status() );
		self::assertCount( 1, $coord->events );
		self::assertSame( 0, $unmanaged->writes );
		self::assertNull( $unmanaged->store->find( 'gh', '9999' ) );

		// Null repository_id, unsigned delivery, and store write failure preserve bounded responses.
		$no_repo = self::state_store();
		self::assertSame( 200, $this->processor( $probe( null ), state: $no_repo->store, managed_repositories: $managed )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, $no_repo->writes );

		$unsigned = self::state_store();
		self::assertSame( 401, $this->processor( $probe( '4001' ), state: $unsigned->store, managed_repositories: $managed )->handle( 'gh', self::webhook_request_callback( $body, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) )->get_status() );
		self::assertSame( array(), $unsigned->store->all() );
		self::assertSame( 'signature_mismatch', $unsigned->store->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( 1, $unsigned->writes );

		$failing = self::state_store( array(), false );
		self::assert_webhook_response( $this->processor( $probe( '4001' ), state: $failing->store, managed_repositories: $managed )->handle( 'gh', $request ), 200, 'Webhook verified.' );
		self::assertNull( $failing->store->find( 'gh', '4001' ) );
	}

	public function test_probe_deliveries_require_authorized_secret_scope_before_recording_verification(): void {
		$body         = '{"zen":"Keep it logically awesome."}';
		$repo_secret  = str_repeat( 'r', 40 );
		$owner_secret = str_repeat( 'o', 40 );
		$materials    = array(
			'repo_profile'  => self::webhook_profile( $repo_secret, 'repository', 'owner-a/repo-one', '4001' ),
			'owner_profile' => self::webhook_profile( $owner_secret, 'owner', 'owner-a' ),
		);
		$managed      = array( self::managed_repo( '4001', 'owner-a/repo-one' ), self::managed_repo( '9999', 'owner-b/unrelated' ) );
		$probe        = static fn ( ?string $repository_id, ?string $repository = null, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry => self::envelope_registry( WebhookEnvelope::probe( $repository_id, $repository ), $policy );

		$this->with_debug_capture(
			'ran-webhook-probe-scope',
			function ( TemporaryDebugCapture $capture ) use ( $body, $repo_secret, $owner_secret, $materials, $managed, $probe ): void {
				$existing_state = array( 'gh:9999' => self::verified_record( null, null, 'wh_0123456789abcdef01234567', 1 ) );

				// 1. Unauthorized probes fail closed with 401 scope_mismatch and leave repository verification unchanged.
				foreach ( array(
					'repo secret targeting unrelated repo with locator' => array( '9999', 'owner-b/unrelated', $repo_secret ),
					'repo secret targeting unrelated repo without locator' => array( '9999', null, $repo_secret ),
					'repo secret with mismatched payload locator' => array( '4001', 'owner-b/unrelated', $repo_secret ),
					'owner secret targeting different owner' => array( '9999', 'owner-b/unrelated', $owner_secret ),
					'owner secret with spoofed payload locator for victim repo id' => array( '9999', 'owner-a/fake', $owner_secret ),
					'owner secret with spoofed payload locator for unmanaged repo id' => array( '8888', 'owner-a/fake', $owner_secret ),
					'owner secret targeting unmanaged repo id without locator' => array( '8888', null, $owner_secret ),
					'owner secret targeting different owner without locator' => array( '9999', null, $owner_secret ),
					'locator only without repository id' => array( null, 'owner-a/repo-one', $owner_secret ),
				) as $label => list( $repository_id, $repository, $secret ) ) {
					$capture->start();
					[ $response, $state ] = $this->send_probe( $probe( $repository_id, $repository ), $body, $secret, $materials, $managed, $existing_state );
					self::assert_scope_mismatch_rejection( $response, $state, $existing_state, $label );
					self::assertNull( $state->store->find( 'gh', '9999' )['last_verified_at'] ?? null, $label );
					self::assertSame( array( self::intake_log_line( 'scope_mismatch' ) ), self::capture_lines( $capture ), $label );
				}

				// 2. Real locked GitHub WebhookNormalizer authorizes owner/repo pings via Core's trusted managed storage and rejects spoofed/unmanaged pings.
				$github_normalizer = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
				$github_registry   = self::registry( static fn ( WebhookRequest $request ): WebhookEnvelope => $github_normalizer->normalize_webhook( $request ), $github_normalizer->get_webhook_policy() );
				foreach ( array(
					'github owner ok'        => array( 4001, 'owner-a/repo-one', $owner_secret, array(), 200, 'owner_profile' ),
					'github owner spoofed'   => array( 9999, 'owner-a/spoofed-name', $owner_secret, $existing_state, 401, null ),
					'github owner unmanaged' => array( 8888, 'owner-a/unmanaged', $owner_secret, array(), 401, null ),
					'github repo ok'         => array( 4001, 'owner-a/repo-one', $repo_secret, array(), 200, 'repo_profile' ),
				) as $label => [ $repo_id, $full_name, $secret, $initial_state, $expected_status, $expected_secret_id ] ) {
					$ping_body = '{"zen":"Keep it logically awesome.","repository":{"id":' . $repo_id . ',"full_name":"' . $full_name . '"}}';
					$state     = self::state_store( $initial_state );
					$headers   = array(
						'X-GitHub-Event'    => 'ping',
						'X-GitHub-Delivery' => 'delivery-ping-' . $repo_id,
					) + self::signed_hub_headers( $ping_body, $secret );
					$response  = $this->processor( $github_registry, materials: $materials, state: $state->store, managed_repositories: $managed )->handle( 'gh', self::webhook_request_callback( $ping_body, $headers ) );
					if ( 200 === $expected_status ) {
						self::assert_verified_write( $response, $state, (string) $repo_id, $expected_secret_id, $label );
					} else {
						self::assert_scope_mismatch_rejection( $response, $state, $initial_state, $label );
						if ( array() !== $initial_state ) {
							self::assertNull( $state->store->find( 'gh', '9999' )['last_verified_at'] ?? null, $label );
						}
					}
				}

				// 3. Managed probes with matching scope authorize.
				foreach ( array(
					'repo secret with matching managed locator' => array( 'owner-a/repo-one', $repo_secret, 'repo_profile' ),
					'repo secret without locator (managed)' => array( null, $repo_secret, 'repo_profile' ),
					'owner secret with matching managed locator' => array( 'owner-a/repo-one', $owner_secret, 'owner_profile' ),
				) as $label => [ $repository, $secret, $expected_secret_id ] ) {
					[ $response, $state ] = $this->send_probe( $probe( '4001', $repository ), $body, $secret, $materials, $managed );
					self::assert_verified_write( $response, $state, '4001', $expected_secret_id, $label );
				}

				// 4-6. Unmanaged locator-less probes, conflicting managed locators, storage failures, and empty managed lookups fail closed.
				$failing_plugins     = $this->plugin_repo_stub( new RuntimeException( 'database offline' ) );
				$conflicting_managed = array( self::managed_repo( '4001', 'owner-a/repo-one', 'plugin' ), self::managed_repo( '4001', 'owner-b/transferred-repo', 'theme' ) );
				foreach ( array(
					'repo secret without locator (unmanaged)' => array( $repo_secret, array(), null, null ),
					'conflicting managed locators'    => array( $owner_secret, $conflicting_managed, null, null ),
					'owner secret on storage failure' => array( $owner_secret, array(), $failing_plugins, null ),
					'repo secret on storage failure'  => array( $repo_secret, array(), $failing_plugins, null ),
					'empty managed repository lookup' => array( $repo_secret, array(), $this->plugin_repo_stub( array() ), $this->theme_repo_stub( array() ) ),
				) as $label => [ $secret, $repos, $plugins_stub, $themes_stub ] ) {
					[ $response, $state ] = $this->send_probe( $probe( '4001' ), $body, $secret, $materials, $repos, array(), $plugins_stub, $themes_stub );
					self::assert_scope_mismatch_rejection( $response, $state, array(), $label );
				}

				// 7. Distinct-case opaque provider locators are preserved verbatim so case-sensitive providers decide equivalence themselves.
				$seen_locators           = array();
				$case_sensitive_policy   = self::scheme_webhook_policy(
					retained_headers: array( 'x-github-event', 'x-github-delivery', 'x-hub-signature-256' ),
					authorize: static function ( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ) use ( &$seen_locators ): bool {
						unset( $repository_authority_id );
						$seen_locators[] = $repository;
						foreach ( $verification->get_profiles() as $profile ) {
							if ( 'owner' === $profile['scope'] && str_starts_with( $repository, $profile['target'] . '/' ) ) {
								return true;
							}
						}

						return false;
					},
					target_matches: static fn ( string $target, string $repository_locator ): bool => $target === $repository_locator
				);
				[ $case_resp, $case_st ] = $this->send_probe(
					$probe( '4001', 'TenantA/OpaqueRepo', $case_sensitive_policy ),
					$body,
					$owner_secret,
					array( 'case_owner' => self::webhook_profile( $owner_secret, 'owner', 'TenantA' ) ),
					array( self::managed_repo( '4001', 'TenantA/OpaqueRepo', 'plugin' ), self::managed_repo( '4001', 'tenanta/OpaqueRepo', 'theme' ) )
				);
				self::assert_scope_mismatch_rejection( $case_resp, $case_st, array(), 'case-sensitive opaque locators' );
				self::assertSame( array( 'TenantA/OpaqueRepo', 'tenanta/OpaqueRepo' ), $seen_locators );

				// 8. Defensive guard: even if a batch authorize_webhook() call returned true while zero individual profiles authorized, refuse with 401.
				$inconsistent_policy   = self::scheme_webhook_policy(
					retained_headers: array( 'x-github-event', 'x-github-delivery', 'x-hub-signature-256' ),
					authorize: static fn ( SignedWebhookVerification $verification ): bool => count( $verification->get_profiles() ) > 1
				);
				[ $def_resp, $def_st ] = $this->send_probe(
					$probe( '9999', 'owner-b/unrelated', $inconsistent_policy ),
					$body,
					$repo_secret,
					array(
						'first_profile'  => self::webhook_profile( $repo_secret, 'repository', 'owner-a/repo-one', '4001' ),
						'second_profile' => self::webhook_profile( $repo_secret, 'owner', 'owner-a' ),
					),
					$managed
				);
				self::assert_scope_mismatch_rejection( $def_resp, $def_st, array(), 'inconsistent batch authorizer' );
			}
		);
	}

	public function test_marking_a_delivery_verified_logs_one_bounded_line(): void {
		$request = self::signed_request( '{"zen":"Keep it logically awesome."}' );
		$probe   = self::envelope_registry( WebhookEnvelope::probe( '4001' ) );
		$managed = array( self::managed_repo( '4001', 'owner/example' ) );

		$this->with_debug_capture(
			'ran-webhook-verified-log',
			function ( TemporaryDebugCapture $capture ) use ( $probe, $managed, $request ): void {
				$this->processor( $probe, state: self::state_store()->store, managed_repositories: $managed )->handle( 'gh', $request );
				$this->processor( $probe, state: self::state_store( array(), false )->store, managed_repositories: $managed )->handle( 'gh', $request );
				$lines = array_values( array_filter( self::capture_lines( $capture ), static fn ( string $line ): bool => str_contains( $line, 'Webhook delivery' ) ) );
				self::assertSame(
					array(
						'[ran-booster] Webhook delivery verified the repository webhook. {"provider":"gh"}',
						'[ran-booster] Webhook delivery verification could not be recorded. {"provider":"gh"}',
					),
					$lines
				);
			}
		);
	}

	public function test_standard_webhooks_processor_keeps_failures_indistinguishable_and_prevents_replay_poisoning(): void {
		self::with_standard_webhooks(
			'processor-standard-webhook-key32',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $raw_key, string $body ): void {
				$webhook_id      = 'msg_processor_01';
				$normalizer_runs = 0;
				$coordinator     = self::stub_deployment_coordinator();
				$processor       = new WebhookProcessor( self::standard_webhook_registry( $policy, $normalizer_runs ), $coordinator, $verifier );

				foreach ( array(
					'wrong signature'   => self::standard_webhook_headers( $webhook_id, self::STANDARD_NOW, $body, 'processor-standard-wrong-key0032' ),
					'expired timestamp' => self::standard_webhook_headers( $webhook_id, self::STANDARD_NOW - 301, $body, $raw_key ),
					'missing signature' => array(
						'webhook-id'        => $webhook_id,
						'webhook-timestamp' => (string) self::STANDARD_NOW,
					),
				) as $label => $headers ) {
					self::assert_webhook_response( $processor->handle( 'gh', self::webhook_request_callback( $body, $headers ) ), 401, 'Webhook authentication failed.', $label );
				}
				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $coordinator->calls );
				self::assertSame( array(), $database->rows );

				$valid_req = self::webhook_request_callback( $body, self::standard_webhook_headers( $webhook_id, self::STANDARD_NOW, $body, $raw_key ) );
				self::assertSame( 202, $processor->handle( 'gh', $valid_req )->get_status() );
				self::assertSame( 1, $normalizer_runs );
				self::assertSame( 1, $coordinator->calls );

				self::assert_webhook_response( $processor->handle( 'gh', $valid_req ), 401, 'Webhook authentication failed.', 'replayed delivery' );
				self::assertSame( 1, $normalizer_runs );
				self::assertSame( 1, $coordinator->calls );

				$unsupported = new WebhookProcessor( self::envelope_registry( WebhookEnvelope::probe(), self::scheme_webhook_policy( 'hmac-sha512', 'webhook-signature', self::STANDARD_WEBHOOK_HEADERS ) ), $coordinator, $verifier );
				self::assert_webhook_response( $unsupported->handle( 'gh', $valid_req ), 401, 'Webhook authentication failed.', 'unsupported scheme' );
			}
		);
	}

	public function test_standard_webhooks_pre_admission_retryable_failures_release_claim_for_retry(): void {
		self::with_standard_webhooks(
			'processor-retry-release-key-0032',
			function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $raw_key, string $body ): void {
				foreach ( array(
					'capacity_exhausted'         => array( 503, DeploymentStorageFailure::capacity_exhausted(), null ),
					'unsupported_database'       => array( 503, DeploymentStorageFailure::unsupported_database(), null ),
					'storage_unavailable'        => array( 500, DeploymentStorageFailure::unavailable(), null ),
					'unexpected_throw'           => array( 500, new RuntimeException( 'transient intake failure' ), null ),
					'scope_storage_unavailable'  => array( 500, null, new RuntimeException( 'database offline' ) ),
					'scope_unsupported_database' => array( 503, null, PackageStorageFailure::unsupported_database() ),
				) as $label => [ $expected_status, $coordinator_failure, $plugin_failure ] ) {
					$database->rows  = array();
					$request         = self::webhook_request_callback( $body, self::standard_webhook_headers( 'msg_retry_' . $label, self::STANDARD_NOW, $body, $raw_key ) );
					$normalizer_runs = 0;
					$registry        = self::standard_webhook_registry( $policy, $normalizer_runs );
					$state           = self::state_store();
					$failing_coord   = self::stub_deployment_coordinator( failure: $coordinator_failure );
					$failing_plugins = null !== $plugin_failure ? $this->plugin_repo_stub( $plugin_failure ) : null;

					self::assertSame( $expected_status, ( new WebhookProcessor( $registry, $failing_coord, $verifier, $state->store, $failing_plugins ) )->handle( 'gh', $request )->get_status(), $label );
					self::assertSame( 0, $state->writes, $label );
					if ( null !== $plugin_failure ) {
						self::assertSame( 0, $failing_coord->calls, $label );
					}
					self::assertSame( array(), $database->rows, $label . ' must release its replay claim.' );

					$recovered_coord = self::stub_deployment_coordinator();
					$recovered       = new WebhookProcessor( $registry, $recovered_coord, $verifier, $state->store, $this->plugin_repo_stub( array() ) );
					self::assertSame( 202, $recovered->handle( 'gh', $request )->get_status(), $label . ' retry must succeed.' );
					self::assertSame( 1, $recovered_coord->calls, $label );
					self::assertCount( 1, $database->rows, $label . ' accepted retry must retain its replay claim.' );
					self::assert_webhook_response( $recovered->handle( 'gh', $request ), 401, 'Webhook authentication failed.', $label . ' post-admission replay' );
				}

				$database->rows        = array();
				$database->fail_writes = true;
				$normalizer_runs       = 0;
				$coordinator           = self::stub_deployment_coordinator();
				$processor             = new WebhookProcessor( self::standard_webhook_registry( $policy, $normalizer_runs ), $coordinator, $verifier );
				self::assertSame( 500, $processor->handle( 'gh', self::webhook_request_callback( $body, self::standard_webhook_headers( 'msg_replay_db_down', self::STANDARD_NOW, $body, $raw_key ) ) )->get_status() );
				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $coordinator->calls );
			}
		);
	}

	public function test_standard_webhooks_uncertain_post_admission_and_non_retryable_outcomes_retain_claim(): void {
		self::with_standard_webhooks(
			'processor-retain-claim-key-00032',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $raw_key, string $body ): void {
				$runs    = 0;
				$default = self::standard_webhook_registry( $policy, $runs );
				foreach ( array(
					'msg_commit_uncertain'  => array( $default, self::stub_deployment_coordinator( failure: DeploymentStorageFailure::transaction_commit_failed() ), 500 ),
					'msg_post_commit_throw' => array( $default, self::stub_deployment_coordinator( failure: new RuntimeException( 'worker wakeup threw' ), committed_before_failure: true ), 500 ),
					'msg_delivery_conflict' => array( $default, self::stub_deployment_coordinator( failure: DeploymentStorageFailure::delivery_conflict() ), 409 ),
					'msg_ignored_event'     => array( self::envelope_registry( WebhookEnvelope::ignored( 'ignored_type' ), $policy ), self::stub_deployment_coordinator(), 202 ),
					'msg_scope_mismatch'    => array( self::registry( static fn ( WebhookRequest $request ): WebhookEnvelope => WebhookEnvelope::events( self::webhook_push_event( 'other/repository', '9999', 'main', str_repeat( 'b', 40 ), (string) $request->get_header( 'webhook-id' ) ) ), $policy ), self::stub_deployment_coordinator(), 401 ),
				) as $webhook_id => [ $registry, $coordinator, $expected_status ] ) {
					$database->rows = array();
					$request        = self::webhook_request_callback( $body, self::standard_webhook_headers( $webhook_id, self::STANDARD_NOW, $body, $raw_key ) );
					$processor      = new WebhookProcessor( $registry, $coordinator, $verifier );

					self::assertSame( $expected_status, $processor->handle( 'gh', $request )->get_status(), $webhook_id );
					self::assertCount( 1, $database->rows, $webhook_id );
					self::assertSame( 401, $processor->handle( 'gh', $request )->get_status(), $webhook_id );
				}
			}
		);
	}

	public function test_standard_webhooks_rejects_concurrent_in_flight_duplicate_while_first_request_holds_claim(): void {
		self::with_standard_webhooks(
			'processor-in-flight-race-key0032',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $raw_key, string $body ): void {
				unset( $database );
				$request = self::webhook_request_callback( $body, self::standard_webhook_headers( 'msg_in_flight_01', self::STANDARD_NOW, $body, $raw_key ) );
				/** @var WebhookResponse|null $concurrent_response */
				$concurrent_response = null;
				/** @var WebhookProcessor|null $processor */
				$processor   = null;
				$coordinator = self::stub_deployment_coordinator();
				$processor   = new WebhookProcessor(
					self::registry(
						static function ( WebhookRequest $webhook_request ) use ( &$processor, &$concurrent_response, $request ): WebhookEnvelope {
							if ( null === $concurrent_response && null !== $processor ) {
								$concurrent_response = $processor->handle( 'gh', $request );
							}

							return WebhookEnvelope::events( self::webhook_push_event( 'owner/repository', '1001', 'main', '', (string) $webhook_request->get_header( 'webhook-id' ) ) );
						},
						$policy
					),
					$coordinator,
					$verifier
				);

				self::assertSame( 202, $processor->handle( 'gh', $request )->get_status() );
				self::assertInstanceOf( WebhookResponse::class, $concurrent_response );
				self::assert_webhook_response( $concurrent_response, 401, 'Webhook authentication failed.' );
				self::assertSame( 1, $coordinator->calls );
			}
		);
	}

	public function test_standard_webhooks_malformed_empty_whitespace_and_duplicate_auth_headers_return_fixed_401(): void {
		self::with_standard_webhooks(
			'processor-malformed-header-key32',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $raw_key, string $body ): void {
				unset( $database );
				$id              = 'msg_malformed_01';
				$ts              = (string) self::STANDARD_NOW;
				$valid_base      = self::standard_webhook_headers( $id, self::STANDARD_NOW, $body, $raw_key );
				$valid_sig       = $valid_base['webhook-signature'];
				$wrong_sig       = 'v1,' . self::standard_webhook_signature( $id, $ts, $body, 'processor-malformed-wrong-key032' );
				$normalizer_runs = 0;
				$coordinator     = self::stub_deployment_coordinator();
				$processor       = new WebhookProcessor( self::standard_webhook_registry( $policy, $normalizer_runs ), $coordinator, $verifier );

				$baseline = $processor->handle( 'gh', self::webhook_request_callback( $body, array_merge( $valid_base, array( 'webhook-signature' => $wrong_sig ) ) ) );
				self::assert_webhook_response( $baseline, 401, 'Webhook authentication failed.' );

				foreach ( array(
					'empty webhook-id'                 => array( 'webhook-id' => '' ),
					'whitespace webhook-id'            => array( 'webhook-id' => " \t " ),
					'empty-array webhook-id'           => array( 'webhook-id' => array() ),
					'duplicate conflicting webhook-id' => array( 'webhook-id' => array( $id, 'msg_other' ) ),
					'alias conflicting webhook-id'     => array( 'WEBHOOK_ID' => 'msg_other' ),
					'alias valid+empty webhook-id'     => array( 'WEBHOOK_ID' => array() ),
					'empty webhook-timestamp'          => array( 'webhook-timestamp' => '' ),
					'whitespace webhook-timestamp'     => array( 'webhook-timestamp' => '   ' ),
					'empty-array webhook-timestamp'    => array( 'webhook-timestamp' => array() ),
					'conflicting webhook-timestamp'    => array( 'webhook-timestamp' => array( $ts, (string) ( self::STANDARD_NOW + 1 ) ) ),
					'alias conflicting timestamp'      => array( 'WEBHOOK_TIMESTAMP' => (string) ( self::STANDARD_NOW + 1 ) ),
					'empty webhook-signature'          => array( 'webhook-signature' => '' ),
					'whitespace webhook-signature'     => array( 'webhook-signature' => '  ' ),
					'empty-array webhook-signature'    => array( 'webhook-signature' => array() ),
					'conflicting webhook-signature'    => array( 'webhook-signature' => array( $valid_sig, $wrong_sig ) ),
					'alias conflicting signature'      => array( 'WEBHOOK_SIGNATURE' => $wrong_sig ),
				) as $label => $overrides ) {
					$response = $processor->handle( 'gh', self::webhook_request_callback( $body, array_merge( $valid_base, $overrides ) ) );
					self::assertSame( $baseline->get_status(), $response->get_status(), $label );
					self::assertSame( $baseline->get_data(), $response->get_data(), $label );
				}

				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $coordinator->calls );
			}
		);
	}

	/**
	 * @param list<string>          $retained_headers
	 * @param array<string, string> $request_headers
	 */
	#[DataProvider( 'auto_retain_signature_header_provider' )]
	public function test_processor_auto_retains_signature_header_when_omitted_from_retained_headers( string $scheme, string $signature_header, array $retained_headers, array $request_headers, string $delivery_id ): void {
		$secret          = 'auto-retain-signature-header-secret-01';
		$policy          = self::scheme_webhook_policy( $scheme, $signature_header, $retained_headers );
		$normalizer_runs = 0;
		$coordinator     = self::stub_deployment_coordinator();
		$registry        = self::registry(
			static function () use ( &$normalizer_runs, $delivery_id ): WebhookEnvelope {
				++$normalizer_runs;

				return WebhookEnvelope::events( self::webhook_push_event( 'owner/repository', '1001', 'main', '', $delivery_id ) );
			},
			$policy
		);

		self::assertSame( 202, self::repo_processor( $registry, $secret, $coordinator )->handle( 'gh', self::webhook_request_callback( '{"ref":"refs/heads/main"}', $request_headers ) )->get_status() );
		self::assertSame( 1, $normalizer_runs );
		self::assertSame( 1, $coordinator->calls );
	}

	/** @return iterable<string, array{string, string, list<string>, array<string, string>, string}> */
	public static function auto_retain_signature_header_provider(): iterable {
		$secret = 'auto-retain-signature-header-secret-01';
		$body   = '{"ref":"refs/heads/main"}';
		$hub    = self::signed_hub_headers( $body, $secret );

		yield 'hub-hmac omitted lowercase' => array(
			WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
			'x-hub-signature-256',
			array( 'x-github-event', 'x-github-delivery' ),
			array(
				'X-GitHub-Event'    => 'push',
				'X-GitHub-Delivery' => 'delivery-hub-omitted',
			) + $hub,
			'delivery-hub-omitted',
		);
		yield 'hub-hmac mixed case already kept' => array( WebhookVerificationSchemePolicy::HUB_HMAC_SHA256, 'X-Hub-Signature-256', array( 'x-github-event', 'x-hub-signature-256' ), array( 'X-GitHub-Event' => 'push' ) + $hub, 'delivery-hub-kept' );
		yield 'raw-hmac omitted mixed case' => array(
			WebhookVerificationSchemePolicy::RAW_HMAC_SHA256,
			'X-Forgejo-Signature',
			array( 'x-forgejo-event' ),
			array(
				'X-Forgejo-Event'     => 'push',
				'X-Forgejo-Signature' => hash_hmac( 'sha256', $body, $secret ),
			),
			'delivery-raw-omitted',
		);
		yield 'shared-token omitted mixed case' => array(
			WebhookVerificationSchemePolicy::SHARED_TOKEN,
			'X-Gitlab-Token',
			array( 'x-gitlab-event' ),
			array(
				'X-Gitlab-Event' => 'Push Hook',
				'X-Gitlab-Token' => $secret,
			),
			'delivery-token-omitted',
		);
	}

	public function test_processor_rejects_sensitive_signature_header_even_when_auto_retained(): void {
		$secret      = 'sensitive-signature-header-secret-0001';
		$policy      = self::scheme_webhook_policy( WebhookVerificationSchemePolicy::SHARED_TOKEN, 'Authorization', array( 'x-gitlab-event' ) );
		$coordinator = self::stub_deployment_coordinator();
		$processor   = self::repo_processor( self::envelope_registry( WebhookEnvelope::probe(), $policy ), $secret, $coordinator );

		self::assertSame(
			400,
			$processor->handle(
				'gh',
				self::webhook_request_callback(
					'{}',
					array(
						'X-Gitlab-Event' => 'Push Hook',
						'Authorization'  => $secret,
					)
				)
			)->get_status()
		);
		self::assertSame( 0, $coordinator->calls );
	}

	#[DataProvider( 'scheme_scope_and_fail_closed_provider' )]
	public function test_processor_enforces_scope_and_fail_closed_checks_for_raw_hmac_and_shared_token( string $scheme, string $header, string $valid_value, string $wrong_value, string $malformed_value ): void {
		$secret          = 'processor-new-schemes-webhook-secret-1';
		$body            = '{"object_kind":"push"}';
		$policy          = self::scheme_webhook_policy( $scheme, $header, array( 'x-event' ) );
		$normalizer_runs = 0;
		$coordinator     = self::stub_deployment_coordinator();
		$registry        = self::registry(
			static function () use ( &$normalizer_runs ): WebhookEnvelope {
				++$normalizer_runs;

				return WebhookEnvelope::events( self::webhook_push_event( 'owner/other-repo', '9999', 'main', str_repeat( 'b', 40 ), 'delivery-scope-check' ) );
			},
			$policy
		);
		$processor       = self::repo_processor( $registry, $secret, $coordinator );

		foreach ( array(
			'wrong'     => $wrong_value,
			'malformed' => $malformed_value,
		) as $variant => $bad_value ) {
			self::assert_webhook_response( $processor->handle( 'gh', self::webhook_request_callback( $body, array( $header => $bad_value ) ) ), 401, 'Webhook authentication failed.', $variant );
		}
		self::assertSame( 0, $normalizer_runs );
		self::assertSame( 400, $processor->handle( 'gh', self::webhook_request_callback( $body, array( $header => '' ) ) )->get_status() );
		self::assertSame( 0, $normalizer_runs );
		self::assert_webhook_response( $processor->handle( 'gh', self::webhook_request_callback( $body, array( $header => $valid_value ) ) ), 401, 'Webhook authentication failed.', 'scope' );
		self::assertSame( 1, $normalizer_runs );
		self::assertSame( 0, $coordinator->calls );
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function scheme_scope_and_fail_closed_provider(): iterable {
		$secret = 'processor-new-schemes-webhook-secret-1';
		$body   = '{"object_kind":"push"}';
		$digest = hash_hmac( 'sha256', $body, $secret );

		yield 'raw-hmac' => array( WebhookVerificationSchemePolicy::RAW_HMAC_SHA256, 'x-forgejo-signature', $digest, str_repeat( '0', 64 ), 'sha256=' . $digest );
		yield 'shared-token' => array( WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', $secret, str_repeat( 'z', strlen( $secret ) ), 'too-short-token' );
	}

	public function test_processor_enforces_shared_token_256_byte_header_boundary(): void {
		$body            = '{"object_kind":"push"}';
		$max_token       = str_repeat( 't', 256 );
		$token_policy    = self::scheme_webhook_policy( WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-event' ) );
		$token_coord     = self::stub_deployment_coordinator();
		$token_registry  = self::envelope_registry( WebhookEnvelope::events( self::webhook_push_event( 'owner/repository', '1001', 'main', str_repeat( 'c', 40 ), 'delivery-token-cap' ) ), $token_policy );
		$token_processor = self::repo_processor( $token_registry, $max_token, $token_coord );

		self::assertSame( 202, $token_processor->handle( 'gh', self::webhook_request_callback( $body, array( 'X-Gitlab-Token' => $max_token ) ) )->get_status() );
		self::assertSame( 1, $token_coord->calls );
		self::assertSame( 400, $token_processor->handle( 'gh', self::webhook_request_callback( $body, array( 'X-Gitlab-Token' => $max_token . 'x' ) ) )->get_status() );
		self::assertSame( 1, $token_coord->calls );
	}

	public function test_push_authorizes_against_managed_locators_for_id_matched_packages(): void {
		$body             = '{"ref":"refs/heads/main"}';
		$owner_a_secret   = str_repeat( 'a', 40 );
		$new_owner_secret = str_repeat( 'n', 40 );
		$materials        = array(
			'owner_a_profile'   => self::webhook_profile( $owner_a_secret, 'owner', 'owner-a' ),
			'new_owner_profile' => self::webhook_profile( $new_owner_secret, 'owner', 'new-owner' ),
		);
		$managed          = array( self::managed_repo( '9999', 'owner-b/victim-repo' ), self::managed_repo( '123', 'owner-a/old-name' ), self::managed_repo( '456', 'old-owner/repo' ) );

		$this->with_debug_capture(
			'ran-webhook-push-scope',
			function ( TemporaryDebugCapture $capture ) use ( $body, $owner_a_secret, $new_owner_secret, $materials, $managed ): void {
				$spoof_event    = self::webhook_push_event( 'owner-a/anything', '9999', 'main', str_repeat( '1', 40 ), 'delivery-spoof' );
				$renamed_event  = self::webhook_push_event( 'owner-a/new-name', '123', 'main', str_repeat( '2', 40 ), 'delivery-renamed' );
				$transfer_event = self::webhook_push_event( 'new-owner/repo', '456', 'main', str_repeat( '3', 40 ), 'delivery-transfer' );
				$renamed_reg    = self::envelope_registry( WebhookEnvelope::events( $renamed_event ) );

				foreach ( array(
					'spoofed repo id'      => array( array( $spoof_event ), $owner_a_secret, '9999', true ),
					'cross-owner transfer' => array( array( $transfer_event ), $new_owner_secret, '456', true ),
					'mixed multi-event'    => array( array( $renamed_event, $spoof_event ), $owner_a_secret, '123', false ),
				) as $label => [ $events, $secret, $checked_id, $assert_capture ] ) {
					$coordinator = self::stub_deployment_coordinator();
					$state       = self::state_store();
					$capture->start();
					$resp = $this->processor( self::envelope_registry( WebhookEnvelope::events( ...$events ) ), $coordinator, $materials, $state->store, $managed )->handle( 'gh', self::signed_request( $body, $secret ) );
					self::assert_scope_mismatch_rejection( $resp, $state, array(), $label );
					self::assertSame( 0, $coordinator->calls, $label );
					self::assertNull( $state->store->find( 'gh', $checked_id ), $label );
					if ( $assert_capture ) {
						self::assertSame( array( self::intake_log_line( 'scope_mismatch' ) ), self::capture_lines( $capture ), $label );
					}
				}

				$renamed_coord = self::stub_deployment_coordinator();
				$renamed_state = self::state_store();
				self::assert_verified_write( $this->processor( $renamed_reg, $renamed_coord, $materials, $renamed_state->store, $managed )->handle( 'gh', self::signed_request( $body, $owner_a_secret ) ), $renamed_state, '123', 'owner_a_profile', 'renamed push', 202 );
				self::assertSame( 1, $renamed_coord->calls );
				self::assertCount( 1, $renamed_coord->events );
				self::assertSame( '123', $renamed_coord->events[0]->provider_repository_id );

				foreach ( array(
					'plugin storage failure'     => array( $this->plugin_repo_stub( new RuntimeException( 'database offline' ) ), null, 500, 'Webhook processing failed.', 'storage_failure' ),
					'theme database unsupported' => array( null, $this->theme_repo_stub( PackageStorageFailure::unsupported_database() ), 503, 'Webhook processing is temporarily unavailable.', 'database_unsupported' ),
				) as $label => [ $plugins_stub, $themes_stub, $expected_status, $expected_message, $expected_reason ] ) {
					$coordinator = self::stub_deployment_coordinator();
					$state       = self::state_store();
					$capture->start();
					$resp = $this->processor( $renamed_reg, $coordinator, $materials, $state->store, array(), $plugins_stub, $themes_stub )->handle( 'gh', self::signed_request( $body, $owner_a_secret ) );
					self::assert_webhook_response( $resp, $expected_status, $expected_message, $label );
					self::assertSame( 0, $coordinator->calls, $label );
					self::assertSame( 0, $state->writes, $label );
					self::assertSame( array( self::intake_log_line( $expected_reason ) ), self::capture_lines( $capture ), $label );
				}
			}
		);
	}

	public function test_rejected_webhook_intake_records_bounded_throttled_reason_without_leaking_request_data(): void {
		$applied   = WebhookStateStore::WRITE_APPLIED;
		$unchanged = WebhookStateStore::WRITE_UNCHANGED;
		$failed    = WebhookStateStore::WRITE_FAILED;
		$t0        = '2026-09-03T10:00:00Z';

		// 1. Every closed WebhookRejected::REASONS code is accepted with UTC timestamp and zero extra fields.
		$all_reasons = self::state_store();
		foreach ( WebhookRejected::REASONS as $index => $reason ) {
			$timestamp = gmdate( 'Y-m-d\TH:i:s\Z', 1788429600 + ( $index * WebhookStateStore::REJECTION_THROTTLE_SECONDS ) );
			self::assertSame( $applied, $all_reasons->store->record_rejected( 'gh', $reason, $timestamp ), $reason );
			self::assertSame(
				array(
					'schema_version' => WebhookStateStore::SCHEMA_VERSION,
					'reason'         => $reason,
					'rejected_at'    => $timestamp,
				),
				$all_reasons->store->find_rejection( 'gh' ),
				$reason
			);
		}
		self::assertSame( array( 'gh' ), array_keys( $all_reasons->store->all_rejections() ) );
		self::assertSame( array(), $all_reasons->store->all() );

		// 2. Arbitrary/unknown reasons, invalid dates, and invalid provider codes are refused with zero writes.
		$reject_invalid = self::state_store();
		foreach ( array(
			'unknown reason'   => array( 'gh', 'arbitrary_reason', $t0 ),
			'secret canary'    => array( 'gh', 'ghp_secretcanary1234567890', $t0 ),
			'invalid calendar' => array( 'gh', 'signature_missing', '2026-02-31T10:00:00Z' ),
			'invalid format'   => array( 'gh', 'signature_missing', 'not-a-timestamp' ),
			'invalid provider' => array( '@bad', 'signature_missing', $t0 ),
		) as $label => [ $provider_code, $reason, $timestamp ] ) {
			self::assertSame( $failed, $reject_invalid->store->record_rejected( $provider_code, $reason, $timestamp ), $label );
		}
		self::assertSame( 0, $reject_invalid->writes );
		self::assertSame( array(), $reject_invalid->store->all_rejections() );

		// 3. Per-provider 60-second write-rate throttle bounds writes to 1 within the window and preserves repo rows.
		$throttled = self::state_store();
		$store     = $throttled->store;
		self::assertSame( $applied, $store->record_verified( 'gh', '4001', '2026-09-03T09:50:00Z', 'owner_hook' ) );
		self::assertSame( $applied, $store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00.000001Z' ) );
		self::assertSame( 2, $throttled->writes );
		foreach ( array(
			'same microsecond'   => array( 'signature_mismatch', '2026-09-03T10:00:00.000001Z' ),
			'59.999999s elapsed' => array( 'signature_malformed', '2026-09-03T10:01:00.000000Z' ),
			'earlier timestamp'  => array( 'scope_mismatch', '2026-09-03T09:59:00Z' ),
		) as $label => [ $reason, $timestamp ] ) {
			self::assertSame( $unchanged, $store->record_rejected( 'gh', $reason, $timestamp ), $label );
		}
		self::assertSame( 2, $throttled->writes );
		self::assertSame( 'signature_missing', $store->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( $applied, $store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:10Z' ) );
		self::assertSame( 3, $throttled->writes );
		self::assertSame( $applied, $store->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:01:00.000001Z' ) );
		self::assertSame( 4, $throttled->writes );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'bb' )['reason'] ?? null );
		self::assertSame( 'owner_hook', $store->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );
		self::assertSame( $applied, $store->delete( 'gh', '4001' ) );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'gh' )['reason'] ?? null );

		// A newer verified delivery clears that provider's rejection slot without clearing other providers or newer rejections.
		self::assertSame( $applied, $store->record_verified( 'gh', '4001', '2026-09-03T10:02:00Z', 'owner_hook' ) );
		self::assertNull( $store->find_rejection( 'gh' ) );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'bb' )['reason'] ?? null );
		self::assertSame( $applied, $store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:05:00Z' ) );
		self::assertSame( $unchanged, $store->record_verified( 'gh', '4001', '2026-09-03T10:02:00Z', 'owner_hook' ) );
		self::assertSame( 'signature_missing', $store->find_rejection( 'gh' )['reason'] ?? null );

		// 3b. Shared within_window() helper enforces exact microsecond/second boundaries and fails closed on invalid inputs.
		self::assertSame( 60, WebhookStateStore::PUSH_COOLDOWN_SECONDS );
		foreach ( array(
			'exact start'         => array( true, $t0, $t0, 60 ),
			'59s elapsed'         => array( true, $t0, '2026-09-03T10:00:59Z', 60 ),
			'60s boundary'        => array( false, $t0, '2026-09-03T10:01:00Z', 60 ),
			'59.999999s micro'    => array( true, '2026-09-03T10:00:00.000001Z', '2026-09-03T10:01:00.000000Z', 60 ),
			'60.000000s micro'    => array( false, '2026-09-03T10:00:00.000001Z', '2026-09-03T10:01:00.000001Z', 60 ),
			'reverse clock'       => array( true, $t0, '2026-09-03T09:59:00Z', 60 ),
			'zero window'         => array( false, $t0, $t0, 0 ),
			'invalid start stamp' => array( false, 'not-a-timestamp', '2026-09-03T10:00:10Z', 60 ),
		) as $label => [ $expected, $start, $end, $seconds ] ) {
			self::assertSame( $expected, WebhookStateStore::within_window( $start, $end, $seconds ), $label );
		}

		// 3c. MAX_REJECTION_RECORDS (32) cap, single-attempt CAS conflict loser, and >1000 repo-row fail-closed refusal.
		$capped = self::state_store();
		for ( $i = 1; $i <= 32; ++$i ) {
			self::assertSame( $applied, $capped->store->record_rejected( 'p' . $i, 'signature_missing', $t0 ), 'slot ' . $i );
		}
		self::assertSame( 32, $capped->writes );
		self::assertSame( $failed, $capped->store->record_rejected( 'p33', 'signature_missing', $t0 ) );
		self::assertSame( 32, $capped->writes );
		self::assertCount( 32, $capped->store->all_rejections() );

		$conflict = self::state_store( array(), false );
		self::assertSame( $failed, $conflict->store->record_rejected( 'gh', 'signature_missing', $t0 ) );
		self::assertSame( 1, $conflict->writes );

		$oversized_repos = array();
		for ( $i = 1; $i <= 1001; ++$i ) {
			$oversized_repos[ 'gh:' . $i ] = self::verified_record( '2026-09-03T09:00:00Z', 'owner_hook' );
		}
		$oversized = self::state_store( $oversized_repos );
		self::assertSame( $failed, $oversized->store->record_rejected( 'gh', 'signature_missing', $t0 ) );
		self::assertSame( 0, $oversized->writes );
		self::assertCount( 1001, $oversized->records );

		// 4. End-to-end WebhookProcessor 401 flood is throttled to 1 write and leaks zero payload/header/signature/secret/IP data.
		$secret_canary    = 'super-secret-signing-key-canary-' . str_repeat( 's', 16 );
		$payload_canary   = '{"secret_payload":"payload-canary-987654","ip":"203.0.113.42"}';
		$signature_canary = 'sha256=' . str_repeat( 'a', 64 );
		$intake           = self::state_store();
		$processor        = $this->processor(
			self::envelope_registry( WebhookEnvelope::probe( '4001', 'owner/repo' ) ),
			materials: array( 'repo_secret' => self::webhook_profile( $secret_canary, 'repository', 'owner/repo', '4001' ) ),
			state: $intake->store
		);

		self::assertSame(
			401,
			$processor->handle(
				'gh',
				self::webhook_request_callback(
					$payload_canary,
					array(
						'X-Forwarded-For' => '203.0.113.42',
						'X-Custom-Header' => 'header-canary-value',
					)
				)
			)->get_status()
		);
		self::assertSame( 1, $intake->writes );
		self::assertSame( 'signature_missing', $intake->store->find_rejection( 'gh' )['reason'] ?? null );

		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			self::assertSame( 401, $processor->handle( 'gh', self::webhook_request_callback( $payload_canary, array( 'X-Hub-Signature-256' => 0 === $attempt % 2 ? $signature_canary : 'malformed-signature-canary' ) ) )->get_status(), 'burst ' . $attempt );
		}
		self::assertSame( 1, $intake->writes );
		self::assertSame( 404, $processor->handle( 'unknown-provider', self::webhook_request_callback( $payload_canary, array() ) )->get_status() );
		self::assertSame( 1, $intake->writes );
		self::assertNull( $intake->store->find_rejection( 'unknown-provider' ) );

		$persisted_text = self::flatten_persisted_strings( $intake->records );
		foreach ( array( $secret_canary, $payload_canary, 'payload-canary-987654', '203.0.113.42', 'header-canary-value', $signature_canary, 'malformed-signature-canary', 'X-Hub-Signature-256' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $persisted_text, $canary );
		}
	}

	/**
	 * @param 'accepted'|'duplicate'                                     $status
	 * @param 'scheduled'|'already_scheduled'|'unavailable'|'not_required' $runner_status
	 * @return array{status: 'accepted'|'duplicate', correlation_id: string, accepted_targets: int, runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'}
	 */
	public static function admission_result( string $status, string $correlation_id, int $accepted_targets, string $runner_status ): array {
		return array(
			'status'           => $status,
			'correlation_id'   => $correlation_id,
			'accepted_targets' => $accepted_targets,
			'runner_status'    => $runner_status,
		);
	}

	/** @return array{schema_version: int, last_verified_at: string|null, last_verified_secret_id: string|null, created_secret_id: string|null, created_secret_revision: int|null} */
	private static function verified_record( ?string $last_verified_at = null, ?string $last_verified_secret_id = null, ?string $created_secret_id = null, ?int $created_secret_revision = null ): array {
		return array(
			'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
			'last_verified_at'        => $last_verified_at,
			'last_verified_secret_id' => $last_verified_secret_id,
			'created_secret_id'       => $created_secret_id,
			'created_secret_revision' => $created_secret_revision,
		);
	}

	/**
	 * @param 'plugin'|'theme' $type
	 * @return array{repository_id: string, repository: string, type: 'plugin'|'theme'}
	 */
	private static function managed_repo( string $repository_id, string $repository, string $type = 'plugin' ): array {
		return array(
			'repository_id' => $repository_id,
			'repository'    => $repository,
			'type'          => $type,
		);
	}

	/** @param callable(WebhookRequest): WebhookEnvelope $normalizer */
	private static function registry( callable $normalizer, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry {
		return self::webhook_provider_registry( $normalizer, $policy ?? new GitHubWebhookPolicy() );
	}

	private static function envelope_registry( WebhookEnvelope $envelope, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry {
		return self::webhook_provider_registry( $envelope, $policy ?? new GitHubWebhookPolicy() );
	}

	/** @return SecretsFile&object{calls: int, last_intake: ?bool} */
	private static function default_secrets(): SecretsFile {
		return self::stub_secrets_file( array( 'test-profile' => self::webhook_profile( self::WEBHOOK_SECRET ) ) );
	}

	/** @return Closure(): array{body: string, headers: array<string, string|list<string>>} */
	private static function signed_request( string $body, #[SensitiveParameter] string $secret = self::WEBHOOK_SECRET ): Closure {
		return self::webhook_request_callback( $body, self::signed_hub_headers( $body, $secret ) );
	}

	private static function repo_processor( ProviderRegistry $registry, #[SensitiveParameter] string $secret, ?DeploymentCoordinator $coordinator = null ): WebhookProcessor {
		return new WebhookProcessor( $registry, $coordinator ?? self::stub_deployment_coordinator(), new SignedWebhookVerifier( self::stub_secrets_file( array( 'repo-profile' => self::webhook_profile( $secret, 'repository', 'owner/repository', '1001' ) ) ) ) );
	}

	private static function intake_log_line( string $reason ): string {
		return '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"' . $reason . '"}';
	}

	/** @return list<string> */
	private static function capture_lines( TemporaryDebugCapture $capture ): array {
		return array_column( $capture->snapshot()['entries'], 'line' );
	}

	/** @param object{store: WebhookStateStore, records: array<string, array<string, mixed>>, writes: int} $state */
	private static function assert_verified_write( WebhookResponse $response, object $state, string $repository_id, ?string $expected_secret_id, string $label = '', int $expected_status = 200 ): void {
		self::assertSame( $expected_status, $response->get_status(), $label );
		self::assertSame( 1, $state->writes, $label );
		self::assertSame( $expected_secret_id, $state->store->find( 'gh', $repository_id )['last_verified_secret_id'] ?? null, $label );
	}

	/** @param array<string, mixed>|null $row */
	private static function assert_verified_row( ?array $row, ?string $expected_secret_id, ?string $expected_created_id, ?int $expected_created_revision, string $label = '' ): void {
		self::assertIsArray( $row, $label );
		self::assertIsString( $row['last_verified_at'] ?? null, $label );
		self::assertSame( self::verified_record( $row['last_verified_at'], $expected_secret_id, $expected_created_id, $expected_created_revision ), $row, $label );
	}

	/**
	 * @param object{store: WebhookStateStore, records: array<string, array<string, mixed>>, writes: int} $state
	 * @param array<string, array<string, mixed>>                                                         $expected_all
	 */
	private static function assert_scope_mismatch_rejection( WebhookResponse $response, object $state, array $expected_all = array(), string $label = '' ): void {
		self::assert_webhook_response( $response, 401, 'Webhook authentication failed.', $label );
		self::assertSame( $expected_all, $state->store->all(), $label );
		self::assertSame( 'scope_mismatch', $state->store->find_rejection( 'gh' )['reason'] ?? null, $label );
		self::assertSame( 1, $state->writes, $label );
	}

	/** @param array<array-key, mixed> $data */
	private static function flatten_persisted_strings( array $data ): string {
		$parts = array();
		foreach ( $data as $key => $value ) {
			$parts[] = (string) $key;
			if ( is_array( $value ) ) {
				$parts[] = self::flatten_persisted_strings( $value );
			} elseif ( is_scalar( $value ) ) {
				$parts[] = (string) $value;
			}
		}

		return implode( "\n", $parts );
	}

	/** @param callable(TemporaryDebugCapture, Closure(): void, ?string): void $callback */
	private function with_debug_capture( string $prefix, callable $callback, bool $isolate_error_log = false, bool $restore_process_state = true ): void {
		$directory    = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		$previous_ini = array();
		$php_log      = null;
		self::make_directory( $directory );
		try {
			$now           = time();
			$advance_clock = static function () use ( &$now ): void {
				$now += 5;
			};
			$capture       = new TemporaryDebugCapture(
				$directory . '/secrets.json',
				static function () use ( &$now ): int {
					$now += 5;

					return $now;
				}
			);
			$capture->start();
			if ( $isolate_error_log ) {
				$php_log      = $directory . '/php.log';
				$previous_ini = self::set_ini_values( array( 'error_log' => $php_log ) );
			}
			BoosterLogger::configure_capture( $capture );
			$callback( $capture, $advance_clock, $php_log );
		} finally {
			if ( $restore_process_state ) {
				BoosterLogger::configure_capture( null );
				if ( array() !== $previous_ini ) {
					self::set_ini_values( $previous_ini );
				}
			}
			self::remove_directory_tree( $directory );
		}
	}

	/**
	 * @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>|null    $materials
	 * @param list<array{provider?: string, repository_id: string, repository: string, type?: 'plugin'|'theme'}> $managed_repositories
	 */
	private function processor( ProviderRegistry $registry, ?DeploymentCoordinator $coordinator = null, ?array $materials = null, ?WebhookStateStore $state = null, array $managed_repositories = array(), ?PluginRepository $plugins = null, ?ThemeRepository $themes = null ): WebhookProcessor {
		if ( array() !== $managed_repositories ) {
			$plugin_packages = array();
			$theme_packages  = array();
			foreach ( $managed_repositories as $index => $entry ) {
				$provider = $entry['provider'] ?? 'gh';
				$package  = $this->createStub( Package::class );
				$package->method( 'get_provider_code' )->willReturn( $provider );
				$package->method( 'get_provider_repository_id' )->willReturn( $entry['repository_id'] );
				$package->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $entry['repository'], $entry['repository_id'], 'main', false, null ) );
				if ( 'theme' === ( $entry['type'] ?? 'plugin' ) ) {
					$theme_packages[ 'theme-' . $index ] = $package;
				} else {
					$plugin_packages[ 'plugin-' . $index . '/plugin.php' ] = $package;
				}
			}
			$plugins ??= $this->plugin_repo_stub( $plugin_packages );
			$themes  ??= $this->theme_repo_stub( $theme_packages );
		}

		$secrets = null !== $materials ? self::stub_secrets_file( $materials ) : self::default_secrets();

		return new WebhookProcessor( $registry, $coordinator ?? self::stub_deployment_coordinator(), new SignedWebhookVerifier( $secrets ), $state, $plugins, $themes );
	}

	/** @param array<string, Package>|Throwable $result */
	private function plugin_repo_stub( array|Throwable $result ): PluginRepository {
		$stub   = $this->createStub( PluginRepository::class );
		$method = $stub->method( 'all_deployment_plugins' );
		$result instanceof Throwable ? $method->willThrowException( $result ) : $method->willReturn( $result );

		return $stub;
	}

	/** @param array<string, Package>|Throwable $result */
	private function theme_repo_stub( array|Throwable $result ): ThemeRepository {
		$stub   = $this->createStub( ThemeRepository::class );
		$method = $stub->method( 'all_deployment_themes' );
		$result instanceof Throwable ? $method->willThrowException( $result ) : $method->willReturn( $result );

		return $stub;
	}

	/**
	 * @param array<string, array<string, mixed>> $initial
	 * @return object{store: WebhookStateStore, records: array<string, array<string, mixed>>, writes: int}
	 */
	private static function state_store( array $initial = array(), bool $succeed = true ): object {
		return new class( $initial, $succeed ) {
			public WebhookStateStore $store;
			/** @var array<string, array<string, mixed>> */
			public array $records;
			public int $writes = 0;
			private bool $exists;

			/** @param array<string, array<string, mixed>> $initial */
			public function __construct( array $initial, bool $succeed ) {
				$this->exists  = array() !== $initial;
				$this->records = $initial;
				$this->store   = new WebhookStateStore(
					function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( $succeed ): bool {
						unset( $option, $expected, $was_present );
						++$this->writes;
						if ( ! $succeed || ! is_array( $replacement ) ) {
							return false;
						}
						$this->exists = true;
						/** @var array<string, array<string, mixed>> $replacement */
						$this->records = $replacement;

						return true;
					},
					fn (): array => array(
						'exists' => $this->exists,
						'value'  => $this->records,
					)
				);
			}
		};
	}

	/**
	 * @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>          $materials
	 * @param list<array{provider?: string, repository_id: string, repository: string, type?: 'plugin'|'theme'}> $managed
	 * @param array<string, array<string, mixed>>                                                                $initial
	 * @return array{WebhookResponse, object{store: WebhookStateStore, records: array<string, array<string, mixed>>, writes: int}}
	 */
	private function send_probe( ProviderRegistry $registry, string $body, #[SensitiveParameter] string $secret, array $materials, array $managed, array $initial = array(), ?PluginRepository $plugins = null, ?ThemeRepository $themes = null ): array {
		$state = self::state_store( $initial );

		return array( $this->processor( $registry, materials: $materials, state: $state->store, managed_repositories: $managed, plugins: $plugins, themes: $themes )->handle( 'gh', self::signed_request( $body, $secret ) ), $state );
	}

	/** @param list<array{provider?: string, repository_id: string, repository: string}> $managed */
	private function event_processor( ?DeploymentCoordinator $coordinator = null, ?WebhookStateStore $state = null, array $managed = array() ): WebhookProcessor {
		return $this->processor( self::envelope_registry( WebhookEnvelope::events( self::webhook_push_event() ) ), $coordinator, null, $state, $managed );
	}

	/** @param callable(OptionsLeaseDatabase, ProviderWebhookPolicy, SignedWebhookVerifier, string, string): void $callback */
	private static function with_standard_webhooks( #[SensitiveParameter] string $raw_secret, callable $callback ): void {
		$had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$database      = new OptionsLeaseDatabase();
		self::set_global_wpdb( $database );
		try {
			$secrets = self::stub_secrets_file( array( 'repo-profile' => self::webhook_profile( self::standard_webhook_secret( $raw_secret ), 'repository', 'owner/repository', '1001' ) ) );
			$callback( $database, self::standard_webhook_policy( 'gh' ), new SignedWebhookVerifier( $secrets, static fn (): int => self::STANDARD_NOW ), $raw_secret, '{"object_kind":"push"}' );
		} finally {
			if ( $had_wpdb ) {
				self::set_global_wpdb( $previous_wpdb );
			} elseif ( array_key_exists( 'wpdb', $GLOBALS ) ) {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	private static function standard_webhook_registry( ProviderWebhookPolicy $policy, int &$normalizer_runs ): ProviderRegistry {
		return self::registry(
			static function ( WebhookRequest $request ) use ( &$normalizer_runs ): WebhookEnvelope {
				++$normalizer_runs;

				return WebhookEnvelope::events( self::webhook_push_event( 'owner/repository', '1001', 'main', '', (string) $request->get_header( 'webhook-id' ) ) );
			},
			$policy
		);
	}

	private static function make_directory( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test capture fixture.
		self::assertTrue( mkdir( $path, 0700 ) );
	}

	private static function rename_path( string $from, string $to ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Isolated storage-race fixture path rename.
		self::assertTrue( rename( $from, $to ) );
	}

	private static function chmod_path( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Toggle permission on isolated test fixture file.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private static function read_file_contents( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the isolated direct PHP log fixture.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );

		return $contents;
	}

	private static function emit_native_log( string $message ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Positive control for the isolated direct PHP log.
		error_log( $message );
	}

	/**
	 * @param array<string, string|false> $values
	 * @return array<string, string|false>
	 */
	private static function set_ini_values( array $values ): array {
		$previous = array();
		foreach ( $values as $key => $value ) {
			$previous[ $key ] = ini_get( $key );
			if ( is_string( $value ) ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Isolated diagnostic setting owned and restored by this test.
				self::assertNotFalse( ini_set( $key, $value ) );
			}
		}

		return $previous;
	}

	private static function install_error_handler( callable $handler ): mixed {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Observe native warnings and verify handler restoration in the isolated subprocess.
		return set_error_handler( $handler, E_WARNING | E_NOTICE );
	}

	private static function remove_directory_tree( string $path ): void {
		if ( '' === $path || ! ( is_link( $path ) || file_exists( $path ) ) ) {
			return;
		}
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated test fixture file.
			self::assertTrue( unlink( $path ) );

			return;
		}
		self::chmod_path( $path, 0700 );
		$entries = scandir( $path );
		self::assertIsArray( $entries );
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			self::remove_directory_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove empty isolated test fixture directory.
		self::assertTrue( rmdir( $path ) );
	}
}
