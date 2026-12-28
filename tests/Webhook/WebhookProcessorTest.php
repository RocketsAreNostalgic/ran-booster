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
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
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
use Throwable;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies inbound webhook intake, authentication, passive verification, replay protection, and log/warning isolation. */
final class WebhookProcessorTest extends TestCase {

	public const WEBHOOK_SECRET = 'processor-test-webhook-secret-0001';

	private const STANDARD_NOW = 1700000000;

	public function test_unknown_and_unsupported_providers_fail_closed(): void {
		$request_calls = 0;
		$request       = static function () use ( &$request_calls ): array {
			++$request_calls;

			return array(
				'body'    => '{}',
				'headers' => array(),
			);
		};

		self::assertSame( 404, $this->processor( new ProviderRegistry() )->handle( 'bb', $request )->get_status() );

		$metadata_only = new class() implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}
		};

		self::assertSame( 404, $this->processor( new ProviderRegistry( array( $metadata_only ) ) )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, $request_calls );
	}

	#[DataProvider( 'callback_failure_provider' )]
	public function test_callback_failure_reports_current_availability( Throwable $failure, int $expected ): void {
		$secrets     = self::secrets_file();
		$coordinator = self::coordinator();
		$processor   = new WebhookProcessor( self::envelope_registry( WebhookEnvelope::probe() ), $coordinator, new SignedWebhookVerifier( $secrets ) );
		$response    = $processor->handle(
			'gh',
			static function () use ( $failure ): array {
				throw $failure;
			}
		);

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
			materials: array( $profile => self::profile( self::WEBHOOK_SECRET, 'owner', 'synthetic-target' ) )
		);

		$this->with_debug_capture(
			'ran-webhook-rejection',
			static function ( TemporaryDebugCapture $capture, Closure $advance_clock ) use ( $processor, $body, &$failure, $expected, $message ): void {
				self::assertTrue( BoosterLogger::log( 'capture control' ) );
				$messages = array(
					'alpha'  => 'synthetic-failure-alpha',
					'canary' => 'synthetic-failure-beta ' . self::WEBHOOK_SECRET . ' ' . hash( 'sha256', $body ) . ' https://fake:password@example.invalid/',
				);
				foreach ( $messages as $label => $failure ) {
					$capture->start();
					$advance_clock();
					$response = $processor->handle( 'gh', self::request( $body, self::signed_headers( $body ) ) );
					self::assert_response( $response, $expected, $message, $label );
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
			materials: array( 'synthetic-profile-text' => self::profile( self::WEBHOOK_SECRET, 'owner', 'synthetic-profile-text' ) )
		);
		$request   = self::request( $body, self::signed_headers( $body ) );
		$throw_cb  = static function ( Throwable $failure ): Closure {
			return static function () use ( $failure ): array {
				throw $failure;
			};
		};
		$throw_env = function ( Throwable $failure ): WebhookProcessor {
			return $this->processor(
				self::registry(
					static function () use ( $failure ): WebhookEnvelope {
						throw $failure;
					}
				)
			);
		};
		$event     = self::push_event( 'other/repository', 'other-id' );
		$denied    = $this->processor( self::envelope_registry( WebhookEnvelope::events( $event ) ) );
		$fanout    = $this->processor( self::envelope_registry( WebhookEnvelope::events( ...array_fill( 0, 33, $event ) ) ) );

		$cases = array(
			'unknown provider'     => array( static fn () => $processor->handle( 'bb', $request ), 404, 'Webhook provider not found.', 'provider_not_found' ),
			'invalid provider'     => array( static fn () => $processor->handle( 'INVALID!', $request ), 404, 'Webhook provider not found.', 'provider_not_found' ),
			'invalid input'        => array( static fn () => $processor->handle( 'gh', $throw_cb( new InvalidArgumentException( $details ) ) ), 400, 'Invalid webhook request.', 'invalid_request' ),
			'callback failure'     => array( static fn () => $processor->handle( 'gh', $throw_cb( new RuntimeException( $details ) ) ), 500, 'Webhook processing failed.', 'processing_failure' ),
			'provider runtime'     => array( static fn () => $throw_env( new RuntimeException( $details ) )->handle( 'gh', $request ), 500, 'Webhook processing failed.', 'processing_failure' ),
			'provider 403 mapped'  => array( static fn () => $throw_env( new WebhookRejected( 403, $details ) )->handle( 'gh', $request ), 401, 'Webhook authentication failed.', 'rejected' ),
			'configured ref'       => array( static fn () => $processor->handle( 'gh', $throw_cb( new CredentialShapedRef() ) ), 400, 'Invalid webhook request.', 'configured_ref_refused' ),
			'bad signature'        => array( static fn () => $processor->handle( 'gh', self::request( $body, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) ), 401, 'Webhook authentication failed.', 'signature_mismatch' ),
			'oversized body'       => array( static fn () => $processor->handle( 'gh', self::request( $body . str_repeat( 'x', 524289 ), array() ) ), 413, 'Webhook request is too large.', 'request_too_large' ),
			'ambiguous headers'    => array( static fn () => $processor->handle( 'gh', self::request( $body, array( 'X-GitHub-Event' => array( 'push', 'ping' ) ) ) ), 400, 'Invalid webhook request.', 'invalid_request' ),
			'signature_missing'    => array( static fn () => $processor->handle( 'gh', self::request( $body, array() ) ), 401, 'Webhook authentication failed.', 'signature_missing' ),
			'signature_malformed'  => array( static fn () => $processor->handle( 'gh', self::request( $body, array( 'X-Hub-Signature-256' => $details ) ) ), 401, 'Webhook authentication failed.', 'signature_malformed' ),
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
			$event_processor = $this->event_processor( self::coordinator( failure: $failure ) );
			$cases[ $label ] = array( static fn () => $event_processor->handle( 'gh', $request ), $status, $message, $reason );
		}

		foreach ( array(
			'profiles_missing' => array(),
			'secret_invalid'   => array( 'private-profile' => self::profile( 'short' ) ),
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
			$cases[ 'rejected:' . $suffix ] = array(
				static fn () => $rejected->handle( 'gh', $request ),
				$unavail ? 503 : 400,
				$unavail ? 'Webhook processing is temporarily unavailable.' : 'Invalid webhook request.',
				$is_known ? $reason : 'rejected',
			);
		}
		$cases['verified probe'] = array( static fn () => $processor->handle( 'gh', $request ), 200, 'Webhook verified.', 'probe_verified' );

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
					self::assert_response( $invoke(), $status, $message, $label );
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
		// Phase 1: Intake capture stays private even when WP_DEBUG_LOG is enabled.
		$this->assert_intake_capture_privacy( true );

		// Phase 2: Capture storage warnings cannot escape into the webhook response or native PHP log.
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
				$processor = $this->event_processor( self::coordinator( failure: DeploymentStorageFailure::delivery_conflict() ) );
				$body      = '{"private":"body-canary"}';
				$headers   = headers_list();
				ob_start();
				try {
					$response = $processor->handle( 'gh', self::request( $body, self::signed_headers( $body ) ) );
				} finally {
					$output = ob_get_clean();
				}

				self::assertSame( '', $output );
				self::assertSame( $headers, headers_list() );
				self::assert_response( $response, 409, 'Webhook delivery conflict.' );
				$entries = $capture->snapshot()['entries'];
				self::assertCount( 1, $entries );
				self::assertSame( self::intake_log_line( 'delivery_conflict' ), $entries[0]['line'] );
				self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $entries[0]['at'] );
				self::assertSame( $baseline, self::read_file_contents( $php_log ) );

				$capture->start();
				$accepted = $this->event_processor()->handle( 'gh', self::request( $body, self::signed_headers( $body ) ) );
				self::assertSame( 202, $accepted->get_status() );
				self::assertSame( array(), $capture->snapshot()['entries'] );
			},
			isolate_error_log: true,
			restore_process_state: false
		);
	}

	private function assert_capture_storage_warnings_isolated(): void {
		self::set_error_reporting_level( E_ALL );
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
			// Clear any prior phase or iteration capture before arming the next isolated storage-warning fixture.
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
				[ $response, $output ] = $run_isolated( static fn (): WebhookResponse => $processor->handle( 'gh', self::request( '{}', array() ) ) );

				self::assert_response( $response, 401, 'Webhook authentication failed.', $label );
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
		$coordinator = self::coordinator();
		$signed      = self::request( '{}', self::signed_headers( '{}' ) );

		// Probe and ignored envelopes bypass deployment intake.
		self::assertSame( 200, $this->processor( self::envelope_registry( WebhookEnvelope::probe() ), $coordinator )->handle( 'gh', $signed )->get_status() );
		self::assertSame( 202, $this->processor( self::envelope_registry( WebhookEnvelope::ignored() ), $coordinator )->handle( 'gh', $signed )->get_status() );

		// Ambiguous retained headers fail closed before normalization.
		self::assertSame( 400, $this->processor( self::envelope_registry( WebhookEnvelope::ignored() ), $coordinator )->handle( 'gh', self::request( '{}', array( 'X-GitHub-Event' => array( 'push', 'ping' ) ) ) )->get_status() );

		// Normalized event outside the matched secret's scope fails closed before intake.
		$out_of_scope = $this->processor(
			self::envelope_registry( WebhookEnvelope::events( self::push_event( 'other/repository', 'other-id' ) ) ),
			$coordinator,
			array( 'allowed-profile' => self::profile( self::WEBHOOK_SECRET, 'repository', 'owner/repository', 'allowed-id' ) )
		);
		self::assertSame( 401, $out_of_scope->handle( 'gh', $signed )->get_status() );

		// False signature across 16 configured profiles stops before normalization and intake.
		$normalizer_calls = 0;
		$materials        = array();
		foreach ( range( 1, 16 ) as $index ) {
			$materials[ 'profile-' . $index ] = self::profile( sprintf( 'processor-test-webhook-secret-%04d', $index ) );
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
		self::assertSame( 401, $false_sig->handle( 'gh', self::request( '{}', array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) )->get_status() );
		self::assertSame( 0, $normalizer_calls );
		self::assertSame( 0, $coordinator->calls );
	}

	/**
	 * @param array{
	 *     status: 'accepted'|'duplicate',
	 *     correlation_id: string,
	 *     accepted_targets: int,
	 *     runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'
	 * } $admission
	 */
	#[DataProvider( 'accepted_admission_provider' )]
	public function test_admission_outcomes_return_only_the_safe_202_receipt( array $admission ): void {
		$body        = '{"secret-canary":"raw-body-canary"}';
		$coordinator = self::coordinator( result: $admission );
		$response    = $this->event_processor( $coordinator )->handle( 'gh', self::request( $body, self::signed_headers( $body ) ) );

		self::assert_response( $response, 202, 'Webhook accepted.' );
		self::assertSame( 1, $coordinator->calls );
		$rendered = implode( ' ', array_map( 'strval', $response->get_data() ) );
		foreach ( array( 'secret-canary', 'raw-body-canary', self::WEBHOOK_SECRET ) as $canary ) {
			self::assertStringNotContainsString( $canary, $rendered, $canary );
		}
	}

	/**
	 * @return iterable<string, array{array{
	 *     status: 'accepted'|'duplicate',
	 *     correlation_id: string,
	 *     accepted_targets: int,
	 *     runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'
	 * }}>
	 */
	public static function accepted_admission_provider(): iterable {
		yield 'accepted scheduled' => array( self::admission_result( 'accepted', str_repeat( 'a', 32 ), 1, 'scheduled' ) );
		yield 'exact duplicate already scheduled' => array( self::admission_result( 'duplicate', str_repeat( 'b', 32 ), 1, 'already_scheduled' ) );
		yield 'accepted unavailable runner' => array( self::admission_result( 'accepted', str_repeat( 'd', 32 ), 1, 'unavailable' ) );
		yield 'accepted zero targets' => array( self::admission_result( 'accepted', str_repeat( 'e', 32 ), 0, 'not_required' ) );
		yield 'duplicate zero targets' => array( self::admission_result( 'duplicate', str_repeat( 'f', 32 ), 0, 'not_required' ) );
	}

	public function test_only_operator_fixable_refusals_are_recorded_and_only_an_unreadable_store_answers503(): void {
		$event  = self::push_event( 'other/repository', 'other-id' );
		$signed = self::signed_headers( '{}' );
		$ok     = array( 'ok' => self::profile() );
		$cases  = array(
			'secret_store_unavailable' => array( null, $signed, 503, 'Webhook processing is temporarily unavailable.', true ),
			'profile_invalid'          => array( array( '' => self::profile() ), $signed, 401, 'Webhook authentication failed.', true ),
			'secret_invalid'           => array( array( 'short' => self::profile( 'too-short' ) ), $signed, 401, 'Webhook authentication failed.', true ),
			'profiles_missing'         => array( array(), $signed, 401, 'Webhook authentication failed.', false ),
			'signature_mismatch'       => array( $ok, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ), 401, 'Webhook authentication failed.', false ),
			'signature_missing'        => array( $ok, array(), 401, 'Webhook authentication failed.', false ),
			'signature_malformed'      => array( $ok, array( 'X-Hub-Signature-256' => 'sha256=xyz' ), 401, 'Webhook authentication failed.', false ),
			'scope_mismatch'           => array( array( 'ok' => self::profile( self::WEBHOOK_SECRET, 'repository', 'owner/repository' ) ), $signed, 401, 'Webhook authentication failed.', false ),
		);

		foreach ( $cases as $reason => list( $materials, $headers, $status, $message, $recorded ) ) {
			$registry    = self::envelope_registry( WebhookEnvelope::events( $event ) );
			$coordinator = self::coordinator();
			$processor   = null === $materials
				? new WebhookProcessor( $registry, $coordinator, new SignedWebhookVerifier( self::secrets_file( failure: new RuntimeException( 'secret-canary' ) ) ) )
				: $this->processor( $registry, $coordinator, $materials );

			$response = $processor->handle( 'gh', self::request( '{}', $headers ) );

			self::assert_response( $response, $status, $message, $reason );
			self::assertSame( $recorded ? array( array( 'gh', $reason ) ) : array(), $coordinator->rejected, $reason );
			self::assertSame( 0, $coordinator->calls, $reason );
		}
	}

	public function test_oversized_git_hub_request_does_not_load_secrets_or_invoke_intake(): void {
		$secrets     = self::secrets_file( array() );
		$normalizer  = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
		$coordinator = self::coordinator();
		$state_store = self::state_store();
		$processor   = new WebhookProcessor(
			self::registry( static fn ( WebhookRequest $request ): WebhookEnvelope => $normalizer->normalize_webhook( $request ) ),
			$coordinator,
			new SignedWebhookVerifier( $secrets ),
			$state_store['store']
		);

		$response = $processor->handle( 'gh', self::request( str_repeat( 'x', 524289 ), array() ) );

		self::assert_response( $response, 413, 'Webhook request is too large.' );
		self::assertSame( 0, $secrets->calls );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( array(), $coordinator->rejected );
		self::assertSame( 1, ( $state_store['writes'] )() );
		self::assertSame( 'request_too_large', $state_store['store']->find_rejection( 'gh' )['reason'] ?? null );

		// A signed delivery at the exact 512 KiB (524288-byte) cap is accepted without triggering 413.
		$at_limit_body     = str_repeat( 'a', 524288 );
		$at_limit_response = $this->processor( self::envelope_registry( WebhookEnvelope::probe() ), $coordinator )
			->handle( 'gh', self::request( $at_limit_body, self::signed_headers( $at_limit_body ) ) );

		self::assert_response( $at_limit_response, 200, 'Webhook verified.' );
	}

	public function test_normalized_event_fan_out_is_bounded_before_intake(): void {
		$events = array();
		foreach ( range( 1, 33 ) as $index ) {
			$events[] = self::push_event( 'owner/example', '4001', 'branch-' . $index );
		}
		$coordinator = self::coordinator();
		$request     = self::request( '{}', self::signed_headers( '{}' ) );

		self::assertSame( 400, $this->processor( self::envelope_registry( WebhookEnvelope::events( ...$events ) ), $coordinator )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, $coordinator->calls );

		self::assertSame( 202, $this->processor( self::envelope_registry( WebhookEnvelope::events( ...array_slice( $events, 0, 32 ) ) ), $coordinator )->handle( 'gh', $request )->get_status() );
		self::assertSame( 1, $coordinator->calls );
		self::assertCount( 32, $coordinator->events );
	}

	public function test_intake_receives_only_events_and_body_digest(): void {
		$body        = '{"body-canary":"must-not-cross-intake"}';
		$event       = self::push_event();
		$coordinator = self::coordinator();
		$materials   = array(
			'zeta-profile'  => self::profile(),
			'alpha-profile' => self::profile(),
		);
		$response    = $this->processor( self::envelope_registry( WebhookEnvelope::events( $event ) ), $coordinator, $materials )
			->handle( 'gh', self::request( $body, self::signed_headers( $body ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( hash( 'sha256', $body ), $coordinator->authenticated_body_digest );
		self::assertSame( array( $event ), $coordinator->events );
		$captured = implode( '|', array_merge( $event->to_array(), array( $coordinator->authenticated_body_digest ) ) );
		self::assertStringNotContainsString( $body, $captured );
		self::assertStringNotContainsString( self::WEBHOOK_SECRET, $captured );
		self::assertStringNotContainsString( 'X-Hub-Signature-256', $captured );
	}

	public function test_a_signed_delivery_records_passive_verification_for_booster_and_manual_hooks(): void {
		$body    = '{"zen":"Keep it logically awesome."}';
		$request = self::request( $body, self::signed_headers( $body ) );
		$probe   = static fn ( ?string $repository_id, ?string $repository = null ): ProviderRegistry => self::envelope_registry( WebhookEnvelope::probe( $repository_id, $repository ) );
		$managed = array( self::managed_repo( '4001', 'owner/example' ) );

		// Booster-created hook with secret provenance preserves secret fields while setting last_verified_at and last_verified_secret_id.
		$existing = self::state_store(
			array( 'gh:4001' => self::verified_record( null, null, 'wh_0123456789abcdef01234567', 2 ) )
		);
		self::assertSame( 200, $this->processor( $probe( '4001' ), state: $existing['store'], managed_repositories: $managed )->handle( 'gh', $request )->get_status() );
		self::assert_verified_row( $existing['store']->find( 'gh', '4001' ), 'test-profile', 'wh_0123456789abcdef01234567', 2, 'booster-created hook' );
		self::assertSame( 1, ( $existing['writes'] )() );

		// Hand-made hook with no prior row also records passive last_verified_at and last_verified_secret_id on push.
		$manual = self::state_store();
		self::assertSame( 202, $this->event_processor( state: $manual['store'], managed: $managed )->handle( 'gh', $request )->get_status() );
		self::assert_verified_row( $manual['store']->find( 'gh', '4001' ), 'test-profile', null, null, 'manual hook' );

		// Two-secret push & ping disambiguation: distinct bytes record whichever signed, mismatched repos are excluded, identical covering bytes leave secret ID null.
		$owner_secret = str_repeat( 'a', 40 );
		$repo_secret  = str_repeat( 'b', 40 );
		$distinct     = array(
			'owner_profile' => self::profile( $owner_secret ),
			'repo_profile'  => self::profile( $repo_secret, 'repository', 'owner/example', '4001' ),
		);
		$same_bytes   = array(
			'owner_profile' => self::profile( $owner_secret ),
			'repo_profile'  => self::profile( $owner_secret, 'repository', 'owner/example', '4001' ),
		);
		$other_repo   = array(
			'other_repo_profile' => self::profile( $owner_secret, 'repository', 'other/unrelated', '9999' ),
			'owner_profile'      => self::profile( $owner_secret ),
		);
		$event_reg    = self::envelope_registry( WebhookEnvelope::events( self::push_event( 'owner/example', '4001', 'main', '', 'delivery-two' ) ) );

		foreach ( array(
			'push by repo'           => array( $event_reg, $distinct, $repo_secret, 202, 'repo_profile' ),
			'push by owner'          => array( $event_reg, $distinct, $owner_secret, 202, 'owner_profile' ),
			'push ambiguous bytes'   => array( $event_reg, $same_bytes, $owner_secret, 202, null ),
			'ping by repo'           => array( $probe( '4001' ), $distinct, $repo_secret, 200, 'repo_profile' ),
			'ping by owner'          => array( $probe( '4001' ), $distinct, $owner_secret, 200, 'owner_profile' ),
			'ping excludes bad repo' => array( $probe( '4001' ), $other_repo, $owner_secret, 200, 'owner_profile' ),
			'ping ambiguous bytes'   => array( $probe( '4001' ), $same_bytes, $owner_secret, 200, null ),
		) as $label => [ $registry, $materials, $secret, $expected_status, $expected_secret_id ] ) {
			$store    = self::state_store();
			$response = $this->processor( $registry, materials: $materials, state: $store['store'], managed_repositories: $managed )
				->handle( 'gh', self::request( $body, self::signed_headers( $body, $secret ) ) );
			self::assertSame( $expected_status, $response->get_status(), $label );
			self::assert_verified_row( $store['store']->find( 'gh', '4001' ), $expected_secret_id, null, null, $label );
		}

		// Unmanaged repository push under an owner-scoped secret admits cleanly but writes zero verification records.
		$unmanaged_store    = self::state_store();
		$unmanaged_coord    = self::coordinator();
		$unmanaged_reg      = self::envelope_registry( WebhookEnvelope::events( self::push_event( 'owner/unmanaged-repo', '9999', 'main', '', 'delivery-unmanaged' ) ) );
		$unmanaged_response = $this->processor( $unmanaged_reg, $unmanaged_coord, array( 'owner_profile' => self::profile( $owner_secret ) ), $unmanaged_store['store'], $managed )
			->handle( 'gh', self::request( $body, self::signed_headers( $body, $owner_secret ) ) );
		self::assertSame( 202, $unmanaged_response->get_status() );
		self::assertCount( 1, $unmanaged_coord->events );
		self::assertSame( 0, ( $unmanaged_store['writes'] )() );
		self::assertNull( $unmanaged_store['store']->find( 'gh', '9999' ) );

		// Probe without repository_id or unsigned delivery writes nothing to repository verification.
		$no_repo = self::state_store();
		self::assertSame( 200, $this->processor( $probe( null ), state: $no_repo['store'], managed_repositories: $managed )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, ( $no_repo['writes'] )() );

		$unsigned          = self::state_store();
		$unsigned_response = $this->processor( $probe( '4001' ), state: $unsigned['store'], managed_repositories: $managed )
			->handle( 'gh', self::request( $body, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) );
		self::assertSame( 401, $unsigned_response->get_status() );
		self::assertSame( array(), $unsigned['store']->all() );
		self::assertSame( 'signature_mismatch', $unsigned['store']->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( 1, ( $unsigned['writes'] )() );

		// Store write failures never affect the webhook HTTP response.
		$failing = self::state_store( array(), false );
		$failed  = $this->processor( $probe( '4001' ), state: $failing['store'], managed_repositories: $managed )->handle( 'gh', $request );
		self::assert_response( $failed, 200, 'Webhook verified.' );
		self::assertNull( $failing['store']->find( 'gh', '4001' ) );
	}

	public function test_probe_deliveries_require_authorized_secret_scope_before_recording_verification(): void {
		$body         = '{"zen":"Keep it logically awesome."}';
		$repo_secret  = str_repeat( 'r', 40 );
		$owner_secret = str_repeat( 'o', 40 );
		$materials    = array(
			'repo_profile'  => self::profile( $repo_secret, 'repository', 'owner-a/repo-one', '4001' ),
			'owner_profile' => self::profile( $owner_secret, 'owner', 'owner-a' ),
		);
		$managed      = array(
			self::managed_repo( '4001', 'owner-a/repo-one' ),
			self::managed_repo( '9999', 'owner-b/unrelated' ),
		);
		$probe        = static fn ( ?string $repository_id, ?string $repository = null, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry => self::envelope_registry( WebhookEnvelope::probe( $repository_id, $repository ), $policy );

		$this->with_debug_capture(
			'ran-webhook-probe-scope',
			function ( TemporaryDebugCapture $capture ) use ( $body, $repo_secret, $owner_secret, $materials, $managed, $probe ): void {
				$existing_state = array(
					'gh:9999' => self::verified_record( null, null, 'wh_0123456789abcdef01234567', 1 ),
				);

				// 1. Unauthorized probes fail closed with 401 scope_mismatch, leave repository verification unchanged, and retain only the bounded provider rejection reason.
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
					[ $response, $store ] = $this->send_probe( $probe( $repository_id, $repository ), $body, $secret, $materials, $managed, $existing_state );
					self::assert_scope_mismatch_rejection( $response, $store, $existing_state, $label );
					self::assertNull( $store['store']->find( 'gh', '9999' )['last_verified_at'] ?? null, $label );
					self::assertSame( array( self::intake_log_line( 'scope_mismatch' ) ), self::capture_lines( $capture ), $label );
				}

				// 2. Real locked GitHub WebhookNormalizer authorizes owner-scoped and repo-scoped pings via Core's trusted managed storage and rejects out-of-scope or spoofed pings.
				$github_normalizer = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
				$github_registry   = self::registry(
					static fn ( WebhookRequest $request ): WebhookEnvelope => $github_normalizer->normalize_webhook( $request ),
					$github_normalizer->get_webhook_policy()
				);
				foreach ( array(
					'github owner ok'        => array( 4001, 'owner-a/repo-one', $owner_secret, array(), 200, 'owner_profile' ),
					'github owner spoofed'   => array( 9999, 'owner-a/spoofed-name', $owner_secret, $existing_state, 401, null ),
					'github owner unmanaged' => array( 8888, 'owner-a/unmanaged', $owner_secret, array(), 401, null ),
					'github repo ok'         => array( 4001, 'owner-a/repo-one', $repo_secret, array(), 200, 'repo_profile' ),
				) as $label => [ $repo_id, $full_name, $secret, $initial_state, $expected_status, $expected_secret_id ] ) {
					$ping_body = (string) wp_json_encode(
						array(
							'zen'        => 'Keep it logically awesome.',
							'repository' => array(
								'id'        => $repo_id,
								'full_name' => $full_name,
							),
						)
					);
					$store     = self::state_store( $initial_state );
					$headers   = array_merge(
						array(
							'X-GitHub-Event'    => 'ping',
							'X-GitHub-Delivery' => 'delivery-ping-' . $repo_id,
						),
						self::signed_headers( $ping_body, $secret )
					);
					$response  = $this->processor( $github_registry, materials: $materials, state: $store['store'], managed_repositories: $managed )
						->handle( 'gh', self::request( $ping_body, $headers ) );
					if ( 200 === $expected_status ) {
						self::assert_verified_write( $response, $store, (string) $repo_id, $expected_secret_id, $label );
					} else {
						self::assert_scope_mismatch_rejection( $response, $store, $initial_state, $label );
						if ( array() !== $initial_state ) {
							self::assertNull( $store['store']->find( 'gh', '9999' )['last_verified_at'] ?? null, $label );
						}
					}
				}

				// 3. Managed probes with matching scope authorize (with or without locator for repo secret; with locator for owner secret).
				foreach ( array(
					'repo secret with matching managed locator' => array( 'owner-a/repo-one', $repo_secret, 'repo_profile' ),
					'repo secret without locator (managed)' => array( null, $repo_secret, 'repo_profile' ),
					'owner secret with matching managed locator' => array( 'owner-a/repo-one', $owner_secret, 'owner_profile' ),
				) as $label => [ $repository, $secret, $expected_secret_id ] ) {
					[ $response, $store ] = $this->send_probe( $probe( '4001', $repository ), $body, $secret, $materials, $managed );
					self::assert_verified_write( $response, $store, '4001', $expected_secret_id, $label );
				}

				// 4-6. Unmanaged locator-less probes, conflicting managed locators across owners, storage failures, and empty managed lookups all fail closed with 401 scope_mismatch.
				$failing_plugins     = $this->plugin_repo_stub( new RuntimeException( 'database offline' ) );
				$conflicting_managed = array(
					self::managed_repo( '4001', 'owner-a/repo-one', 'plugin' ),
					self::managed_repo( '4001', 'owner-b/transferred-repo', 'theme' ),
				);
				foreach ( array(
					'repo secret without locator (unmanaged)' => array( $repo_secret, array(), null, null ),
					'conflicting managed locators'    => array( $owner_secret, $conflicting_managed, null, null ),
					'owner secret on storage failure' => array( $owner_secret, array(), $failing_plugins, null ),
					'repo secret on storage failure'  => array( $repo_secret, array(), $failing_plugins, null ),
					'empty managed repository lookup' => array( $repo_secret, array(), $this->plugin_repo_stub( array() ), $this->theme_repo_stub( array() ) ),
				) as $label => [ $secret, $repos, $plugins_stub, $themes_stub ] ) {
					[ $response, $store ] = $this->send_probe( $probe( '4001' ), $body, $secret, $materials, $repos, array(), $plugins_stub, $themes_stub );
					self::assert_scope_mismatch_rejection( $response, $store, array(), $label );
				}

				// 7. Distinct-case opaque provider locators are preserved verbatim (never lowercased or trimmed) so case-sensitive providers decide equivalence themselves.
				$seen_locators              = array();
				$case_sensitive_policy      = self::webhook_policy(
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
				[ $case_resp, $case_store ] = $this->send_probe(
					$probe( '4001', 'TenantA/OpaqueRepo', $case_sensitive_policy ),
					$body,
					$owner_secret,
					array( 'case_owner' => self::profile( $owner_secret, 'owner', 'TenantA' ) ),
					array(
						self::managed_repo( '4001', 'TenantA/OpaqueRepo', 'plugin' ),
						self::managed_repo( '4001', 'tenanta/OpaqueRepo', 'theme' ),
					)
				);
				self::assert_scope_mismatch_rejection( $case_resp, $case_store, array(), 'case-sensitive opaque locators' );
				self::assertSame( array( 'TenantA/OpaqueRepo', 'tenanta/OpaqueRepo' ), $seen_locators );

				// 8. Defensive guard: even if a batch authorize_webhook() call returned true while zero individual profiles authorized, refuse with 401 and write nothing.
				$inconsistent_policy                  = self::webhook_policy(
					authorize: static function ( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
						unset( $repository_authority_id, $repository );

						return count( $verification->get_profiles() ) > 1;
					}
				);
				[ $defensive_resp, $defensive_store ] = $this->send_probe(
					$probe( '9999', 'owner-b/unrelated', $inconsistent_policy ),
					$body,
					$repo_secret,
					array(
						'first_profile'  => self::profile( $repo_secret, 'repository', 'owner-a/repo-one', '4001' ),
						'second_profile' => self::profile( $repo_secret, 'owner', 'owner-a' ),
					),
					$managed
				);
				self::assert_scope_mismatch_rejection( $defensive_resp, $defensive_store, array(), 'inconsistent batch authorizer' );
			}
		);
	}

	public function test_marking_a_delivery_verified_logs_one_bounded_line(): void {
		$body    = '{"zen":"Keep it logically awesome."}';
		$request = self::request( $body, self::signed_headers( $body ) );
		$probe   = self::envelope_registry( WebhookEnvelope::probe( '4001' ) );
		$managed = array( self::managed_repo( '4001', 'owner/example' ) );

		$this->with_debug_capture(
			'ran-webhook-verified-log',
			function ( TemporaryDebugCapture $capture ) use ( $probe, $managed, $request ): void {
				$ok      = self::state_store();
				$failing = self::state_store( array(), false );
				$this->processor( $probe, state: $ok['store'], managed_repositories: $managed )->handle( 'gh', $request );
				$this->processor( $probe, state: $failing['store'], managed_repositories: $managed )->handle( 'gh', $request );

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
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $secret, string $body ): void {
				$wrong_secret    = self::standard_webhook_secret( 'processor-standard-wrong-key0032' );
				$webhook_id      = 'msg_processor_01';
				$normalizer_runs = 0;
				$coordinator     = self::coordinator();
				$processor       = new WebhookProcessor( self::standard_webhook_registry( $policy, $normalizer_runs ), $coordinator, $verifier );

				// 1-3. Wrong signature, expired timestamp, and missing header fail with 401 and never poison webhook_id.
				foreach ( array(
					'wrong signature'   => self::standard_headers( $webhook_id, self::STANDARD_NOW, $body, $wrong_secret ),
					'expired timestamp' => self::standard_headers( $webhook_id, self::STANDARD_NOW - 301, $body, $secret ),
					'missing signature' => array(
						'webhook-id'        => $webhook_id,
						'webhook-timestamp' => (string) self::STANDARD_NOW,
					),
				) as $label => $headers ) {
					self::assert_response( $processor->handle( 'gh', self::request( $body, $headers ) ), 401, 'Webhook authentication failed.', $label );
				}
				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $coordinator->calls );
				self::assertSame( array(), $database->rows );

				// 4. Genuine signed delivery with the SAME webhook_id succeeds because unauthenticated attempts did not poison it.
				$valid_headers = self::standard_headers( $webhook_id, self::STANDARD_NOW, $body, $secret );
				self::assertSame( 202, $processor->handle( 'gh', self::request( $body, $valid_headers ) )->get_status() );
				self::assertSame( 1, $normalizer_runs );
				self::assertSame( 1, $coordinator->calls );

				// 5-6. Replaying the valid delivery or declaring an unsupported scheme fails with the exact same 401 response.
				self::assert_response( $processor->handle( 'gh', self::request( $body, $valid_headers ) ), 401, 'Webhook authentication failed.', 'replayed delivery' );
				self::assertSame( 1, $normalizer_runs );
				self::assertSame( 1, $coordinator->calls );

				$unsupported = new WebhookProcessor( self::envelope_registry( WebhookEnvelope::probe(), self::standard_scheme_policy( 'hmac-sha512' ) ), $coordinator, $verifier );
				self::assert_response( $unsupported->handle( 'gh', self::request( $body, $valid_headers ) ), 401, 'Webhook authentication failed.', 'unsupported scheme' );
			}
		);
	}

	public function test_standard_webhooks_pre_admission_retryable_failures_release_claim_for_retry(): void {
		self::with_standard_webhooks(
			'processor-retry-release-key-0032',
			function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $secret, string $body ): void {
				// 1. Pre-admission coordinator and scope-lookup storage failures release the claim so retries succeed and post-admission replays fail.
				foreach ( array(
					'capacity_exhausted'         => array( 503, DeploymentStorageFailure::capacity_exhausted(), null ),
					'unsupported_database'       => array( 503, DeploymentStorageFailure::unsupported_database(), null ),
					'storage_unavailable'        => array( 500, DeploymentStorageFailure::unavailable(), null ),
					'unexpected_throw'           => array( 500, new RuntimeException( 'transient intake failure' ), null ),
					'scope_storage_unavailable'  => array( 500, null, new RuntimeException( 'database offline' ) ),
					'scope_unsupported_database' => array( 503, null, PackageStorageFailure::unsupported_database() ),
				) as $label => [ $expected_status, $coordinator_failure, $plugin_failure ] ) {
					$database->rows  = array();
					$headers         = self::standard_headers( 'msg_retry_' . $label, self::STANDARD_NOW, $body, $secret );
					$normalizer_runs = 0;
					$registry        = self::standard_webhook_registry( $policy, $normalizer_runs );
					$store           = self::state_store();
					$failing_coord   = self::coordinator( failure: $coordinator_failure );
					$failing_plugins = null !== $plugin_failure ? $this->plugin_repo_stub( $plugin_failure ) : null;

					$failed = ( new WebhookProcessor( $registry, $failing_coord, $verifier, $store['store'], $failing_plugins ) )
						->handle( 'gh', self::request( $body, $headers ) );
					self::assertSame( $expected_status, $failed->get_status(), $label );
					self::assertSame( 0, ( $store['writes'] )(), $label );
					if ( null !== $plugin_failure ) {
						self::assertSame( 0, $failing_coord->calls, $label );
					}
					self::assertSame( array(), $database->rows, $label . ' must release its replay claim.' );

					$recovered_coord = self::coordinator();
					$recovered       = new WebhookProcessor( $registry, $recovered_coord, $verifier, $store['store'], $this->plugin_repo_stub( array() ) );
					self::assertSame( 202, $recovered->handle( 'gh', self::request( $body, $headers ) )->get_status(), $label . ' retry must succeed.' );
					self::assertSame( 1, $recovered_coord->calls, $label );
					self::assertCount( 1, $database->rows, $label . ' accepted retry must retain its replay claim.' );
					self::assert_response( $recovered->handle( 'gh', self::request( $body, $headers ) ), 401, 'Webhook authentication failed.', $label . ' post-admission replay' );
				}

				// 2. Replay-store DB failure itself fails closed with retryable 500 without running normalizer/coordinator.
				$database->rows        = array();
				$database->fail_writes = true;
				$normalizer_runs       = 0;
				$coordinator           = self::coordinator();
				$processor             = new WebhookProcessor( self::standard_webhook_registry( $policy, $normalizer_runs ), $coordinator, $verifier );
				self::assertSame( 500, $processor->handle( 'gh', self::request( $body, self::standard_headers( 'msg_replay_db_down', self::STANDARD_NOW, $body, $secret ) ) )->get_status() );
				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $coordinator->calls );
			}
		);
	}

	public function test_standard_webhooks_uncertain_post_admission_and_non_retryable_outcomes_retain_claim(): void {
		self::with_standard_webhooks(
			'processor-retain-claim-key-00032',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $secret, string $body ): void {
				$runs    = 0;
				$default = self::standard_webhook_registry( $policy, $runs );

				$cases = array(
					'msg_commit_uncertain'  => array( $default, self::coordinator( failure: DeploymentStorageFailure::transaction_commit_failed() ), 500 ),
					'msg_post_commit_throw' => array( $default, self::coordinator( failure: new RuntimeException( 'worker wakeup threw' ), committed_before_failure: true ), 500 ),
					'msg_delivery_conflict' => array( $default, self::coordinator( failure: DeploymentStorageFailure::delivery_conflict() ), 409 ),
					'msg_ignored_event'     => array( self::envelope_registry( WebhookEnvelope::ignored( 'ignored_type' ), $policy ), self::coordinator(), 202 ),
					'msg_scope_mismatch'    => array(
						self::registry( static fn ( WebhookRequest $request ): WebhookEnvelope => WebhookEnvelope::events( self::push_event( 'other/repository', '9999', 'main', str_repeat( 'b', 40 ), (string) $request->get_header( 'webhook-id' ) ) ), $policy ),
						self::coordinator(),
						401,
					),
				);

				foreach ( $cases as $webhook_id => [ $registry, $coordinator, $expected_status ] ) {
					$database->rows = array();
					$headers        = self::standard_headers( $webhook_id, self::STANDARD_NOW, $body, $secret );
					$processor      = new WebhookProcessor( $registry, $coordinator, $verifier );

					self::assertSame( $expected_status, $processor->handle( 'gh', self::request( $body, $headers ) )->get_status(), $webhook_id );
					self::assertCount( 1, $database->rows, $webhook_id );
					self::assertSame( 401, $processor->handle( 'gh', self::request( $body, $headers ) )->get_status(), $webhook_id );
				}
			}
		);
	}

	public function test_standard_webhooks_rejects_concurrent_in_flight_duplicate_while_first_request_holds_claim(): void {
		self::with_standard_webhooks(
			'processor-in-flight-race-key0032',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $secret, string $body ): void {
				unset( $database );
				$headers = self::standard_headers( 'msg_in_flight_01', self::STANDARD_NOW, $body, $secret );

				/** @var WebhookResponse|null $concurrent_response */
				$concurrent_response = null;
				/** @var WebhookProcessor|null $processor */
				$processor   = null;
				$coordinator = self::coordinator();
				$processor   = new WebhookProcessor(
					self::registry(
						static function ( WebhookRequest $request ) use ( &$processor, &$concurrent_response, $body, $headers ): WebhookEnvelope {
							if ( null === $concurrent_response && null !== $processor ) {
								$concurrent_response = $processor->handle( 'gh', self::request( $body, $headers ) );
							}

							return WebhookEnvelope::events(
								self::push_event( 'owner/repository', '1001', 'main', '', (string) $request->get_header( 'webhook-id' ) )
							);
						},
						$policy
					),
					$coordinator,
					$verifier
				);

				self::assertSame( 202, $processor->handle( 'gh', self::request( $body, $headers ) )->get_status() );
				self::assertInstanceOf( WebhookResponse::class, $concurrent_response );
				self::assert_response( $concurrent_response, 401, 'Webhook authentication failed.' );
				self::assertSame( 1, $coordinator->calls );
			}
		);
	}

	public function test_standard_webhooks_malformed_empty_whitespace_and_duplicate_auth_headers_return_fixed_401(): void {
		self::with_standard_webhooks(
			'processor-malformed-header-key32',
			static function ( OptionsLeaseDatabase $database, ProviderWebhookPolicy $policy, SignedWebhookVerifier $verifier, string $secret, string $body ): void {
				unset( $database );
				$wrong_secret    = self::standard_webhook_secret( 'processor-malformed-wrong-key032' );
				$id              = 'msg_malformed_01';
				$ts              = (string) self::STANDARD_NOW;
				$valid_base      = self::standard_headers( $id, self::STANDARD_NOW, $body, $secret );
				$valid_sig       = $valid_base['webhook-signature'];
				$wrong_sig       = self::standard_webhook_signature( $id, $ts, $body, $wrong_secret );
				$normalizer_runs = 0;
				$coordinator     = self::coordinator();
				$processor       = new WebhookProcessor( self::standard_webhook_registry( $policy, $normalizer_runs ), $coordinator, $verifier );

				$baseline = $processor->handle( 'gh', self::request( $body, array_merge( $valid_base, array( 'webhook-signature' => $wrong_sig ) ) ) );
				self::assert_response( $baseline, 401, 'Webhook authentication failed.' );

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
					$response = $processor->handle( 'gh', self::request( $body, array_merge( $valid_base, $overrides ) ) );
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
	public function test_processor_auto_retains_signature_header_when_omitted_from_retained_headers(
		string $scheme,
		string $signature_header,
		array $retained_headers,
		array $request_headers,
		string $delivery_id
	): void {
		$secret          = 'auto-retain-signature-header-secret-01';
		$body            = '{"ref":"refs/heads/main"}';
		$policy          = self::webhook_policy( $scheme, $signature_header, $retained_headers );
		$normalizer_runs = 0;
		$coordinator     = self::coordinator();
		$registry        = self::registry(
			static function () use ( &$normalizer_runs, $delivery_id ): WebhookEnvelope {
				++$normalizer_runs;

				return WebhookEnvelope::events( self::push_event( 'owner/repository', '1001', 'main', '', $delivery_id ) );
			},
			$policy
		);
		$processor       = self::repo_processor( $registry, $secret, $coordinator );

		self::assertSame( 202, $processor->handle( 'gh', self::request( $body, $request_headers ) )->get_status() );
		self::assertSame( 1, $normalizer_runs );
		self::assertSame( 1, $coordinator->calls );
	}

	/** @return iterable<string, array{string, string, list<string>, array<string, string>, string}> */
	public static function auto_retain_signature_header_provider(): iterable {
		$secret = 'auto-retain-signature-header-secret-01';
		$body   = '{"ref":"refs/heads/main"}';
		$hub    = 'sha256=' . hash_hmac( 'sha256', $body, $secret );

		yield 'hub-hmac omitted lowercase' => array(
			WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
			'x-hub-signature-256',
			array( 'x-github-event', 'x-github-delivery' ),
			array(
				'X-GitHub-Event'      => 'push',
				'X-GitHub-Delivery'   => 'delivery-hub-omitted',
				'X-Hub-Signature-256' => $hub,
			),
			'delivery-hub-omitted',
		);
		yield 'hub-hmac mixed case already kept' => array(
			WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
			'X-Hub-Signature-256',
			array( 'x-github-event', 'x-hub-signature-256' ),
			array(
				'X-GitHub-Event'      => 'push',
				'X-Hub-Signature-256' => $hub,
			),
			'delivery-hub-kept',
		);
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
		$policy      = self::webhook_policy( WebhookVerificationSchemePolicy::SHARED_TOKEN, 'Authorization', array( 'x-gitlab-event' ) );
		$coordinator = self::coordinator();
		$processor   = self::repo_processor( self::envelope_registry( WebhookEnvelope::probe(), $policy ), $secret, $coordinator );
		$headers     = array(
			'X-Gitlab-Event' => 'Push Hook',
			'Authorization'  => $secret,
		);
		$response    = $processor->handle( 'gh', self::request( '{}', $headers ) );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 0, $coordinator->calls );
	}

	public function test_processor_enforces_scope_and_fail_closed_checks_for_raw_hmac_and_shared_token(): void {
		$secret = 'processor-new-schemes-webhook-secret-1';
		$body   = '{"object_kind":"push"}';

		foreach ( array(
			'raw-hmac'     => array(
				WebhookVerificationSchemePolicy::RAW_HMAC_SHA256,
				'x-forgejo-signature',
				hash_hmac( 'sha256', $body, $secret ),
				str_repeat( '0', 64 ),
				'sha256=' . hash_hmac( 'sha256', $body, $secret ),
			),
			'shared-token' => array(
				WebhookVerificationSchemePolicy::SHARED_TOKEN,
				'x-gitlab-token',
				$secret,
				str_repeat( 'z', strlen( $secret ) ),
				'too-short-token',
			),
		) as $case => [ $scheme, $header, $valid_value, $wrong_value, $malformed_value ] ) {
			$policy          = self::webhook_policy( $scheme, $header, array( 'x-event' ) );
			$normalizer_runs = 0;
			$coordinator     = self::coordinator();
			$registry        = self::registry(
				static function () use ( &$normalizer_runs ): WebhookEnvelope {
					++$normalizer_runs;

					return WebhookEnvelope::events( self::push_event( 'owner/other-repo', '9999', 'main', str_repeat( 'b', 40 ), 'delivery-scope-check' ) );
				},
				$policy
			);
			$processor       = self::repo_processor( $registry, $secret, $coordinator );

			foreach ( array(
				'wrong'     => $wrong_value,
				'malformed' => $malformed_value,
			) as $variant => $bad_value ) {
				self::assert_response( $processor->handle( 'gh', self::request( $body, array( $header => $bad_value ) ) ), 401, 'Webhook authentication failed.', $case . ':' . $variant );
			}
			self::assertSame( 0, $normalizer_runs, $case );

			self::assertSame( 400, $processor->handle( 'gh', self::request( $body, array( $header => '' ) ) )->get_status(), $case );
			self::assertSame( 0, $normalizer_runs, $case );

			self::assert_response( $processor->handle( 'gh', self::request( $body, array( $header => $valid_value ) ) ), 401, 'Webhook authentication failed.', $case . ':scope' );
			self::assertSame( 1, $normalizer_runs, $case );
			self::assertSame( 0, $coordinator->calls, $case );
		}

		// Shared-token header boundary: 256 bytes verifies through WebhookRequest, while 257 bytes fails closed as 400 invalid_request.
		$max_token       = str_repeat( 't', 256 );
		$token_policy    = self::webhook_policy( WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-event' ) );
		$token_coord     = self::coordinator();
		$token_registry  = self::envelope_registry( WebhookEnvelope::events( self::push_event( 'owner/repository', '1001', 'main', str_repeat( 'c', 40 ), 'delivery-token-cap' ) ), $token_policy );
		$token_processor = self::repo_processor( $token_registry, $max_token, $token_coord );
		self::assertSame( 202, $token_processor->handle( 'gh', self::request( $body, array( 'X-Gitlab-Token' => $max_token ) ) )->get_status() );
		self::assertSame( 1, $token_coord->calls );
		self::assertSame( 400, $token_processor->handle( 'gh', self::request( $body, array( 'X-Gitlab-Token' => $max_token . 'x' ) ) )->get_status() );
		self::assertSame( 1, $token_coord->calls );
	}

	public function test_push_authorizes_against_managed_locators_for_id_matched_packages(): void {
		$body             = '{"ref":"refs/heads/main"}';
		$owner_a_secret   = str_repeat( 'a', 40 );
		$new_owner_secret = str_repeat( 'n', 40 );
		$materials        = array(
			'owner_a_profile'   => self::profile( $owner_a_secret, 'owner', 'owner-a' ),
			'new_owner_profile' => self::profile( $new_owner_secret, 'owner', 'new-owner' ),
		);
		$managed          = array(
			self::managed_repo( '9999', 'owner-b/victim-repo' ),
			self::managed_repo( '123', 'owner-a/old-name' ),
			self::managed_repo( '456', 'old-owner/repo' ),
		);

		$this->with_debug_capture(
			'ran-webhook-push-scope',
			function ( TemporaryDebugCapture $capture ) use ( $body, $owner_a_secret, $new_owner_secret, $materials, $managed ): void {
				$spoof_event    = self::push_event( 'owner-a/anything', '9999', 'main', str_repeat( '1', 40 ), 'delivery-spoof' );
				$renamed_event  = self::push_event( 'owner-a/new-name', '123', 'main', str_repeat( '2', 40 ), 'delivery-renamed' );
				$transfer_event = self::push_event( 'new-owner/repo', '456', 'main', str_repeat( '3', 40 ), 'delivery-transfer' );
				$renamed_reg    = self::envelope_registry( WebhookEnvelope::events( $renamed_event ) );

				// 1, 3, 4. Spoofed payload name, cross-owner transfer, and mixed authorized+spoofed envelopes fail closed with 401 scope_mismatch, 0 coordinator calls, and 0 passive verification writes.
				foreach ( array(
					'spoofed repo id'      => array( array( $spoof_event ), $owner_a_secret, '9999', true ),
					'cross-owner transfer' => array( array( $transfer_event ), $new_owner_secret, '456', true ),
					'mixed multi-event'    => array( array( $renamed_event, $spoof_event ), $owner_a_secret, '123', false ),
				) as $label => [ $events, $secret, $checked_id, $assert_capture ] ) {
					$coordinator = self::coordinator();
					$store       = self::state_store();
					$capture->start();
					$resp = $this->processor( self::envelope_registry( WebhookEnvelope::events( ...$events ) ), $coordinator, $materials, $store['store'], $managed )
						->handle( 'gh', self::request( $body, self::signed_headers( $body, $secret ) ) );
					self::assert_scope_mismatch_rejection( $resp, $store, array(), $label );
					self::assertSame( 0, $coordinator->calls, $label );
					self::assertNull( $store['store']->find( 'gh', $checked_id ), $label );
					if ( $assert_capture ) {
						self::assertSame( array( self::intake_log_line( 'scope_mismatch' ) ), self::capture_lines( $capture ), $label );
					}
				}

				// 2. Legitimately renamed repository under same owner succeeds, dispatches deployment, and records passive verification under owner_a_profile.
				$renamed_coord = self::coordinator();
				$renamed_store = self::state_store();
				$renamed_resp  = $this->processor( $renamed_reg, $renamed_coord, $materials, $renamed_store['store'], $managed )
					->handle( 'gh', self::request( $body, self::signed_headers( $body, $owner_a_secret ) ) );
				self::assert_verified_write( $renamed_resp, $renamed_store, '123', 'owner_a_profile', 'renamed push', 202 );
				self::assertSame( 1, $renamed_coord->calls );
				self::assertCount( 1, $renamed_coord->events );
				self::assertSame( '123', $renamed_coord->events[0]->provider_repository_id );

				// 5. Managed-package storage read failures on push fail closed with retryable 500/503 before coordinator admission or passive verification.
				foreach ( array(
					'plugin storage failure'     => array( $this->plugin_repo_stub( new RuntimeException( 'database offline' ) ), null, 500, 'Webhook processing failed.', 'storage_failure' ),
					'theme database unsupported' => array( null, $this->theme_repo_stub( PackageStorageFailure::unsupported_database() ), 503, 'Webhook processing is temporarily unavailable.', 'database_unsupported' ),
				) as $label => [ $plugins_stub, $themes_stub, $expected_status, $expected_message, $expected_reason ] ) {
					$coordinator = self::coordinator();
					$store       = self::state_store();
					$capture->start();
					$resp = $this->processor( $renamed_reg, $coordinator, $materials, $store['store'], array(), $plugins_stub, $themes_stub )
						->handle( 'gh', self::request( $body, self::signed_headers( $body, $owner_a_secret ) ) );
					self::assert_response( $resp, $expected_status, $expected_message, $label );
					self::assertSame( 0, $coordinator->calls, $label );
					self::assertSame( 0, ( $store['writes'] )(), $label );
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
		$all_reasons_store = self::state_store();
		$base_epoch        = 1788429600;
		foreach ( WebhookRejected::REASONS as $index => $reason ) {
			$timestamp = gmdate( 'Y-m-d\TH:i:s\Z', $base_epoch + ( $index * WebhookStateStore::REJECTION_THROTTLE_SECONDS ) );
			self::assertSame( $applied, $all_reasons_store['store']->record_rejected( 'gh', $reason, $timestamp ), $reason );
			self::assertSame(
				array(
					'schema_version' => WebhookStateStore::SCHEMA_VERSION,
					'reason'         => $reason,
					'rejected_at'    => $timestamp,
				),
				$all_reasons_store['store']->find_rejection( 'gh' ),
				$reason
			);
		}
		self::assertSame( array( 'gh' ), array_keys( $all_reasons_store['store']->all_rejections() ) );
		self::assertSame( array(), $all_reasons_store['store']->all() );

		// 2. Arbitrary/unknown reasons, invalid dates, and invalid provider codes are refused with zero writes.
		$reject_invalid = self::state_store();
		foreach ( array(
			'unknown reason'   => array( 'gh', 'arbitrary_reason', $t0 ),
			'secret canary'    => array( 'gh', 'ghp_secretcanary1234567890', $t0 ),
			'invalid calendar' => array( 'gh', 'signature_missing', '2026-02-31T10:00:00Z' ),
			'invalid format'   => array( 'gh', 'signature_missing', 'not-a-timestamp' ),
			'invalid provider' => array( '@bad', 'signature_missing', $t0 ),
		) as $label => [ $provider_code, $reason, $timestamp ] ) {
			self::assertSame( $failed, $reject_invalid['store']->record_rejected( $provider_code, $reason, $timestamp ), $label );
		}
		self::assertSame( 0, ( $reject_invalid['writes'] )() );
		self::assertSame( array(), $reject_invalid['store']->all_rejections() );

		// 3. Per-provider 60-second write-rate throttle bounds writes to 1 within the window and preserves repo rows.
		$throttled = self::state_store();
		$store     = $throttled['store'];
		self::assertSame( $applied, $store->record_verified( 'gh', '4001', '2026-09-03T09:50:00Z', 'owner_hook' ) );
		self::assertSame( $applied, $store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00.000001Z' ) );
		self::assertSame( 2, ( $throttled['writes'] )() );
		foreach ( array(
			'same microsecond'   => array( 'signature_mismatch', '2026-09-03T10:00:00.000001Z' ),
			'59.999999s elapsed' => array( 'signature_malformed', '2026-09-03T10:01:00.000000Z' ),
			'earlier timestamp'  => array( 'scope_mismatch', '2026-09-03T09:59:00Z' ),
		) as $label => [ $reason, $timestamp ] ) {
			self::assertSame( $unchanged, $store->record_rejected( 'gh', $reason, $timestamp ), $label );
		}
		self::assertSame( 2, ( $throttled['writes'] )() );
		self::assertSame( 'signature_missing', $store->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( $applied, $store->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:10Z' ) );
		self::assertSame( 3, ( $throttled['writes'] )() );
		self::assertSame( $applied, $store->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:01:00.000001Z' ) );
		self::assertSame( 4, ( $throttled['writes'] )() );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'bb' )['reason'] ?? null );
		self::assertSame( 'owner_hook', $store->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );
		self::assertSame( $applied, $store->delete( 'gh', '4001' ) );
		self::assertSame( 'signature_mismatch', $store->find_rejection( 'gh' )['reason'] ?? null );

		// A newer verified delivery clears that provider's rejection slot in the same write without clearing other providers or newer rejections.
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
			self::assertSame( $applied, $capped['store']->record_rejected( 'p' . $i, 'signature_missing', $t0 ), 'slot ' . $i );
		}
		self::assertSame( 32, ( $capped['writes'] )() );
		self::assertSame( $failed, $capped['store']->record_rejected( 'p33', 'signature_missing', $t0 ) );
		self::assertSame( 32, ( $capped['writes'] )() );
		self::assertCount( 32, $capped['store']->all_rejections() );

		$conflict_store = self::state_store( array(), false );
		self::assertSame( $failed, $conflict_store['store']->record_rejected( 'gh', 'signature_missing', $t0 ) );
		self::assertSame( 1, ( $conflict_store['writes'] )() );

		$oversized_repos = array();
		for ( $i = 1; $i <= 1001; ++$i ) {
			$oversized_repos[ 'gh:' . $i ] = self::verified_record( '2026-09-03T09:00:00Z', 'owner_hook' );
		}
		$oversized_store = self::state_store( $oversized_repos );
		self::assertSame( $failed, $oversized_store['store']->record_rejected( 'gh', 'signature_missing', $t0 ) );
		self::assertSame( 0, ( $oversized_store['writes'] )() );
		self::assertCount( 1001, ( $oversized_store['get'] )() );

		// 4. End-to-end WebhookProcessor 401 flood is throttled to 1 write and leaks zero payload/header/signature/secret/IP data.
		$secret_canary    = 'super-secret-signing-key-canary-' . str_repeat( 's', 16 );
		$payload_canary   = '{"secret_payload":"payload-canary-987654","ip":"203.0.113.42"}';
		$signature_canary = 'sha256=' . str_repeat( 'a', 64 );
		$intake_store     = self::state_store();
		$processor        = $this->processor(
			self::envelope_registry( WebhookEnvelope::probe( '4001', 'owner/repo' ) ),
			materials: array( 'repo_secret' => self::profile( $secret_canary, 'repository', 'owner/repo', '4001' ) ),
			state: $intake_store['store']
		);

		$missing_headers  = array(
			'X-Forwarded-For' => '203.0.113.42',
			'X-Custom-Header' => 'header-canary-value',
		);
		$missing_response = $processor->handle( 'gh', self::request( $payload_canary, $missing_headers ) );
		self::assertSame( 401, $missing_response->get_status() );
		self::assertSame( 1, ( $intake_store['writes'] )() );
		self::assertSame( 'signature_missing', $intake_store['store']->find_rejection( 'gh' )['reason'] ?? null );

		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$burst_headers = array( 'X-Hub-Signature-256' => 0 === $attempt % 2 ? $signature_canary : 'malformed-signature-canary' );
			self::assertSame( 401, $processor->handle( 'gh', self::request( $payload_canary, $burst_headers ) )->get_status(), 'burst ' . $attempt );
		}
		self::assertSame( 1, ( $intake_store['writes'] )() );

		self::assertSame( 404, $processor->handle( 'unknown-provider', self::request( $payload_canary, array() ) )->get_status() );
		self::assertSame( 1, ( $intake_store['writes'] )() );
		self::assertNull( $intake_store['store']->find_rejection( 'unknown-provider' ) );

		$persisted_text = self::flatten_persisted_strings( ( $intake_store['get'] )() );
		foreach ( array( $secret_canary, $payload_canary, 'payload-canary-987654', '203.0.113.42', 'header-canary-value', $signature_canary, 'malformed-signature-canary', 'X-Hub-Signature-256' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $persisted_text, $canary );
		}
	}

	/**
	 * @param 'accepted'|'duplicate'                                     $status
	 * @param 'scheduled'|'already_scheduled'|'unavailable'|'not_required' $runner_status
	 * @return array{
	 *     status: 'accepted'|'duplicate',
	 *     correlation_id: string,
	 *     accepted_targets: int,
	 *     runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'
	 * }
	 */
	public static function admission_result( string $status, string $correlation_id, int $accepted_targets, string $runner_status ): array {
		return array(
			'status'           => $status,
			'correlation_id'   => $correlation_id,
			'accepted_targets' => $accepted_targets,
			'runner_status'    => $runner_status,
		);
	}

	/** @return array{scope: string, target: string, authority_id: string, secret: string} */
	public static function profile( string $secret = self::WEBHOOK_SECRET, string $scope = 'owner', string $target = 'owner', string $authority_id = '' ): array {
		return array(
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => $authority_id,
			'secret'       => $secret,
		);
	}

	/**
	 * @return array{
	 *     schema_version: int,
	 *     last_verified_at: string|null,
	 *     last_verified_secret_id: string|null,
	 *     created_secret_id: string|null,
	 *     created_secret_revision: int|null
	 * }
	 */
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

	private static function registry( callable $normalizer, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry {
		$provider = new class( Closure::fromCallable( $normalizer ), $policy ) implements RepositoryProvider, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			public function __construct( private Closure $normalizer, private ?ProviderWebhookPolicy $policy ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				return ( $this->normalizer )( $request );
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->policy ?? new GitHubWebhookPolicy();
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult( ProviderDiagnosticResult::WARNING, 'test.webhook.delivery_unverified', 'Test webhook delivery is not verified.', 'Use a provider test delivery.' );
			}
		};

		return new ProviderRegistry( array( $provider ) );
	}

	private static function envelope_registry( WebhookEnvelope $envelope, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry {
		return self::registry( static fn (): WebhookEnvelope => $envelope, $policy );
	}

	/**
	 * @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result
	 * @return DeploymentCoordinator&object{
	 *     calls: int,
	 *     events: list<PushEvent>,
	 *     authenticated_body_digest: string,
	 *     rejected: list<array{string, string}>
	 * }
	 */
	private static function coordinator( ?array $result = null, ?Throwable $failure = null, bool $committed_before_failure = false ): DeploymentCoordinator {
		return new class( $result, $failure, $committed_before_failure ) extends DeploymentCoordinator {
			public int $calls = 0;
			/** @var list<PushEvent> */
			public array $events                     = array();
			public string $authenticated_body_digest = '';
			/** @var list<array{string, string}> */
			public array $rejected  = array();
			private bool $committed = false;

			/** @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result */
			public function __construct( private ?array $result, private ?Throwable $failure, private bool $committed_before_failure ) {
			}

			public function accept_webhook( array $events, string $authenticated_body_digest ): array {
				$this->committed = false;
				++$this->calls;
				$this->events                    = $events;
				$this->authenticated_body_digest = $authenticated_body_digest;
				if ( null !== $this->failure ) {
					$this->committed = $this->committed_before_failure;
					throw $this->failure;
				}
				$this->committed = true;

				return $this->result ?? WebhookProcessorTest::admission_result( 'accepted', str_repeat( 'a', 32 ), 1, 'scheduled' );
			}

			public function last_webhook_admission_committed(): bool {
				return $this->committed;
			}

			public function record_rejected_delivery( string $provider, string $reason ): void {
				$this->rejected[] = array( $provider, $reason );
			}
		};
	}

	/**
	 * @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>|null $materials
	 * @return SecretsFile&object{calls: int}
	 */
	private static function secrets_file( ?array $materials = null, ?Throwable $failure = null ): SecretsFile {
		return new class( $materials, $failure ) extends SecretsFile {
			public int $calls = 0;

			/** @var array<string, array{scope: string, target: string, authority_id: string, secret: string}> */
			private array $materials;

			/** @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>|null $materials */
			public function __construct( ?array $materials, private ?Throwable $failure ) {
				parent::__construct( '/unused/processor-secrets.php', array() );
				$this->materials = $materials ?? array( 'test-profile' => WebhookProcessorTest::profile() );
			}

			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider, $intake );
				++$this->calls;
				if ( null !== $this->failure ) {
					throw $this->failure;
				}

				return $this->materials;
			}
		};
	}

	/** @return SecretsFile&object{calls: int} */
	private static function repo_secrets( string $secret ): SecretsFile {
		return self::secrets_file(
			array( 'repo-profile' => self::profile( $secret, 'repository', 'owner/repository', '1001' ) )
		);
	}

	private static function push_event( string $repository = 'owner/example', string $repository_id = '4001', string $branch = 'main', string $commit = '', string $delivery_id = 'delivery-one' ): PushEvent {
		return new PushEvent( ProviderCode::parse( 'gh' ), $repository, $repository_id, $branch, '' !== $commit ? $commit : str_repeat( 'a', 40 ), $delivery_id );
	}

	private static function assert_response( WebhookResponse $response, int $status, string $message, string $label = '' ): void {
		self::assertSame( $status, $response->get_status(), $label );
		self::assertSame( array( 'message' => $message ), $response->get_data(), $label );
	}

	private static function repo_processor( ProviderRegistry $registry, string $secret, ?DeploymentCoordinator $coordinator = null ): WebhookProcessor {
		return new WebhookProcessor( $registry, $coordinator ?? self::coordinator(), new SignedWebhookVerifier( self::repo_secrets( $secret ) ) );
	}

	private static function intake_log_line( string $reason ): string {
		return '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"' . $reason . '"}';
	}

	/** @return list<string> */
	private static function capture_lines( TemporaryDebugCapture $capture ): array {
		return array_column( $capture->snapshot()['entries'], 'line' );
	}

	/** @param array{store: WebhookStateStore, get: Closure(): array<string, array<string, mixed>>, writes: Closure(): int} $store */
	private static function assert_verified_write( WebhookResponse $response, array $store, string $repository_id, ?string $expected_secret_id, string $label = '', int $expected_status = 200 ): void {
		self::assertSame( $expected_status, $response->get_status(), $label );
		self::assertSame( 1, ( $store['writes'] )(), $label );
		self::assertSame( $expected_secret_id, $store['store']->find( 'gh', $repository_id )['last_verified_secret_id'] ?? null, $label );
	}

	/** @param array<string, mixed>|null $row */
	private static function assert_verified_row( ?array $row, ?string $expected_secret_id, ?string $expected_created_id, ?int $expected_created_revision, string $label = '' ): void {
		self::assertIsArray( $row, $label );
		self::assertIsString( $row['last_verified_at'] ?? null, $label );
		self::assertSame( self::verified_record( $row['last_verified_at'], $expected_secret_id, $expected_created_id, $expected_created_revision ), $row, $label );
	}

	/**
	 * @param array{store: WebhookStateStore, get: Closure(): array<string, array<string, mixed>>, writes: Closure(): int} $store
	 * @param array<string, array<string, mixed>>                                                                          $expected_all
	 */
	private static function assert_scope_mismatch_rejection( WebhookResponse $response, array $store, array $expected_all = array(), string $label = '' ): void {
		self::assert_response( $response, 401, 'Webhook authentication failed.', $label );
		self::assertSame( $expected_all, $store['store']->all(), $label );
		self::assertSame( 'scope_mismatch', $store['store']->find_rejection( 'gh' )['reason'] ?? null, $label );
		self::assertSame( 1, ( $store['writes'] )(), $label );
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
					// Every clock read advances enough that duplicate emissions cannot hide behind sampling.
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
	private function processor(
		ProviderRegistry $registry,
		?DeploymentCoordinator $coordinator = null,
		?array $materials = null,
		?WebhookStateStore $state = null,
		array $managed_repositories = array(),
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): WebhookProcessor {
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

		return new WebhookProcessor( $registry, $coordinator ?? self::coordinator(), new SignedWebhookVerifier( self::secrets_file( $materials ) ), $state, $plugins, $themes );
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
	 * @return array{store: WebhookStateStore, get: Closure(): array<string, array<string, mixed>>, writes: Closure(): int}
	 */
	private static function state_store( array $initial = array(), bool $succeed = true ): array {
		$exists  = array() !== $initial;
		$records = $initial;
		$writes  = 0;

		$store = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$exists, &$records, &$writes, $succeed ): bool {
				unset( $option, $expected, $was_present );
				++$writes;
				if ( ! $succeed || ! is_array( $replacement ) ) {
					return false;
				}
				$exists  = true;
				$records = $replacement;

				return true;
			},
			static function () use ( &$exists, &$records ): array {
				return array(
					'exists' => $exists,
					'value'  => $records,
				);
			}
		);

		return array(
			'store'  => $store,
			'get'    => static function () use ( &$records ): array {
				return $records;
			},
			'writes' => static function () use ( &$writes ): int {
				return $writes;
			},
		);
	}

	/**
	 * @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>          $materials
	 * @param list<array{provider?: string, repository_id: string, repository: string, type?: 'plugin'|'theme'}> $managed
	 * @param array<string, array<string, mixed>>                                                                $initial
	 * @return array{WebhookResponse, array{store: WebhookStateStore, get: Closure(): array<string, array<string, mixed>>, writes: Closure(): int}}
	 */
	private function send_probe(
		ProviderRegistry $registry,
		string $body,
		string $secret,
		array $materials,
		array $managed,
		array $initial = array(),
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): array {
		$store    = self::state_store( $initial );
		$response = $this->processor( $registry, materials: $materials, state: $store['store'], managed_repositories: $managed, plugins: $plugins, themes: $themes )
			->handle( 'gh', self::request( $body, self::signed_headers( $body, $secret ) ) );

		return array( $response, $store );
	}

	/** @param list<array{provider?: string, repository_id: string, repository: string}> $managed */
	private function event_processor( ?DeploymentCoordinator $coordinator = null, ?WebhookStateStore $state = null, array $managed = array() ): WebhookProcessor {
		return $this->processor( self::envelope_registry( WebhookEnvelope::events( self::push_event() ) ), $coordinator, null, $state, $managed );
	}

	/**
	 * @param array<string, string|list<string>> $headers
	 * @return callable(): array{body: string, headers: array<string, string|list<string>>}
	 */
	private static function request( string $body, array $headers ): callable {
		return static fn (): array => array(
			'body'    => $body,
			'headers' => $headers,
		);
	}

	/** @return array<string, string> */
	private static function signed_headers( string $body, string $secret = self::WEBHOOK_SECRET ): array {
		return array(
			'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
		);
	}

	/** @param callable(OptionsLeaseDatabase, ProviderWebhookPolicy, SignedWebhookVerifier, string, string): void $callback */
	private static function with_standard_webhooks( string $raw_secret, callable $callback ): void {
		$had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$database      = new OptionsLeaseDatabase();
		self::set_wpdb( $database );
		try {
			$secret   = self::standard_webhook_secret( $raw_secret );
			$policy   = self::standard_scheme_policy( WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
			$verifier = new SignedWebhookVerifier( self::repo_secrets( $secret ), static fn (): int => self::STANDARD_NOW );
			$callback( $database, $policy, $verifier, $secret, '{"object_kind":"push"}' );
		} finally {
			if ( $had_wpdb ) {
				self::set_wpdb( $previous_wpdb );
			} elseif ( array_key_exists( 'wpdb', $GLOBALS ) ) {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	private static function set_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = $database;
	}

	private static function standard_webhook_secret( string $raw_bytes ): string {
		return 'whsec_' . sodium_bin2base64( $raw_bytes, SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	private static function standard_webhook_signature( string $id, string $ts, string $payload, string $key ): string {
		$raw = sodium_base642bin( substr( $key, 6 ), SODIUM_BASE64_VARIANT_ORIGINAL );

		return 'v1,' . sodium_bin2base64( hash_hmac( 'sha256', $id . '.' . $ts . '.' . $payload, $raw, true ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/** @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string} */
	private static function standard_headers( string $id, int $timestamp, string $body, string $secret ): array {
		$ts = (string) $timestamp;

		return array(
			'webhook-id'        => $id,
			'webhook-timestamp' => $ts,
			'webhook-signature' => self::standard_webhook_signature( $id, $ts, $body, $secret ),
		);
	}

	private static function standard_webhook_registry( ProviderWebhookPolicy $policy, int &$normalizer_runs ): ProviderRegistry {
		return self::registry(
			static function ( WebhookRequest $request ) use ( &$normalizer_runs ): WebhookEnvelope {
				++$normalizer_runs;

				return WebhookEnvelope::events(
					self::push_event( 'owner/repository', '1001', 'main', '', (string) $request->get_header( 'webhook-id' ) )
				);
			},
			$policy
		);
	}

	private static function standard_scheme_policy( string $scheme ): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return self::webhook_policy( $scheme, 'webhook-signature', array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' ) );
	}

	/**
	 * @param list<string>                                                   $retained_headers
	 * @param (callable(SignedWebhookVerification, string, string): bool)|null $authorize
	 * @param (callable(string, string): bool)|null                          $target_matches
	 */
	private static function webhook_policy(
		string $scheme = WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
		string $signature_header = 'x-hub-signature-256',
		array $retained_headers = array( 'x-github-event', 'x-github-delivery', 'x-hub-signature-256' ),
		?callable $authorize = null,
		?callable $target_matches = null
	): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		$authorize_cb      = null !== $authorize ? Closure::fromCallable( $authorize ) : null;
		$target_matches_cb = null !== $target_matches ? Closure::fromCallable( $target_matches ) : null;

		return new class( $scheme, $signature_header, $retained_headers, $authorize_cb, $target_matches_cb ) implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
			/** @param list<string> $retained_headers */
			public function __construct(
				private string $scheme,
				private string $signature_header,
				private array $retained_headers,
				private ?Closure $authorize,
				private ?Closure $target_matches
			) {
			}

			public function get_provider(): ProviderCode {
				return ProviderCode::parse( 'gh' );
			}

			public function get_retained_headers(): array {
				return $this->retained_headers;
			}

			public function get_signature_header(): string {
				return $this->signature_header;
			}

			public function get_verification_scheme(): string {
				return $this->scheme;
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

			public function authorize_webhook( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
				if ( null !== $this->authorize ) {
					return (bool) ( $this->authorize )( $verification, $repository_authority_id, $repository );
				}
				foreach ( $verification->get_profiles() as $profile ) {
					if ( 'repository' === $profile['scope'] && $profile['authority_id'] === $repository_authority_id && $profile['target'] === $repository ) {
						return true;
					}
				}

				return false;
			}

			public function repository_target_matches( string $target, string $repository_locator ): bool {
				return null !== $this->target_matches
					? (bool) ( $this->target_matches )( $target, $repository_locator )
					: 0 === strcasecmp( $target, $repository_locator );
			}

			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );

				return null;
			}
		};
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

	private static function set_error_reporting_level( int $level ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Enable native warning disclosure in the isolated subprocess.
		error_reporting( $level );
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
