<?php
/**
 * Unit tests for inbound webhook intake, authentication, and log/warning isolation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Webhook;

use PHPUnit\Framework\TestCase;
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\BoosterGitHubProvider\V1\WebhookNormalizer as GitHubWebhookNormalizer;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy as GitHubWebhookPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookProcessor;
use RAN\Webhook\SignedWebhookVerifier;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\Support\OptionsLeaseDatabase;
use Throwable;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class WebhookProcessorTest extends TestCase {

	public const WEBHOOK_SECRET = 'processor-test-webhook-secret-0001';

	public function test_unknown_and_unsupported_providers_fail_closed(): void {
		$request_calls = 0;
		$request       = static function () use ( &$request_calls ): array {
			++$request_calls;

			return array(
				'body'    => '{}',
				'headers' => array(),
			);
		};
		$processor     = $this->processor( new ProviderRegistry(), new WebhookProcessorCoordinator() );

		self::assertSame( 404, $processor->handle( 'bb', $request )->get_status() );

		$metadata_only = new class() implements RepositoryProvider {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}
		};
		$processor     = $this->processor(
			new ProviderRegistry( array( $metadata_only ) ),
			new WebhookProcessorCoordinator()
		);

		self::assertSame( 404, $processor->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, $request_calls );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'callback_failure_provider' )]
	public function test_callback_failure_reports_current_availability( Throwable $failure, int $expected ): void {
		$registry = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe() ) ) );
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'webhook_materials' );
		$spy       = new WebhookProcessorCoordinatorSpy();
		$processor = new WebhookProcessor( $registry, new WebhookProcessorCoordinator( null, $spy ), new SignedWebhookVerifier( $secrets ) );
		$response  = $processor->handle(
			'gh',
			static function () use ( $failure ): array {
				throw $failure;
			}
		);
		self::assertSame( $expected, $response->get_status() );
		self::assertSame( 0, $spy->calls );
	}

	/** @return iterable<string,array{Throwable,int}> */
	public static function callback_failure_provider(): iterable {
		yield 'invalid-input' => array( new \InvalidArgumentException( 'test' ), 400 );
		yield 'unknown-provider' => array( \RAN\RepositoryProvider\UnknownProvider::for_code(), 404 );
		yield 'unsupported-capability' => array( \RAN\RepositoryProvider\UnsupportedProviderCapability::for_provider(), 404 );
	}

	public function test_provider_exceptions_never_reach_the_response(): void {
		$provider  = new WebhookProcessorProvider(
			static function (): WebhookEnvelope {
				throw new \RuntimeException( 'secret-canary body-canary token-canary' );
			}
		);
		$processor = $this->processor(
			new ProviderRegistry( array( $provider ) ),
			new WebhookProcessorCoordinator()
		);

		$response = $processor->handle( 'gh', $this->request( 'body-canary', $this->signed_headers( 'body-canary' ) ) );
		$data     = implode( ' ', array_map( 'strval', $response->get_data() ) );

		self::assertSame( 500, $response->get_status() );
		self::assertStringNotContainsString( 'secret-canary', $data );
		self::assertStringNotContainsString( 'body-canary', $data );
		self::assertStringNotContainsString( 'token-canary', $data );
	}

	public function test_provider_rejection_messages_are_mapped_at_the_trusted_edge(): void {
		$provider  = new WebhookProcessorProvider(
			static function (): WebhookEnvelope {
				throw new WebhookRejected( 403, 'secret-canary token-canary' );
			}
		);
		$processor = $this->processor(
			new ProviderRegistry( array( $provider ) ),
			new WebhookProcessorCoordinator()
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );
		$data     = implode( ' ', array_map( 'strval', $response->get_data() ) );

		self::assertSame( 401, $response->get_status() );
		self::assertSame( 'Webhook authentication failed.', $response->get_data()['message'] );
		self::assertStringNotContainsString( 'secret-canary', $data );
		self::assertStringNotContainsString( 'token-canary', $data );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'rejection_status_provider' )]
	public function test_provider_rejections_return_only_fixed_data( int $status, int $expected, string $message ): void {
		$body      = 'synthetic body for webhook';
		$profile   = 'synthetic-matched-profile';
		$failure   = 'synthetic-failure-alpha';
		$provider  = new WebhookProcessorProvider(
			static function ( WebhookRequest $request ) use ( $status, &$failure, $profile ): WebhookEnvelope {
				self::assertSame( $profile, $request->require_verification()->get_profiles()[0]['id'] );
				throw new WebhookRejected( $status, $failure );
			}
		);
		$processor = $this->processor(
			new ProviderRegistry( array( $provider ) ),
			new WebhookProcessorCoordinator(),
			array(
				$profile => array(
					'scope'        => 'owner',
					'target'       => 'synthetic-target',
					'authority_id' => '',
					'secret'       => self::WEBHOOK_SECRET,
				),
			)
		);
		$directory = sys_get_temp_dir() . '/ran-webhook-rejection-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$now     = time();
		$capture = new \RAN\Logging\TemporaryDebugCapture(
			$directory . '/secrets.json',
			static function () use ( &$now ): int {
				// Every clock read advances enough that duplicate emissions cannot hide behind sampling.
				$now += 5;
				return $now;
			}
		);
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			self::assertTrue( \RAN\Logging\BoosterLogger::log( 'capture control' ) );
			foreach ( array( 'synthetic-failure-alpha', 'synthetic-failure-beta ' . self::WEBHOOK_SECRET . ' ' . hash( 'sha256', $body ) . ' https://fake:password@example.invalid/' ) as $failure ) {
				$capture->start();
				$now     += 5;
				$response = $processor->handle( 'gh', $this->request( $body, $this->signed_headers( $body ) ) );
				self::assertSame( $expected, $response->get_status() );
				self::assertSame( array( 'message' => $message ), $response->get_data() );
				self::assertSame( array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"rejected"}' ), array_column( $capture->snapshot()['entries'], 'line' ) );
			}
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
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
		$body                          = 'synthetic-profile-text https://fake-user:fake-password@example.invalid/';
		$digest                        = hash( 'sha256', $body );
		$details                       = self::WEBHOOK_SECRET . ' ' . $body . ' ' . $digest;
		$registry                      = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe() ) ) );
		$processor                     = $this->processor(
			$registry,
			new WebhookProcessorCoordinator(),
			array(
				'synthetic-profile-text' => array(
					'scope'        => 'owner',
					'target'       => 'synthetic-profile-text',
					'authority_id' => '',
					'secret'       => self::WEBHOOK_SECRET,
				),
			)
		);
		$request                       = $this->request( $body, $this->signed_headers( $body ) );
		$cases                         = array(
			'unknown provider'  => array( static fn () => $processor->handle( 'bb', $request ), 404, 'Webhook provider not found.' ),
			'invalid provider'  => array( static fn () => $processor->handle( 'INVALID!', $request ), 404, 'Webhook provider not found.' ),
			'invalid input'     => array(
				static fn () => $processor->handle(
					'gh',
					static function () use ( $details ): array {
						throw new \InvalidArgumentException( $details );
					}
				),
				400,
				'Invalid webhook request.',
			),
			'provider failure'  => array(
				static fn () => $processor->handle(
					'gh',
					static function () use ( $details ): array {
						throw new RuntimeException( $details );
					}
				),
				500,
				'Webhook processing failed.',
			),
			'configured ref'    => array(
				static fn () => $processor->handle(
					'gh',
					static function (): array {
						throw new \RAN\Deployment\CredentialShapedRef();
					}
				),
				400,
				'Invalid webhook request.',
			),
			'bad signature'     => array( fn () => $processor->handle( 'gh', $this->request( $body, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) ), 401, 'Webhook authentication failed.' ),
			'oversized body'    => array( fn () => $processor->handle( 'gh', $this->request( $body . str_repeat( 'x', 524289 ), array() ) ), 413, 'Webhook request is too large.' ),
			'ambiguous headers' => array( fn () => $processor->handle( 'gh', $this->request( $body, array( 'X-GitHub-Event' => array( 'push', 'ping' ) ) ) ), 400, 'Invalid webhook request.' ),
		);
		$event                         = new PushEvent( ProviderCode::parse( 'gh' ), 'other/repository', 'other-id', 'main', str_repeat( 'a', 40 ), 'delivery-one' );
		$denied                        = $this->processor( new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $event ) ) ) ), new WebhookProcessorCoordinator() );
		$cases['authorization denied'] = array( static fn () => $denied->handle( 'gh', $request ), 401, 'Webhook authentication failed.' );
		$events                        = array_fill( 0, 33, $event );
		$fanout                        = $this->processor( new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( ...$events ) ) ) ), new WebhookProcessorCoordinator() );
		$cases['excess fan-out']       = array( static fn () => $fanout->handle( 'gh', $request ), 400, 'Invalid webhook request.' );
		foreach ( array(
			array( DeploymentStorageFailure::delivery_conflict(), 409, 'Webhook delivery conflict.' ),
			array( DeploymentStorageFailure::unsupported_database(), 503, 'Webhook processing is temporarily unavailable.' ),
			array( DeploymentStorageFailure::capacity_exhausted(), 503, 'Webhook processing is temporarily unavailable.' ),
			array( DeploymentStorageFailure::unavailable(), 500, 'Webhook processing failed.' ),
			array( new RuntimeException( $details ), 500, 'Webhook processing failed.' ),
		) as $index => $failure_case ) {
			$event_processor              = $this->event_processor( new WebhookProcessorCoordinator( null, null, $failure_case[0] ) );
			$cases[ 'storage ' . $index ] = array( static fn () => $event_processor->handle( 'gh', $request ), $failure_case[1], $failure_case[2] );
		}
		$cases['signature_missing']   = array( fn () => $processor->handle( 'gh', $this->request( $body, array() ) ), 401, 'Webhook authentication failed.' );
		$cases['signature_malformed'] = array( fn () => $processor->handle( 'gh', $this->request( $body, array( 'X-Hub-Signature-256' => $details ) ) ), 401, 'Webhook authentication failed.' );
		foreach ( array(
			'profiles_missing' => array(),
			'secret_invalid'   => array(
				'private-profile' => array(
					'scope'        => 'owner',
					'target'       => 'owner',
					'authority_id' => '',
					'secret'       => 'short',
				),
			),
		) as $reason => $materials ) {
			$invalid          = $this->processor( new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe() ) ) ), new WebhookProcessorCoordinator(), $materials );
			$cases[ $reason ] = array( static fn () => $invalid->handle( 'gh', $request ), 401, 'Webhook authentication failed.' );
		}

		foreach ( array_merge( array( null, 'unknown', "ignored_ref\n" ), WebhookRejected::REASONS ) as $reason ) {
			$ignored                                        = $this->processor( new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::ignored( $reason ) ) ) ), new WebhookProcessorCoordinator() );
			$cases[ 'ignored:' . ( $reason ?? 'legacy' ) ]  = array( static fn () => $ignored->handle( 'gh', $request ), 202, 'Webhook accepted.' );
			$rejected                                       = $this->processor(
				new ProviderRegistry(
					array(
						new WebhookProcessorProvider(
							static function () use ( $reason, $details ): WebhookEnvelope {
										throw new WebhookRejected( 400, $details, $reason );
							}
						),
					)
				),
				new WebhookProcessorCoordinator()
			);
			$unavailable                                    = 'secret_store_unavailable' === $reason;
			$cases[ 'rejected:' . ( $reason ?? 'legacy' ) ] = array( static fn () => $rejected->handle( 'gh', $request ), $unavailable ? 503 : 400, $unavailable ? 'Webhook processing is temporarily unavailable.' : 'Invalid webhook request.' );
		}
		$cases['verified probe'] = array( static fn () => $processor->handle( 'gh', $request ), 200, 'Webhook verified.' );

		$directory = sys_get_temp_dir() . '/ran-webhook-boundaries-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$now     = time();
		$capture = new \RAN\Logging\TemporaryDebugCapture(
			$directory . '/secrets.json',
			static function () use ( &$now ): int {
				// Every clock read advances enough that duplicate emissions cannot hide behind sampling.
				$now += 5;
				return $now;
			}
		);
		$capture->start();
		$previous_error_log = ini_get( 'error_log' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Route direct PHP logs to the isolated fixture and restore the setting.
		self::assertNotFalse( ini_set( 'error_log', $directory . '/php.log' ) );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Positive control for the isolated direct PHP log.
		error_log( 'synthetic-direct-log-control' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the isolated direct PHP log.
		$direct_baseline = file_get_contents( $directory . '/php.log' );
		self::assertIsString( $direct_baseline );
		self::assertStringContainsString( 'synthetic-direct-log-control', $direct_baseline );
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			self::assertTrue( \RAN\Logging\BoosterLogger::log( 'capture control' ) );
			self::assertTrue( \RAN\Logging\BoosterLogger::capture_webhook( 'rejected' ) );
			self::assertTrue( \RAN\Logging\BoosterLogger::capture_webhook( 'rejected' ) );
			self::assertCount( 3, $capture->snapshot()['entries'] );
			foreach ( $cases as $label => [ $invoke, $status, $message ] ) {
				$capture->start();
				self::assertTrue( \RAN\Logging\BoosterLogger::log( 'capture control' ) );
				$now     += 5;
				$response = $invoke();
				self::assertSame( $status, $response->get_status(), $label );
				self::assertSame( array( 'message' => $message ), $response->get_data(), $label );
				$reason = array(
					'bad signature'        => 'signature_mismatch',
					'oversized body'       => 'request_too_large',
					'authorization denied' => 'scope_mismatch',
					'excess fan-out'       => 'event_fanout_exceeded',
					'unknown provider'     => 'provider_not_found',
					'invalid provider'     => 'provider_not_found',
					'invalid input'        => 'invalid_request',
					'configured ref'       => 'configured_ref_refused',
					'ambiguous headers'    => 'invalid_request',
					'provider failure'     => 'processing_failure',
					'storage 0'            => 'delivery_conflict',
					'storage 1'            => 'database_unsupported',
					'storage 2'            => 'capacity_exhausted',
					'storage 3'            => 'storage_failure',
					'storage 4'            => 'processing_failure',
					'verified probe'       => 'probe_verified',
				)[ $label ] ?? null;
				if ( in_array( $label, WebhookRejected::REASONS, true ) ) {
					$reason = $label;
				}
				foreach ( array( 'ignored:', 'rejected:' ) as $prefix ) {
					if ( str_starts_with( $label, $prefix ) ) {
						$carried = substr( $label, strlen( $prefix ) );
						$reason  = in_array( $carried, WebhookRejected::REASONS, true ) ? $carried : rtrim( $prefix, ':' );
					}
				}
				$lines = array( '[ran-booster] capture control []' );
				if ( null !== $reason ) {
					$lines[] = '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"' . $reason . '"}';
				}
				self::assertSame( $lines, array_column( $capture->snapshot()['entries'], 'line' ), $label );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the isolated direct PHP log.
				self::assertSame( $direct_baseline, file_get_contents( $directory . '/php.log' ), $label );
			}
		} finally {
			if ( is_string( $previous_error_log ) ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the original PHP log destination after the fixture.
				ini_set( 'error_log', $previous_error_log );
			}
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock', '/php.log' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function capture_storage_failures(): iterable {
		yield 'lock open warning' => array( false );
		yield 'missing capture directory after lock' => array( true );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'capture_storage_failures' )]
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_capture_storage_warnings_cannot_escape_into_the_webhook_response_or_php_log( bool $temporary_file_failure ): void {
		define( 'WP_DEBUG_LOG', true );
		$directory = sys_get_temp_dir() . '/ran-webhook-warning-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private capture fixture owned by this subprocess.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture_directory = $directory . '/capture';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Keep the real direct log outside the directory moved by the storage-race fixture.
		self::assertTrue( mkdir( $capture_directory, 0700 ) );
		/** @var bool $armed The clock reads this shared flag after start() returns and the test arms the failure. */
		$armed   = false;
		$capture = new \RAN\Logging\TemporaryDebugCapture(
			$capture_directory . '/secrets.json',
			static function () use ( &$armed, $capture_directory ): int {
				if ( $armed && is_dir( $capture_directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Remove the real temporary-file directory only after append has acquired and read the existing capture under its lock.
					self::assertTrue( rename( $capture_directory, $capture_directory . '.moved' ) );
				}
				return time();
			}
		);
		$capture->start();
		$armed           = $temporary_file_failure;
		$restore_capture = static function () use ( $capture_directory ): void {
			if ( is_dir( $capture_directory . '.moved' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore only the exact fixture directory moved by the clock-controlled storage race.
				self::assertTrue( rename( $capture_directory . '.moved', $capture_directory ) );
			}
		};
		$capture_file    = $capture_directory . '/ran-booster-debug.php';
		if ( ! $temporary_file_failure ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the capture file read-only so fopen emits a real PHP warning during append.
			self::assertTrue( chmod( $capture_file, 0400 ) );
		}
		$settings = array();
		foreach ( array(
			'error_log'      => $directory . '/php.log',
			'log_errors'     => '1',
			'display_errors' => '1',
			'html_errors'    => '0',
		) as $key => $value ) {
			$settings[ $key ] = ini_get( $key );
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Separate subprocess owns and restores its diagnostic settings.
			self::assertNotFalse( ini_set( $key, $value ) );
		}
		$diagnostics = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Enable real native warning disclosure in the isolated subprocess as the negative control.
		$reporting = error_reporting( E_ALL );
		$previous  = static function ( int $severity ) use ( &$diagnostics ): bool {
			$diagnostics[] = $severity;
			return false;
		};
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Forward native warnings to PHP and test restoration of the prior handler.
		set_error_handler( $previous, E_WARNING | E_NOTICE );
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Positive direct-log control before testing byte-for-byte silence.
			error_log( 'synthetic-warning-log-control' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect only the private direct PHP log.
			$baseline = file_get_contents( $directory . '/php.log' );
			self::assertIsString( $baseline );
			self::assertStringContainsString( 'synthetic-warning-log-control', $baseline );
			if ( ! $temporary_file_failure ) {
				self::assertFalse( \RAN\Logging\BoosterLogger::capture_webhook( 'signature_missing' ) );
			}
			$processor = $this->processor(
				new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe() ) ) ),
				new WebhookProcessorCoordinator()
			);
			ob_start();
			try {
				$response = $processor->handle( 'gh', $this->request( '{}', array() ) );
			} finally {
				$output = ob_get_clean();
				$restore_capture();
			}
			self::assertSame( 401, $response->get_status() );
			self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $response->get_data() );
			self::assertSame( '', $output );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native storage warnings must leave the direct log bytes unchanged.
			self::assertSame( $baseline, file_get_contents( $directory . '/php.log' ) );
			self::assertSame( array(), $diagnostics );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Inspect the restored handler without changing the handler stack depth.
			self::assertSame( $previous, set_error_handler( $previous, E_WARNING | E_NOTICE ) );
			restore_error_handler();
			ob_start();
			try {
				self::assertTrue( \RAN\Logging\BoosterLogger::log( 'ordinary storage warning control' ) );
			} finally {
				$ordinary_output = ob_get_clean();
				$restore_capture();
			}
			// TemporaryDebugCapture suppresses path-bearing fopen warnings and missing-directory fallbacks,
			// so ordinary BoosterLogger::log() still logs the message without disclosing capture paths.
			self::assertSame( array(), $diagnostics );
			self::assertSame( '', $ordinary_output );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect direct PHP logging after the ordinary control call.
			$ordinary_log = file_get_contents( $directory . '/php.log' );
			self::assertIsString( $ordinary_log );
			self::assertStringNotContainsString( $capture_directory, $ordinary_log );
			self::assertStringContainsString( 'ordinary storage warning control', $ordinary_log );
		} finally {
			$restore_capture();
			restore_error_handler();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Restore the subprocess's original reporting mask.
			error_reporting( $reporting );
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( $settings as $key => $value ) {
				if ( is_string( $value ) ) {
					// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the subprocess diagnostic settings.
					ini_set( $key, $value );
				}
			}
			if ( is_file( $capture_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore write permission before cleanup.
				chmod( $capture_file, 0600 );
			}
			foreach ( array( '/capture/ran-booster-debug.php', '/php.log' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this subprocess's capture and direct log fixtures.
				unlink( $directory . $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty owned capture directory after restoring its original path.
			rmdir( $capture_directory );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- All fixture files have been removed.
			rmdir( $directory );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function wordpress_debug_modes(): iterable {
		yield 'enabled' => array( true );
		yield 'disabled' => array( false );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'wordpress_debug_modes' )]
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_intake_capture_is_private_with_wordpress_debug_log_in_either_mode( bool $enabled ): void {
		define( 'WP_DEBUG_LOG', $enabled );
		$directory = sys_get_temp_dir() . '/ran-webhook-private-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This subprocess owns its private fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$now     = time();
		$capture = new \RAN\Logging\TemporaryDebugCapture(
			$directory . '/secrets.php',
			static function () use ( &$now ): int {
				$now += 5;
				return $now;
			}
		);
		$capture->start();
		$previous_log = ini_get( 'error_log' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Isolate and restore the native log for this subprocess.
		self::assertNotFalse( ini_set( 'error_log', $directory . '/php.log' ) );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Prove the native log destination works.
		error_log( 'native-positive-control' );
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			self::assertTrue( \RAN\Logging\BoosterLogger::log( 'ordinary-positive-control' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only this subprocess's native log.
			$baseline = file_get_contents( $directory . '/php.log' );
			self::assertIsString( $baseline );
			self::assertStringContainsString( 'native-positive-control', $baseline );
			self::assertSame( $enabled, str_contains( $baseline, 'ordinary-positive-control' ) );
			self::assertCount( 1, $capture->snapshot()['entries'] );
			$capture->start();
			$processor = $this->event_processor( new WebhookProcessorCoordinator( null, null, DeploymentStorageFailure::delivery_conflict() ) );
			$body      = '{"private":"body-canary"}';
			$headers   = headers_list();
			ob_start();
			$response = $processor->handle( 'gh', $this->request( $body, $this->signed_headers( $body ) ) );
			$output   = ob_get_clean();
			self::assertSame( '', $output );
			self::assertSame( $headers, headers_list() );
			self::assertSame( 409, $response->get_status() );
			self::assertSame( array( 'message' => 'Webhook delivery conflict.' ), $response->get_data() );
			$entries = $capture->snapshot()['entries'];
			self::assertCount( 1, $entries );
			self::assertSame( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"delivery_conflict"}', $entries[0]['line'] );
			self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $entries[0]['at'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify no intake line reached the native log.
			self::assertSame( $baseline, file_get_contents( $directory . '/php.log' ) );
			$capture->start();
			$accepted = $this->event_processor( new WebhookProcessorCoordinator() )->handle( 'gh', $this->request( $body, $this->signed_headers( $body ) ) );
			self::assertSame( 202, $accepted->get_status() );
			self::assertSame( array(), $capture->snapshot()['entries'] );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			if ( is_string( $previous_log ) ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the native log destination.
				ini_set( 'error_log', $previous_log );
			}
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock', '/php.log' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the owned fixture files.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty owned directory.
			rmdir( $directory );
		}
	}

	public function test_probe_and_ignored_envelopes_do_not_invoke_the_intake(): void {
		$spy         = new WebhookProcessorCoordinatorSpy();
		$coordinator = new WebhookProcessorCoordinator( null, $spy );

		$probe = $this->processor(
			new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe() ) ) ),
			$coordinator
		);
		self::assertSame( 200, $probe->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) )->get_status() );

		$ignored = $this->processor(
			new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::ignored() ) ) ),
			$coordinator
		);
		self::assertSame( 202, $ignored->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) )->get_status() );
		self::assertSame( 0, $spy->calls );
	}

	public function test_accepted_admission_returns_only_the_safe_receipt(): void {
		$correlation_id = str_repeat( 'a', 32 );
		$body           = '{"secret-canary":"raw-body-canary"}';
		$processor      = $this->event_processor(
			new WebhookProcessorCoordinator( self::admission_result( 'accepted', $correlation_id, 1, 'scheduled' ) )
		);

		$response = $processor->handle( 'gh', $this->request( $body, $this->signed_headers( $body ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
		$rendered = implode( ' ', array_map( 'strval', $response->get_data() ) );
		self::assertStringNotContainsString( 'secret-canary', $rendered );
		self::assertStringNotContainsString( 'raw-body-canary', $rendered );
		self::assertStringNotContainsString( self::WEBHOOK_SECRET, $rendered );
	}

	public function test_exact_duplicate_admission_returns202_without_replaying_deployment(): void {
		$correlation_id = str_repeat( 'b', 32 );
		$spy            = new WebhookProcessorCoordinatorSpy();
		$processor      = $this->event_processor(
			new WebhookProcessorCoordinator( self::admission_result( 'duplicate', $correlation_id, 1, 'already_scheduled' ), $spy )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
		self::assertSame( 1, $spy->calls );
	}

	public function test_conflicting_delivery_returns409(): void {
		$processor = $this->event_processor(
			new WebhookProcessorCoordinator( null, null, DeploymentStorageFailure::delivery_conflict() )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 409, $response->get_status() );
		self::assertSame( 'Webhook delivery conflict.', $response->get_data()['message'] );
		self::assertArrayNotHasKey( 'status', $response->get_data() );
	}

	public function test_unsupported_database_returns_retry_safe_unavailable_response(): void {
		$processor = $this->event_processor(
			new WebhookProcessorCoordinator( null, null, DeploymentStorageFailure::unsupported_database() )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 503, $response->get_status() );
		self::assertSame( 'Webhook processing is temporarily unavailable.', $response->get_data()['message'] );
		self::assertArrayNotHasKey( 'status', $response->get_data() );
	}

	public function test_exhausted_attempt_capacity_returns_retry_safe_unavailable_response(): void {
		$processor = $this->event_processor(
			new WebhookProcessorCoordinator( null, null, DeploymentStorageFailure::capacity_exhausted() )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 503, $response->get_status() );
		self::assertSame( 'Webhook processing is temporarily unavailable.', $response->get_data()['message'] );
		self::assertArrayNotHasKey( 'status', $response->get_data() );
	}

	public function test_processor_reauthorizes_every_normalized_event_before_intake(): void {
		$event     = new PushEvent( ProviderCode::parse( 'gh' ), 'other/repository', 'other-id', 'main', str_repeat( 'a', 40 ), 'delivery-one' );
		$spy       = new WebhookProcessorCoordinatorSpy();
		$processor = $this->processor(
			new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $event ) ) ) ),
			new WebhookProcessorCoordinator( null, $spy ),
			array(
				'allowed-profile' => array(
					'scope'        => 'repository',
					'target'       => 'owner/repository',
					'authority_id' => 'allowed-id',
					'secret'       => self::WEBHOOK_SECRET,
				),
			)
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 401, $response->get_status() );
		self::assertSame( 0, $spy->calls );
	}

	public function test_only_operator_fixable_refusals_are_recorded_and_only_an_unreadable_store_answers503(): void {
		$profile = static fn ( string $secret, string $scope = 'owner', string $target = 'owner' ): array => array(
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => '',
			'secret'       => $secret,
		);
		$event   = new PushEvent( ProviderCode::parse( 'gh' ), 'other/repository', 'other-id', 'main', str_repeat( 'a', 40 ), 'delivery-one' );
		$signed  = $this->signed_headers( '{}' );
		$cases   = array(
			'secret_store_unavailable' => array( null, $signed, 503, 'Webhook processing is temporarily unavailable.', true ),
			'profile_invalid'          => array( array( '' => $profile( self::WEBHOOK_SECRET ) ), $signed, 401, 'Webhook authentication failed.', true ),
			'secret_invalid'           => array( array( 'short' => $profile( 'too-short' ) ), $signed, 401, 'Webhook authentication failed.', true ),
			'profiles_missing'         => array( array(), $signed, 401, 'Webhook authentication failed.', false ),
			'signature_mismatch'       => array( array( 'ok' => $profile( self::WEBHOOK_SECRET ) ), array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ), 401, 'Webhook authentication failed.', false ),
			'signature_missing'        => array( array( 'ok' => $profile( self::WEBHOOK_SECRET ) ), array(), 401, 'Webhook authentication failed.', false ),
			'signature_malformed'      => array( array( 'ok' => $profile( self::WEBHOOK_SECRET ) ), array( 'X-Hub-Signature-256' => 'sha256=xyz' ), 401, 'Webhook authentication failed.', false ),
			'scope_mismatch'           => array( array( 'ok' => $profile( self::WEBHOOK_SECRET, 'repository', 'owner/repository' ) ), $signed, 401, 'Webhook authentication failed.', false ),
		);
		foreach ( $cases as $reason => list( $materials, $headers, $status, $message, $recorded ) ) {
			$registry    = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $event ) ) ) );
			$spy         = new WebhookProcessorCoordinatorSpy();
			$coordinator = new WebhookProcessorCoordinator( null, $spy );
			if ( null === $materials ) {
				$secrets = $this->createStub( SecretsFile::class );
				$secrets->method( 'webhook_materials' )->willThrowException( new RuntimeException( 'secret-canary' ) );
				$processor = new WebhookProcessor( $registry, $coordinator, new SignedWebhookVerifier( $secrets ) );
			} else {
				$processor = $this->processor( $registry, $coordinator, $materials );
			}

			$response = $processor->handle( 'gh', $this->request( '{}', $headers ) );

			self::assertSame( array( $status, array( 'message' => $message ) ), array( $response->get_status(), $response->get_data() ), $reason );
			self::assertSame( $recorded ? array( array( 'gh', $reason ) ) : array(), $spy->rejected, $reason );
			self::assertSame( 0, $spy->calls, $reason );
		}
	}

	public function test_unavailable_runner_does_not_reject_an_already_accepted_delivery(): void {
		$processor = $this->event_processor(
			new WebhookProcessorCoordinator( self::admission_result( 'accepted', str_repeat( 'd', 32 ), 1, 'unavailable' ) )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
	}

	public function test_no_targets_are_accepted_without_a_worker_wakeup(): void {
		$processor = $this->event_processor(
			new WebhookProcessorCoordinator( self::admission_result( 'accepted', str_repeat( 'e', 32 ), 0, 'not_required' ) )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
	}

	public function test_zero_target_replay_returns202_without_a_worker_wakeup(): void {
		$correlation_id = str_repeat( 'f', 32 );
		$processor      = $this->event_processor(
			new WebhookProcessorCoordinator( self::admission_result( 'duplicate', $correlation_id, 0, 'not_required' ) )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
	}

	public function test_database_throwable_maps_to_generic500_without_leaking_details(): void {
		$processor = $this->event_processor(
			new WebhookProcessorCoordinator( null, null, new RuntimeException( 'db-canary secret-canary raw-body-canary' ) )
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );
		$rendered = implode( ' ', array_map( 'strval', $response->get_data() ) );

		self::assertSame( 500, $response->get_status() );
		self::assertSame( 'Webhook processing failed.', $response->get_data()['message'] );
		self::assertStringNotContainsString( 'db-canary', $rendered );
		self::assertStringNotContainsString( 'secret-canary', $rendered );
		self::assertStringNotContainsString( 'raw-body-canary', $rendered );
	}

	public function test_ambiguous_retained_headers_are_rejected_safely(): void {
		$processor = $this->processor(
			new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::ignored() ) ) ),
			new WebhookProcessorCoordinator()
		);

		$response = $processor->handle(
			'gh',
			$this->request( '{}', array( 'X-GitHub-Event' => array( 'push', 'ping' ) ) )
		);

		self::assertSame( 400, $response->get_status() );
	}

	public function test_false_signature_stops_before_normalization_and_intake(): void {
		$normalizer_calls = 0;
		$spy              = new WebhookProcessorCoordinatorSpy();
		$materials        = array();
		foreach ( range( 1, 16 ) as $index ) {
			$materials[ 'profile-' . $index ] = array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => sprintf( 'processor-test-webhook-secret-%04d', $index ),
			);
		}
		$processor = $this->processor(
			new ProviderRegistry(
				array(
					new WebhookProcessorProvider(
						static function () use ( &$normalizer_calls ): WebhookEnvelope {
							++$normalizer_calls;

							return WebhookEnvelope::ignored();
						}
					),
				)
			),
			new WebhookProcessorCoordinator( null, $spy ),
			$materials
		);

		$response = $processor->handle(
			'gh',
			$this->request( '{}', array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) )
		);

		self::assertSame( 401, $response->get_status() );
		self::assertSame( 0, $normalizer_calls );
		self::assertSame( 0, $spy->calls );
	}

	public function test_oversized_git_hub_request_does_not_load_secrets_or_invoke_intake(): void {
		$secrets     = new class() extends SecretsFile {
			public int $calls = 0;

			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array() );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_materials retains the production method contract; these inputs do not affect this controlled result.
			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider, $intake );
				++$this->calls;

				return array();
			}
		};
		$normalizer  = new GitHubWebhookNormalizer( new EmptyAuthenticatedWebhookDeliveryEvidenceReader() );
		$spy         = new WebhookProcessorCoordinatorSpy();
		$coordinator = new WebhookProcessorCoordinator( null, $spy );
		$state_store = $this->state_store();
		$registry    = new ProviderRegistry(
			array(
				new WebhookProcessorProvider(
					static fn ( WebhookRequest $request ): WebhookEnvelope => $normalizer->normalize_webhook( $request )
				),
			)
		);
		$processor   = new WebhookProcessor(
			$registry,
			$coordinator,
			new SignedWebhookVerifier( $secrets ),
			$state_store['store']
		);

		$response = $processor->handle( 'gh', $this->request( str_repeat( 'x', 524289 ), array() ) );

		self::assertSame( 413, $response->get_status() );
		self::assertSame( 'Webhook request is too large.', $response->get_data()['message'] );
		self::assertSame( 0, $secrets->calls );
		self::assertSame( 0, $spy->calls );
		self::assertSame( array(), $spy->rejected );
		self::assertSame( 1, ( $state_store['writes'] )() );
		self::assertSame( 'request_too_large', $state_store['store']->find_rejection( 'gh' )['reason'] ?? null );

		// A signed delivery at the exact 512 KiB (524288-byte) cap is accepted without triggering 413.
		$at_limit_body      = str_repeat( 'a', 524288 );
		$at_limit_processor = $this->processor(
			new ProviderRegistry(
				array(
					new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe() ),
				)
			),
			new WebhookProcessorCoordinator( null, $spy )
		);
		$at_limit_response  = $at_limit_processor->handle( 'gh', $this->request( $at_limit_body, $this->signed_headers( $at_limit_body ) ) );

		self::assertSame( 200, $at_limit_response->get_status() );
		self::assertSame( 'Webhook verified.', $at_limit_response->get_data()['message'] );
	}

	public function test_normalized_event_fan_out_is_bounded_before_intake(): void {
		$events = array();
		foreach ( range( 1, 33 ) as $index ) {
			$events[] = new PushEvent(
				ProviderCode::parse( 'gh' ),
				'owner/example',
				'4001',
				'branch-' . $index,
				str_repeat( 'a', 40 ),
				'delivery-one'
			);
		}
		$spy         = new WebhookProcessorCoordinatorSpy();
		$coordinator = new WebhookProcessorCoordinator( null, $spy );
		$processor   = $this->processor(
			new ProviderRegistry(
				array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( ...$events ) ) )
			),
			$coordinator
		);

		$response = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 0, $spy->calls );
		$within_limit = array_slice( $events, 0, 32 );
		$processor    = $this->processor(
			new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( ...$within_limit ) ) ) ),
			$coordinator
		);
		$response     = $processor->handle( 'gh', $this->request( '{}', $this->signed_headers( '{}' ) ) );
		self::assertSame( 202, $response->get_status() );
		self::assertSame( 1, $spy->calls );
		self::assertCount( 32, $spy->events );
	}

	public function test_intake_receives_only_events_and_body_digest(): void {
		$body        = '{"body-canary":"must-not-cross-intake"}';
		$secret      = self::WEBHOOK_SECRET;
		$event       = new PushEvent(
			ProviderCode::parse( 'gh' ),
			'owner/example',
			'4001',
			'main',
			str_repeat( 'a', 40 ),
			'delivery-one'
		);
		$spy         = new WebhookProcessorCoordinatorSpy();
		$coordinator = new WebhookProcessorCoordinator( null, $spy );
		$materials   = array(
			'zeta-profile'  => array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => $secret,
			),
			'alpha-profile' => array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => $secret,
			),
		);
		$processor   = $this->processor(
			new ProviderRegistry(
				array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $event ) ) )
			),
			$coordinator,
			$materials
		);

		$response = $processor->handle( 'gh', $this->request( $body, $this->signed_headers( $body ) ) );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( 1, $spy->calls );
		self::assertSame( hash( 'sha256', $body ), $spy->authenticated_body_digest );
		self::assertSame( array( $event ), $spy->events );
		$captured = implode(
			'|',
			array_merge( $event->to_array(), array( $spy->authenticated_body_digest ) )
		);
		self::assertStringNotContainsString( $body, $captured );
		self::assertStringNotContainsString( $secret, $captured );
		self::assertStringNotContainsString( 'X-Hub-Signature-256', $captured );
	}

	/**
	 * @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>|null $materials
	 * @param list<array{provider?: string, repository_id: string, repository: string, type?: 'plugin'|'theme'}> $managed_repositories
	 */
	private function processor(
		ProviderRegistry $registry,
		DeploymentCoordinator $coordinator,
		?array $materials = null,
		?WebhookStateStore $state = null,
		array $managed_repositories = array(),
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): WebhookProcessor {
		$secrets = new class($materials) extends SecretsFile {
			/** @var array<string, array{scope: string, target: string, authority_id: string, secret: string}> */
			private array $materials;

			/** @param array<string, array{scope: string, target: string, authority_id: string, secret: string}>|null $materials */
			public function __construct( ?array $materials = null ) {
				parent::__construct( '/unused/processor-secrets.php', array() );
				$this->materials = $materials ?? array(
					'test-profile' => array(
						'scope'        => 'owner',
						'target'       => 'owner',
						'authority_id' => '',
						'secret'       => WebhookProcessorTest::WEBHOOK_SECRET,
					),
				);
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_materials retains the production method contract; these inputs do not affect this controlled result.
			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider, $intake );
				return $this->materials;
			}
		};

		if ( array() !== $managed_repositories ) {
			$plugin_packages = array();
			$theme_packages  = array();
			foreach ( $managed_repositories as $index => $entry ) {
				$provider = $entry['provider'] ?? 'gh';
				$package  = $this->createStub( Package::class );
				$package->method( 'get_provider_code' )->willReturn( $provider );
				$package->method( 'get_provider_repository_id' )->willReturn( $entry['repository_id'] );
				$package->method( 'get_repository' )->willReturn(
					new ManagedRepository( $provider, $entry['repository'], $entry['repository_id'], 'main', false, null )
				);
				if ( 'theme' === ( $entry['type'] ?? 'plugin' ) ) {
					$theme_packages[ 'theme-' . $index ] = $package;
				} else {
					$plugin_packages[ 'plugin-' . $index . '/plugin.php' ] = $package;
				}
			}
			if ( null === $plugins ) {
				$plugins = $this->createStub( PluginRepository::class );
				$plugins->method( 'all_deployment_plugins' )->willReturn( $plugin_packages );
			}
			if ( null === $themes ) {
				$themes = $this->createStub( ThemeRepository::class );
				$themes->method( 'all_deployment_themes' )->willReturn( $theme_packages );
			}
		}

		return new WebhookProcessor( $registry, $coordinator, new SignedWebhookVerifier( $secrets ), $state, $plugins, $themes );
	}

	/**
	 * @param array<string, array<string, mixed>> $initial
	 * @return array{store: WebhookStateStore, get: \Closure(): array<string, array<string, mixed>>, writes: \Closure(): int}
	 */
	private function state_store( array $initial = array(), bool $succeed = true ): array {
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

	/** @param list<array{provider?: string, repository_id: string, repository: string}> $managed */
	private function event_processor( WebhookProcessorCoordinator $coordinator, ?WebhookStateStore $state = null, array $managed = array() ): WebhookProcessor {
		$event = new PushEvent(
			ProviderCode::parse( 'gh' ),
			'owner/example',
			'4001',
			'main',
			str_repeat( 'a', 40 ),
			'delivery-one'
		);

		return $this->processor(
			new ProviderRegistry(
				array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $event ) ) )
			),
			$coordinator,
			null,
			$state,
			$managed
		);
	}

	public function test_a_signed_delivery_records_passive_verification_for_booster_and_manual_hooks(): void {
		$body    = '{"zen":"Keep it logically awesome."}';
		$request = $this->request( $body, $this->signed_headers( $body ) );
		$probe   = static fn ( ?string $repository_id, ?string $repository = null ): ProviderRegistry => new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe( $repository_id, $repository ) ) ) );
		$managed = array(
			array(
				'repository_id' => '4001',
				'repository'    => 'owner/example',
			),
		);

		// Booster-created hook with secret provenance preserves secret fields while setting last_verified_at and last_verified_secret_id.
		$existing = $this->state_store(
			array(
				'gh:4001' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => null,
					'last_verified_secret_id' => null,
					'created_secret_id'       => 'wh_0123456789abcdef01234567',
					'created_secret_revision' => 2,
				),
			)
		);
		self::assertSame( 200, $this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), null, $existing['store'], $managed )->handle( 'gh', $request )->get_status() );
		$saved = $existing['store']->find( 'gh', '4001' );
		self::assertIsArray( $saved );
		self::assertIsString( $saved['last_verified_at'] );
		self::assertSame( 'test-profile', $saved['last_verified_secret_id'] );
		self::assertSame( 'wh_0123456789abcdef01234567', $saved['created_secret_id'] );
		self::assertSame( 2, $saved['created_secret_revision'] );
		self::assertSame( 1, ( $existing['writes'] )() );

		// Hand-made hook with no prior row also records passive last_verified_at and last_verified_secret_id on push.
		$manual = $this->state_store();
		self::assertSame( 202, $this->event_processor( new WebhookProcessorCoordinator(), $manual['store'], $managed )->handle( 'gh', $request )->get_status() );
		$manual_saved = $manual['store']->find( 'gh', '4001' );
		self::assertIsArray( $manual_saved );
		self::assertIsString( $manual_saved['last_verified_at'] );
		self::assertSame( 'test-profile', $manual_saved['last_verified_secret_id'] );
		self::assertNull( $manual_saved['created_secret_id'] );
		self::assertNull( $manual_saved['created_secret_revision'] );

		// When two secrets cover a repository (owner + repository), the verifying secret ID records whichever signed the delivery.
		$owner_secret = str_repeat( 'a', 40 );
		$repo_secret  = str_repeat( 'b', 40 );
		$materials    = array(
			'owner_profile' => array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => $owner_secret,
			),
			'repo_profile'  => array(
				'scope'        => 'repository',
				'target'       => 'owner/example',
				'authority_id' => '4001',
				'secret'       => $repo_secret,
			),
		);
		$event        = new PushEvent(
			ProviderCode::parse( 'gh' ),
			'owner/example',
			'4001',
			'main',
			str_repeat( 'a', 40 ),
			'delivery-two'
		);
		$event_reg    = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $event ) ) ) );

		$by_repo = $this->state_store();
		self::assertSame(
			202,
			$this->processor( $event_reg, new WebhookProcessorCoordinator(), $materials, $by_repo['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $repo_secret ) ) )
				->get_status()
		);
		self::assertSame( 'repo_profile', $by_repo['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

		$by_owner = $this->state_store();
		self::assertSame(
			202,
			$this->processor( $event_reg, new WebhookProcessorCoordinator(), $materials, $by_owner['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
				->get_status()
		);
		self::assertSame( 'owner_profile', $by_owner['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

		// Two covering secrets with identical bytes leave last_verified_secret_id null (ambiguous).
		$same_bytes = array(
			'owner_profile' => array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => $owner_secret,
			),
			'repo_profile'  => array(
				'scope'        => 'repository',
				'target'       => 'owner/example',
				'authority_id' => '4001',
				'secret'       => $owner_secret,
			),
		);
		$ambiguous  = $this->state_store();
		self::assertSame(
			202,
			$this->processor( $event_reg, new WebhookProcessorCoordinator(), $same_bytes, $ambiguous['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
				->get_status()
		);
		$ambiguous_saved = $ambiguous['store']->find( 'gh', '4001' );
		self::assertIsArray( $ambiguous_saved );
		self::assertIsString( $ambiguous_saved['last_verified_at'] );
		self::assertNull( $ambiguous_saved['last_verified_secret_id'] );

		// Two-secret ping disambiguation: distinct bytes record whichever secret signed the ping,
		// mismatched repository profiles with identical bytes are excluded, and ambiguous pings record null.
		$ping_by_repo = $this->state_store();
		self::assertSame(
			200,
			$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $materials, $ping_by_repo['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $repo_secret ) ) )
				->get_status()
		);
		self::assertSame( 'repo_profile', $ping_by_repo['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

		$ping_by_owner = $this->state_store();
		self::assertSame(
			200,
			$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $materials, $ping_by_owner['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
				->get_status()
		);
		self::assertSame( 'owner_profile', $ping_by_owner['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

		$other_repo_same_bytes = array(
			'other_repo_profile' => array(
				'scope'        => 'repository',
				'target'       => 'other/unrelated',
				'authority_id' => '9999',
				'secret'       => $owner_secret,
			),
			'owner_profile'      => array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => $owner_secret,
			),
		);
		$ping_filtered_repo    = $this->state_store();
		self::assertSame(
			200,
			$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $other_repo_same_bytes, $ping_filtered_repo['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
				->get_status()
		);
		self::assertSame( 'owner_profile', $ping_filtered_repo['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

		$ping_ambiguous = $this->state_store();
		self::assertSame(
			200,
			$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $same_bytes, $ping_ambiguous['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
				->get_status()
		);
		$ping_ambiguous_saved = $ping_ambiguous['store']->find( 'gh', '4001' );
		self::assertIsArray( $ping_ambiguous_saved );
		self::assertIsString( $ping_ambiguous_saved['last_verified_at'] );
		self::assertNull( $ping_ambiguous_saved['last_verified_secret_id'] );

		// Probe without repository_id or unsigned delivery writes nothing.
		$no_repo = $this->state_store();
		self::assertSame( 200, $this->processor( $probe( null ), new WebhookProcessorCoordinator(), null, $no_repo['store'], $managed )->handle( 'gh', $request )->get_status() );
		self::assertSame( 0, ( $no_repo['writes'] )() );

		$unsigned = $this->state_store();
		self::assertSame(
			401,
			$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), null, $unsigned['store'], $managed )
				->handle( 'gh', $this->request( $body, array( 'X-Hub-Signature-256' => 'sha256=' . str_repeat( '0', 64 ) ) ) )
				->get_status()
		);
		self::assertSame( array(), $unsigned['store']->all() );
		self::assertSame( 'signature_mismatch', $unsigned['store']->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( 1, ( $unsigned['writes'] )() );

		// Store write failures never affect the webhook HTTP response.
		$failing = $this->state_store( array(), false );
		$failed  = $this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), null, $failing['store'], $managed )->handle( 'gh', $request );
		self::assertSame( 200, $failed->get_status() );
		self::assertSame( array( 'message' => 'Webhook verified.' ), $failed->get_data() );
		self::assertNull( $failing['store']->find( 'gh', '4001' ) );
	}

	public function test_unmanaged_repository_push_under_owner_secret_writes_nothing_to_webhook_state_store(): void {
		$body         = '{"ref":"refs/heads/main"}';
		$owner_secret = str_repeat( 'o', 40 );
		$materials    = array(
			'owner_profile' => array(
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'secret'       => $owner_secret,
			),
		);
		$managed      = array(
			array(
				'repository_id' => '4001',
				'repository'    => 'owner/managed-repo',
			),
		);
		$headers      = $this->signed_headers( $body, $owner_secret );

		// 1. An unmanaged repository under the same owner-scoped secret writes zero records to WebhookStateStore.
		$unmanaged_event = new PushEvent(
			ProviderCode::parse( 'gh' ),
			'owner/unmanaged-repo',
			'9999',
			'main',
			str_repeat( 'a', 40 ),
			'delivery-unmanaged'
		);
		$unmanaged_reg   = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $unmanaged_event ) ) ) );
		$unmanaged_store = $this->state_store();
		$unmanaged_spy   = new WebhookProcessorCoordinatorSpy();
		$response        = $this->processor( $unmanaged_reg, new WebhookProcessorCoordinator( null, $unmanaged_spy ), $materials, $unmanaged_store['store'], $managed )
			->handle( 'gh', $this->request( $body, $headers ) );
		self::assertSame( 202, $response->get_status() );
		self::assertCount( 1, $unmanaged_spy->events );
		self::assertSame( 0, ( $unmanaged_store['writes'] )() );
		self::assertNull( $unmanaged_store['store']->find( 'gh', '9999' ) );

		// 2. A managed repository under the exact same owner-scoped secret continues recording normally.
		$managed_event = new PushEvent(
			ProviderCode::parse( 'gh' ),
			'owner/managed-repo',
			'4001',
			'main',
			str_repeat( 'b', 40 ),
			'delivery-managed'
		);
		$managed_reg   = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $managed_event ) ) ) );
		$managed_store = $this->state_store();
		$response_two  = $this->processor( $managed_reg, new WebhookProcessorCoordinator(), $materials, $managed_store['store'], $managed )
			->handle( 'gh', $this->request( $body, $headers ) );
		self::assertSame( 202, $response_two->get_status() );
		self::assertSame( 1, ( $managed_store['writes'] )() );
		$saved = $managed_store['store']->find( 'gh', '4001' );
		self::assertIsArray( $saved );
		self::assertIsString( $saved['last_verified_at'] );
		self::assertSame( 'owner_profile', $saved['last_verified_secret_id'] );
	}

	public function test_probe_deliveries_require_authorized_secret_scope_before_recording_verification(): void {
		$body         = '{"zen":"Keep it logically awesome."}';
		$repo_secret  = str_repeat( 'r', 40 );
		$owner_secret = str_repeat( 'o', 40 );
		$materials    = array(
			'repo_profile'  => array(
				'scope'        => 'repository',
				'target'       => 'owner-a/repo-one',
				'authority_id' => '4001',
				'secret'       => $repo_secret,
			),
			'owner_profile' => array(
				'scope'        => 'owner',
				'target'       => 'owner-a',
				'authority_id' => '',
				'secret'       => $owner_secret,
			),
		);
		$managed      = array(
			array(
				'repository_id' => '4001',
				'repository'    => 'owner-a/repo-one',
			),
			array(
				'repository_id' => '9999',
				'repository'    => 'owner-b/unrelated',
			),
		);
		$probe        = static fn ( ?string $repository_id, ?string $repository = null, ?ProviderWebhookPolicy $policy = null ): ProviderRegistry => new ProviderRegistry(
			array(
				new WebhookProcessorProvider(
					static fn (): WebhookEnvelope => WebhookEnvelope::probe( $repository_id, $repository ),
					$policy
				),
			)
		);
		$directory    = sys_get_temp_dir() . '/ran-webhook-probe-scope-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$now     = time();
		$capture = new \RAN\Logging\TemporaryDebugCapture(
			$directory . '/secrets.json',
			static function () use ( &$now ): int {
				$now += 5;
				return $now;
			}
		);
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$existing_state = array(
				'gh:9999' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => null,
					'last_verified_secret_id' => null,
					'created_secret_id'       => 'wh_0123456789abcdef01234567',
					'created_secret_revision' => 1,
				),
			);

			// 1. Unauthorized probes (wrong repo ID, wrong owner, spoofed locator for another repo ID, unmanaged repo ID with owner secret, locator without ID) must fail closed with 401 scope_mismatch, leave repository verification unchanged, and retain only the bounded provider rejection reason.
			$rejected_cases = array(
				'repo secret targeting unrelated repo with locator' => array( '9999', 'owner-b/unrelated', $repo_secret ),
				'repo secret targeting unrelated repo without locator' => array( '9999', null, $repo_secret ),
				'repo secret with mismatched payload locator' => array( '4001', 'owner-b/unrelated', $repo_secret ),
				'owner secret targeting different owner' => array( '9999', 'owner-b/unrelated', $owner_secret ),
				'owner secret with spoofed payload locator for victim repo id' => array( '9999', 'owner-a/fake', $owner_secret ),
				'owner secret with spoofed payload locator for unmanaged repo id' => array( '8888', 'owner-a/fake', $owner_secret ),
				'owner secret targeting unmanaged repo id without locator' => array( '8888', null, $owner_secret ),
				'owner secret targeting different owner without locator' => array( '9999', null, $owner_secret ),
				'locator only without repository id'     => array( null, 'owner-a/repo-one', $owner_secret ),
			);
			foreach ( $rejected_cases as $label => list( $repository_id, $repository, $secret ) ) {
				$capture->start();
				$store    = $this->state_store( $existing_state );
				$response = $this->processor( $probe( $repository_id, $repository ), new WebhookProcessorCoordinator(), $materials, $store['store'], $managed )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $secret ) ) );
				self::assertSame( 401, $response->get_status(), $label );
				self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $response->get_data(), $label );
				self::assertSame( $existing_state, $store['store']->all(), $label );
				self::assertNull( $store['store']->find( 'gh', '9999' )['last_verified_at'] ?? null, $label );
				self::assertSame( 'scope_mismatch', $store['store']->find_rejection( 'gh' )['reason'] ?? null, $label );
				self::assertSame( 1, ( $store['writes'] )(), $label );
				self::assertSame(
					array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"scope_mismatch"}' ),
					array_column( $capture->snapshot()['entries'], 'line' ),
					$label
				);
			}

			// 2. Real locked GitHub WebhookNormalizer (which passes only repository_id on ping) authorizes owner-scoped and repo-scoped pings via Core's trusted managed storage and rejects out-of-scope or spoofed pings.
			$github_normalizer = new GitHubWebhookNormalizer(
				new EmptyAuthenticatedWebhookDeliveryEvidenceReader()
			);
			$github_registry   = new ProviderRegistry(
				array(
					new WebhookProcessorProvider(
						static fn ( WebhookRequest $request ): WebhookEnvelope => $github_normalizer->normalize_webhook( $request ),
						$github_normalizer->get_webhook_policy()
					),
				)
			);
			$github_ping       = function ( int $repository_id, string $full_name, string $secret ): callable {
				$ping_body = (string) wp_json_encode(
					array(
						'zen'        => 'Keep it logically awesome.',
						'repository' => array(
							'id'        => $repository_id,
							'full_name' => $full_name,
						),
					)
				);

				return $this->request(
					$ping_body,
					array(
						'X-GitHub-Event'      => 'ping',
						'X-GitHub-Delivery'   => 'delivery-ping-' . $repository_id,
						'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $ping_body, $secret ),
					)
				);
			};

			$gh_owner_ok = $this->state_store();
			self::assertSame(
				200,
				$this->processor( $github_registry, new WebhookProcessorCoordinator(), $materials, $gh_owner_ok['store'], $managed )
					->handle( 'gh', $github_ping( 4001, 'owner-a/repo-one', $owner_secret ) )
					->get_status()
			);
			self::assertSame( 1, ( $gh_owner_ok['writes'] )() );
			self::assertSame( 'owner_profile', $gh_owner_ok['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

			$gh_owner_spoofed = $this->state_store( $existing_state );
			self::assertSame(
				401,
				$this->processor( $github_registry, new WebhookProcessorCoordinator(), $materials, $gh_owner_spoofed['store'], $managed )
					->handle( 'gh', $github_ping( 9999, 'owner-a/spoofed-name', $owner_secret ) )
					->get_status()
			);
			self::assertSame( $existing_state, $gh_owner_spoofed['store']->all() );
			self::assertNull( $gh_owner_spoofed['store']->find( 'gh', '9999' )['last_verified_at'] ?? null );
			self::assertSame( 'scope_mismatch', $gh_owner_spoofed['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $gh_owner_spoofed['writes'] )() );

			$gh_owner_unmanaged = $this->state_store();
			self::assertSame(
				401,
				$this->processor( $github_registry, new WebhookProcessorCoordinator(), $materials, $gh_owner_unmanaged['store'], $managed )
					->handle( 'gh', $github_ping( 8888, 'owner-a/unmanaged', $owner_secret ) )
					->get_status()
			);
			self::assertSame( array(), $gh_owner_unmanaged['store']->all() );
			self::assertSame( 'scope_mismatch', $gh_owner_unmanaged['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $gh_owner_unmanaged['writes'] )() );

			$gh_repo_ok = $this->state_store();
			self::assertSame(
				200,
				$this->processor( $github_registry, new WebhookProcessorCoordinator(), $materials, $gh_repo_ok['store'], $managed )
					->handle( 'gh', $github_ping( 4001, 'owner-a/repo-one', $repo_secret ) )
					->get_status()
			);
			self::assertSame( 1, ( $gh_repo_ok['writes'] )() );
			self::assertSame( 'repo_profile', $gh_repo_ok['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

			// 3. A repository-scoped secret authorizes its exact repository ID when managed (with matching locator or without a locator), while refusing unmanaged locator-less probes with 401 and zero writes.
			foreach ( array(
				'repo secret with matching managed locator' => array( 'owner-a/repo-one', $managed ),
				'repo secret without locator (managed)' => array( null, $managed ),
			) as $label => list( $repository, $repos ) ) {
				$store    = $this->state_store();
				$response = $this->processor( $probe( '4001', $repository ), new WebhookProcessorCoordinator(), $materials, $store['store'], $repos )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $repo_secret ) ) );
				self::assertSame( 200, $response->get_status(), $label );
				self::assertSame( 1, ( $store['writes'] )(), $label );
				self::assertSame( 'repo_profile', $store['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null, $label );
			}
			$unmanaged_repo_store = $this->state_store();
			self::assertSame(
				401,
				$this->processor( $probe( '4001', null ), new WebhookProcessorCoordinator(), $materials, $unmanaged_repo_store['store'], array() )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $repo_secret ) ) )
					->get_status(),
				'repo secret without locator (unmanaged)'
			);
			self::assertSame( array(), $unmanaged_repo_store['store']->all(), 'repo secret without locator (unmanaged)' );
			self::assertNull( $unmanaged_repo_store['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null, 'repo secret without locator (unmanaged)' );
			self::assertSame( 'scope_mismatch', $unmanaged_repo_store['store']->find_rejection( 'gh' )['reason'] ?? null, 'repo secret without locator (unmanaged)' );
			self::assertSame( 1, ( $unmanaged_repo_store['writes'] )(), 'repo secret without locator (unmanaged)' );

			// 4. An owner-scoped secret authorizes a probe carrying a matching trusted repository locator.
			$owner_ok = $this->state_store();
			self::assertSame(
				200,
				$this->processor( $probe( '4001', 'owner-a/repo-one' ), new WebhookProcessorCoordinator(), $materials, $owner_ok['store'], $managed )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
					->get_status()
			);
			self::assertSame( 1, ( $owner_ok['writes'] )() );
			self::assertSame( 'owner_profile', $owner_ok['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );

			// 5. Conflicting managed locators across different owners for the same repository_id fail closed for an owner-scoped secret.
			$conflicting_managed = array(
				array(
					'repository_id' => '4001',
					'repository'    => 'owner-a/repo-one',
					'type'          => 'plugin',
				),
				array(
					'repository_id' => '4001',
					'repository'    => 'owner-b/transferred-repo',
					'type'          => 'theme',
				),
			);
			$conflict_store      = $this->state_store();
			self::assertSame(
				401,
				$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $materials, $conflict_store['store'], $conflicting_managed )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
					->get_status()
			);
			self::assertSame( array(), $conflict_store['store']->all() );
			self::assertSame( 'scope_mismatch', $conflict_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $conflict_store['writes'] )() );

			// 6. Both storage read failures and empty managed-repository lookups fail closed with 401 and leave repository verification empty while recording bounded scope_mismatch.
			$failing_plugins = $this->createStub( PluginRepository::class );
			$failing_plugins->method( 'all_deployment_plugins' )->willThrowException( new RuntimeException( 'database offline' ) );
			foreach ( array(
				'owner secret on storage failure' => $owner_secret,
				'repo secret on storage failure'  => $repo_secret,
			) as $label => $secret ) {
				$storage_fail_store = $this->state_store();
				self::assertSame(
					401,
					$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $materials, $storage_fail_store['store'], array(), $failing_plugins )
						->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $secret ) ) )
						->get_status(),
					$label
				);
				self::assertSame( array(), $storage_fail_store['store']->all(), $label );
				self::assertSame( 'scope_mismatch', $storage_fail_store['store']->find_rejection( 'gh' )['reason'] ?? null, $label );
				self::assertSame( 1, ( $storage_fail_store['writes'] )(), $label );
			}
			$empty_plugins = $this->createStub( PluginRepository::class );
			$empty_plugins->method( 'all_deployment_plugins' )->willReturn( array() );
			$empty_themes = $this->createStub( ThemeRepository::class );
			$empty_themes->method( 'all_deployment_themes' )->willReturn( array() );
			$empty_lookup_store = $this->state_store();
			self::assertSame(
				401,
				$this->processor( $probe( '4001' ), new WebhookProcessorCoordinator(), $materials, $empty_lookup_store['store'], array(), $empty_plugins, $empty_themes )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $repo_secret ) ) )
					->get_status()
			);
			self::assertSame( array(), $empty_lookup_store['store']->all() );
			self::assertSame( 'scope_mismatch', $empty_lookup_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $empty_lookup_store['writes'] )() );

			// 7. Distinct-case opaque provider locators are preserved verbatim (never lowercased or trimmed) so case-sensitive providers decide equivalence themselves.
			$case_sensitive_policy = new class() implements ProviderWebhookPolicy {
				private GitHubWebhookPolicy $inner;
				/** @var list<string> */
				public array $seen_locators = array();

				public function __construct() {
					$this->inner = new GitHubWebhookPolicy();
				}

				public function get_provider(): ProviderCode {
					return $this->inner->get_provider();
				}

				public function get_retained_headers(): array {
					return $this->inner->get_retained_headers();
				}

				public function get_signature_header(): string {
					return $this->inner->get_signature_header();
				}

				public function normalize_webhook( array $metadata, mixed $secret ): array {
					return $this->inner->normalize_webhook( $metadata, $secret );
				}

				public function get_constant_names(): array {
					return $this->inner->get_constant_names();
				}

				public function webhook_from_constants( array $constants ): ?array {
					return $this->inner->webhook_from_constants( $constants );
				}

				public function authorize_webhook( \RAN\RepositoryProvider\SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
					unset( $repository_authority_id );
					$this->seen_locators[] = $repository;
					foreach ( $verification->get_profiles() as $profile ) {
						if ( 'owner' === $profile['scope'] && str_starts_with( $repository, $profile['target'] . '/' ) ) {
							return true;
						}
					}
					return false;
				}

				public function repository_target_matches( string $target, string $repository_locator ): bool {
					return $target === $repository_locator;
				}

				public function repository_webhook_settings_url( string $locator ): string {
					return $this->inner->repository_webhook_settings_url( $locator );
				}
			};
			$case_materials        = array(
				'case_owner' => array(
					'scope'        => 'owner',
					'target'       => 'TenantA',
					'authority_id' => '',
					'secret'       => $owner_secret,
				),
			);
			$distinct_case_managed = array(
				array(
					'repository_id' => '4001',
					'repository'    => 'TenantA/OpaqueRepo',
					'type'          => 'plugin',
				),
				array(
					'repository_id' => '4001',
					'repository'    => 'tenanta/OpaqueRepo',
					'type'          => 'theme',
				),
			);
			$case_store            = $this->state_store();
			self::assertSame(
				401,
				$this->processor( $probe( '4001', 'TenantA/OpaqueRepo', $case_sensitive_policy ), new WebhookProcessorCoordinator(), $case_materials, $case_store['store'], $distinct_case_managed )
					->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_secret ) ) )
					->get_status()
			);
			self::assertSame( array(), $case_store['store']->all() );
			self::assertSame( 'scope_mismatch', $case_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $case_store['writes'] )() );
			self::assertSame( array( 'TenantA/OpaqueRepo', 'tenanta/OpaqueRepo' ), $case_sensitive_policy->seen_locators );

			// 8. Defensive guard: even if a batch authorize_webhook() call returned true while zero individual profiles authorized, refuse with 401 and write nothing.
			$inconsistent_policy = new class() implements ProviderWebhookPolicy {
				private GitHubWebhookPolicy $inner;

				public function __construct() {
					$this->inner = new GitHubWebhookPolicy();
				}

				public function get_provider(): ProviderCode {
					return $this->inner->get_provider();
				}

				public function get_retained_headers(): array {
					return $this->inner->get_retained_headers();
				}

				public function get_signature_header(): string {
					return $this->inner->get_signature_header();
				}

				public function normalize_webhook( array $metadata, mixed $secret ): array {
					return $this->inner->normalize_webhook( $metadata, $secret );
				}

				public function get_constant_names(): array {
					return $this->inner->get_constant_names();
				}

				public function webhook_from_constants( array $constants ): ?array {
					return $this->inner->webhook_from_constants( $constants );
				}

				public function authorize_webhook( \RAN\RepositoryProvider\SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
					unset( $repository_authority_id, $repository );
					return count( $verification->get_profiles() ) > 1;
				}

				public function repository_target_matches( string $target, string $repository_locator ): bool {
					return $this->inner->repository_target_matches( $target, $repository_locator );
				}

				public function repository_webhook_settings_url( string $locator ): string {
					return $this->inner->repository_webhook_settings_url( $locator );
				}
			};
			$same_bytes_profiles = array(
				'first_profile'  => array(
					'scope'        => 'repository',
					'target'       => 'owner-a/repo-one',
					'authority_id' => '4001',
					'secret'       => $repo_secret,
				),
				'second_profile' => array(
					'scope'        => 'owner',
					'target'       => 'owner-a',
					'authority_id' => '',
					'secret'       => $repo_secret,
				),
			);
			$defensive_store     = $this->state_store();
			$defensive_response  = $this->processor( $probe( '9999', 'owner-b/unrelated', $inconsistent_policy ), new WebhookProcessorCoordinator(), $same_bytes_profiles, $defensive_store['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $repo_secret ) ) );
			self::assertSame( 401, $defensive_response->get_status() );
			self::assertSame( array(), $defensive_store['store']->all() );
			self::assertSame( 'scope_mismatch', $defensive_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $defensive_store['writes'] )() );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	public function test_marking_a_delivery_verified_logs_one_bounded_line(): void {
		$body      = '{"zen":"Keep it logically awesome."}';
		$request   = $this->request( $body, $this->signed_headers( $body ) );
		$probe     = static fn (): ProviderRegistry => new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe( '4001' ) ) ) );
		$managed   = array(
			array(
				'repository_id' => '4001',
				'repository'    => 'owner/example',
			),
		);
		$directory = sys_get_temp_dir() . '/ran-webhook-verified-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$ok      = $this->state_store();
			$failing = $this->state_store( array(), false );
			$this->processor( $probe(), new WebhookProcessorCoordinator(), null, $ok['store'], $managed )->handle( 'gh', $request );
			$this->processor( $probe(), new WebhookProcessorCoordinator(), null, $failing['store'], $managed )->handle( 'gh', $request );

			$lines = array_values( array_filter( array_column( $capture->snapshot()['entries'], 'line' ), static fn ( string $line ): bool => str_contains( $line, 'Webhook delivery' ) ) );
			self::assertSame(
				array(
					'[ran-booster] Webhook delivery verified the repository webhook. {"provider":"gh"}',
					'[ran-booster] Webhook delivery verification could not be recorded. {"provider":"gh"}',
				),
				$lines
			);
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	/**
	 * @param array<string, string|list<string>> $headers
	 * @return callable(): array{body: string, headers: array<string, string|list<string>>}
	 */
	private function request( string $body, array $headers ): callable {
		return static fn (): array => array(
			'body'    => $body,
			'headers' => $headers,
		);
	}

	/**
	 * @param 'accepted'|'duplicate' $status
	 * @param 'scheduled'|'already_scheduled'|'unavailable'|'not_required' $runner_status
	 * @return array{
	 *     status: 'accepted'|'duplicate',
	 *     correlation_id: string,
	 *     accepted_targets: int,
	 *     runner_status: 'scheduled'|'already_scheduled'|'unavailable'|'not_required'
	 * }
	 */
	public static function admission_result(
		string $status,
		string $correlation_id,
		int $accepted_targets,
		string $runner_status
	): array {
		return array(
			'status'           => $status,
			'correlation_id'   => $correlation_id,
			'accepted_targets' => $accepted_targets,
			'runner_status'    => $runner_status,
		);
	}

	/** @return array<string, string> */
	private function signed_headers( string $body, string $secret = self::WEBHOOK_SECRET ): array {
		return array(
			'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
		);
	}

	public function test_standard_webhooks_processor_keeps_failures_indistinguishable_and_prevents_replay_poisoning(): void {
		$this->with_replay_database(
			function ( OptionsLeaseDatabase $database ): void {
				$now          = 1700000000;
				$secret       = $this->standard_webhook_secret( 'processor-standard-webhook-key32' );
				$wrong_secret = $this->standard_webhook_secret( 'processor-standard-wrong-key0032' );
				$body         = '{"object_kind":"push"}';
				$webhook_id   = 'msg_processor_01';

				$standard_policy = $this->scheme_policy( 'gh', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
				$normalizer_runs = 0;
				$provider        = $this->standard_webhook_provider( $standard_policy, $normalizer_runs );
				$secrets         = $this->standard_webhook_secrets( $secret );
				$spy             = new WebhookProcessorCoordinatorSpy();
				$processor       = new WebhookProcessor(
					new ProviderRegistry( array( $provider ) ),
					new WebhookProcessorCoordinator( null, $spy ),
					new SignedWebhookVerifier( $secrets, static fn (): int => $now )
				);

				// 1. Unauthenticated (wrong signature) request with webhook_id fails with 401 and must NOT poison webhook_id.
				$wrong = $processor->handle(
					'gh',
					$this->request(
						$body,
						array(
							'webhook-id'        => $webhook_id,
							'webhook-timestamp' => (string) $now,
							'webhook-signature' => $this->standard_webhook_signature( $webhook_id, (string) $now, $body, $wrong_secret ),
						)
					)
				);
				// 2. Expired timestamp fails identically without poisoning webhook_id.
				$expired_ts = (string) ( $now - 301 );
				$expired    = $processor->handle(
					'gh',
					$this->request(
						$body,
						array(
							'webhook-id'        => $webhook_id,
							'webhook-timestamp' => $expired_ts,
							'webhook-signature' => $this->standard_webhook_signature( $webhook_id, $expired_ts, $body, $secret ),
						)
					)
				);
				// 3. Missing header fails identically.
				$missing = $processor->handle(
					'gh',
					$this->request(
						$body,
						array(
							'webhook-id'        => $webhook_id,
							'webhook-timestamp' => (string) $now,
						)
					)
				);

				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $spy->calls );
				self::assertSame( array(), $database->rows );

				// 4. Genuine signed delivery with the SAME webhook_id succeeds because unauthenticated attempts did not poison it.
				$valid_headers = array(
					'webhook-id'        => $webhook_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $webhook_id, (string) $now, $body, $secret ),
				);
				$accepted      = $processor->handle( 'gh', $this->request( $body, $valid_headers ) );
				self::assertSame( 202, $accepted->get_status() );
				self::assertSame( 1, $normalizer_runs );
				self::assertSame( 1, $spy->calls );

				// 5. Replaying the valid signed delivery fails with the exact same indistinguishable 401 response.
				$replayed = $processor->handle( 'gh', $this->request( $body, $valid_headers ) );
				self::assertSame( 1, $normalizer_runs );
				self::assertSame( 1, $spy->calls );

				// 6. Provider declaring an unsupported scheme fails with the exact same indistinguishable 401 response.
				$unsupported_processor = new WebhookProcessor(
					new ProviderRegistry(
						array(
							new WebhookProcessorProvider(
								static fn (): WebhookEnvelope => WebhookEnvelope::probe(),
								$this->scheme_policy( 'gh', 'hmac-sha512' )
							),
						)
					),
					new WebhookProcessorCoordinator( null, $spy ),
					new SignedWebhookVerifier( $secrets, static fn (): int => $now )
				);
				$unsupported           = $unsupported_processor->handle( 'gh', $this->request( $body, $valid_headers ) );

				foreach ( array( $wrong, $expired, $missing, $replayed, $unsupported ) as $rejected_response ) {
					self::assertSame( 401, $rejected_response->get_status() );
					self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $rejected_response->get_data() );
				}
			}
		);
	}

	public function test_standard_webhooks_pre_admission_retryable_failures_release_claim_for_retry(): void {
		$this->with_replay_database(
			function ( OptionsLeaseDatabase $database ): void {
				$now      = 1700000000;
				$secret   = $this->standard_webhook_secret( 'processor-retry-release-key-0032' );
				$body     = '{"object_kind":"push"}';
				$policy   = $this->scheme_policy( 'gh', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
				$secrets  = $this->standard_webhook_secrets( $secret );
				$verifier = new SignedWebhookVerifier( $secrets, static fn (): int => $now );

				$cases = array(
					'capacity_exhausted'   => array( DeploymentStorageFailure::capacity_exhausted(), 503 ),
					'unsupported_database' => array( DeploymentStorageFailure::unsupported_database(), 503 ),
					'storage_unavailable'  => array( DeploymentStorageFailure::unavailable(), 500 ),
					'unexpected_throw'     => array( new RuntimeException( 'transient intake failure' ), 500 ),
				);

				foreach ( $cases as $label => [ $failure, $expected_status ] ) {
					$database->rows  = array();
					$webhook_id      = 'msg_retry_' . $label;
					$headers         = array(
						'webhook-id'        => $webhook_id,
						'webhook-timestamp' => (string) $now,
						'webhook-signature' => $this->standard_webhook_signature( $webhook_id, (string) $now, $body, $secret ),
					);
					$normalizer_runs = 0;
					$provider        = $this->standard_webhook_provider( $policy, $normalizer_runs );
					$spy             = new WebhookProcessorCoordinatorSpy();
					$coordinator     = new WebhookProcessorCoordinator( null, $spy, $failure );
					$failing         = new WebhookProcessor( new ProviderRegistry( array( $provider ) ), $coordinator, $verifier );

					$failed = $failing->handle( 'gh', $this->request( $body, $headers ) );
					self::assertSame( $expected_status, $failed->get_status(), $label );
					self::assertSame( array(), $database->rows, $label . ' must release its replay claim.' );

					// Legitimate Standard Webhooks retry with the exact same webhook-id is accepted once storage recovers.
					$recovered = new WebhookProcessor(
						new ProviderRegistry( array( $provider ) ),
						new WebhookProcessorCoordinator( null, $spy ),
						$verifier
					);
					$retried   = $recovered->handle( 'gh', $this->request( $body, $headers ) );
					self::assertSame( 202, $retried->get_status(), $label . ' retry must succeed.' );
					self::assertCount( 1, $database->rows, $label . ' accepted retry must retain its replay claim.' );

					// Replay after successful admission is rejected with 401.
					$replayed = $recovered->handle( 'gh', $this->request( $body, $headers ) );
					self::assertSame( 401, $replayed->get_status(), $label . ' post-admission replay must fail with 401.' );
					self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $replayed->get_data() );
				}

				// Replay-store DB failure itself fails closed with retryable 500 without running normalizer/coordinator.
				$database->rows        = array();
				$database->fail_writes = true;
				$normalizer_runs       = 0;
				$spy                   = new WebhookProcessorCoordinatorSpy();
				$processor             = new WebhookProcessor(
					new ProviderRegistry( array( $this->standard_webhook_provider( $policy, $normalizer_runs ) ) ),
					new WebhookProcessorCoordinator( null, $spy ),
					$verifier
				);
				$db_fail_id            = 'msg_replay_db_down';
				$db_fail_headers       = array(
					'webhook-id'        => $db_fail_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $db_fail_id, (string) $now, $body, $secret ),
				);
				$db_fail_response      = $processor->handle( 'gh', $this->request( $body, $db_fail_headers ) );
				self::assertSame( 500, $db_fail_response->get_status() );
				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $spy->calls );
			}
		);
	}

	public function test_standard_webhooks_uncertain_post_admission_and_non_retryable_outcomes_retain_claim(): void {
		$this->with_replay_database(
			function ( OptionsLeaseDatabase $database ): void {
				$now      = 1700000000;
				$secret   = $this->standard_webhook_secret( 'processor-retain-claim-key-00032' );
				$body     = '{"object_kind":"push"}';
				$policy   = $this->scheme_policy( 'gh', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
				$secrets  = $this->standard_webhook_secrets( $secret );
				$verifier = new SignedWebhookVerifier( $secrets, static fn (): int => $now );

				// 1. Uncertain commit failure (COMMIT failed / connection dropped after COMMIT) retains the replay claim.
				$commit_id      = 'msg_commit_uncertain';
				$commit_headers = array(
					'webhook-id'        => $commit_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $commit_id, (string) $now, $body, $secret ),
				);
				$runs           = 0;
				$processor      = new WebhookProcessor(
					new ProviderRegistry( array( $this->standard_webhook_provider( $policy, $runs ) ) ),
					new WebhookProcessorCoordinator( null, null, DeploymentStorageFailure::transaction_commit_failed() ),
					$verifier
				);
				self::assertSame( 500, $processor->handle( 'gh', $this->request( $body, $commit_headers ) )->get_status() );
				self::assertCount( 1, $database->rows );
				self::assertSame( 401, $processor->handle( 'gh', $this->request( $body, $commit_headers ) )->get_status() );

				// 2. Post-admission throw (after durable admission committed) retains the replay claim.
				$database->rows   = array();
				$post_id          = 'msg_post_commit_throw';
				$post_headers     = array(
					'webhook-id'        => $post_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $post_id, (string) $now, $body, $secret ),
				);
				$post_coordinator = new WebhookProcessorCoordinator( null, null, new RuntimeException( 'worker wakeup threw' ), committed_before_failure: true );
				$post_processor   = new WebhookProcessor(
					new ProviderRegistry( array( $this->standard_webhook_provider( $policy, $runs ) ) ),
					$post_coordinator,
					$verifier
				);
				self::assertSame( 500, $post_processor->handle( 'gh', $this->request( $body, $post_headers ) )->get_status() );
				self::assertCount( 1, $database->rows );
				self::assertSame( 401, $post_processor->handle( 'gh', $this->request( $body, $post_headers ) )->get_status() );

				// 3. Delivery conflict (409), ignored (202), and unauthorized scope (401) retain the replay claim.
				$database->rows     = array();
				$conflict_id        = 'msg_delivery_conflict';
				$conflict_headers   = array(
					'webhook-id'        => $conflict_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $conflict_id, (string) $now, $body, $secret ),
				);
				$conflict_processor = new WebhookProcessor(
					new ProviderRegistry( array( $this->standard_webhook_provider( $policy, $runs ) ) ),
					new WebhookProcessorCoordinator( null, null, DeploymentStorageFailure::delivery_conflict() ),
					$verifier
				);
				self::assertSame( 409, $conflict_processor->handle( 'gh', $this->request( $body, $conflict_headers ) )->get_status() );
				self::assertSame( 401, $conflict_processor->handle( 'gh', $this->request( $body, $conflict_headers ) )->get_status() );

				$database->rows    = array();
				$ignored_id        = 'msg_ignored_event';
				$ignored_headers   = array(
					'webhook-id'        => $ignored_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $ignored_id, (string) $now, $body, $secret ),
				);
				$ignored_processor = new WebhookProcessor(
					new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::ignored( 'ignored_type' ), $policy ) ) ),
					new WebhookProcessorCoordinator(),
					$verifier
				);
				self::assertSame( 202, $ignored_processor->handle( 'gh', $this->request( $body, $ignored_headers ) )->get_status() );
				self::assertSame( 401, $ignored_processor->handle( 'gh', $this->request( $body, $ignored_headers ) )->get_status() );

				$database->rows  = array();
				$scope_id        = 'msg_scope_mismatch';
				$scope_headers   = array(
					'webhook-id'        => $scope_id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $scope_id, (string) $now, $body, $secret ),
				);
				$scope_processor = new WebhookProcessor(
					new ProviderRegistry(
						array(
							new WebhookProcessorProvider(
								static fn ( WebhookRequest $request ): WebhookEnvelope => WebhookEnvelope::events(
									new PushEvent( ProviderCode::parse( 'gh' ), 'other/repository', '9999', 'main', str_repeat( 'b', 40 ), (string) $request->get_header( 'webhook-id' ) )
								),
								$policy
							),
						)
					),
					new WebhookProcessorCoordinator(),
					$verifier
				);
				self::assertSame( 401, $scope_processor->handle( 'gh', $this->request( $body, $scope_headers ) )->get_status() );
				self::assertCount( 1, $database->rows );
				self::assertSame( 401, $scope_processor->handle( 'gh', $this->request( $body, $scope_headers ) )->get_status() );
			}
		);
	}

	public function test_standard_webhooks_rejects_concurrent_in_flight_duplicate_while_first_request_holds_claim(): void {
		$this->with_replay_database(
			function (): void {
				$now     = 1700000000;
				$secret  = $this->standard_webhook_secret( 'processor-in-flight-race-key0032' );
				$body    = '{"object_kind":"push"}';
				$id      = 'msg_in_flight_01';
				$headers = array(
					'webhook-id'        => $id,
					'webhook-timestamp' => (string) $now,
					'webhook-signature' => $this->standard_webhook_signature( $id, (string) $now, $body, $secret ),
				);
				$policy  = $this->scheme_policy( 'gh', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
				$secrets = $this->standard_webhook_secrets( $secret );

				/** @var \RAN\Webhook\WebhookResponse|null $concurrent_response */
				$concurrent_response = null;
				/** @var WebhookProcessor|null $processor */
				$processor = null;
				$spy       = new WebhookProcessorCoordinatorSpy();
				$provider  = new WebhookProcessorProvider(
					function ( WebhookRequest $request ) use ( &$processor, &$concurrent_response, $body, $headers ): WebhookEnvelope {
						if ( null === $concurrent_response && null !== $processor ) {
							$concurrent_response = $processor->handle( 'gh', $this->request( $body, $headers ) );
						}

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
					},
					$policy
				);
				$processor = new WebhookProcessor(
					new ProviderRegistry( array( $provider ) ),
					new WebhookProcessorCoordinator( null, $spy ),
					new SignedWebhookVerifier( $secrets, static fn (): int => $now )
				);

				$first = $processor->handle( 'gh', $this->request( $body, $headers ) );
				self::assertSame( 202, $first->get_status() );
				self::assertInstanceOf( \RAN\Webhook\WebhookResponse::class, $concurrent_response );
				self::assertSame( 401, $concurrent_response->get_status() );
				self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $concurrent_response->get_data() );
				self::assertSame( 1, $spy->calls );
			}
		);
	}

	public function test_standard_webhooks_malformed_empty_whitespace_and_duplicate_auth_headers_return_fixed_401(): void {
		$this->with_replay_database(
			function (): void {
				$now             = 1700000000;
				$secret          = $this->standard_webhook_secret( 'processor-malformed-header-key32' );
				$wrong_secret    = $this->standard_webhook_secret( 'processor-malformed-wrong-key032' );
				$body            = '{"object_kind":"push"}';
				$id              = 'msg_malformed_01';
				$ts              = (string) $now;
				$valid_sig       = $this->standard_webhook_signature( $id, $ts, $body, $secret );
				$wrong_sig       = $this->standard_webhook_signature( $id, $ts, $body, $wrong_secret );
				$policy          = $this->scheme_policy( 'gh', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
				$normalizer_runs = 0;
				$spy             = new WebhookProcessorCoordinatorSpy();
				$processor       = new WebhookProcessor(
					new ProviderRegistry( array( $this->standard_webhook_provider( $policy, $normalizer_runs ) ) ),
					new WebhookProcessorCoordinator( null, $spy ),
					new SignedWebhookVerifier( $this->standard_webhook_secrets( $secret ), static fn (): int => $now )
				);

				$baseline = $processor->handle(
					'gh',
					$this->request(
						$body,
						array(
							'webhook-id'        => $id,
							'webhook-timestamp' => $ts,
							'webhook-signature' => $wrong_sig,
						)
					)
				);
				self::assertSame( 401, $baseline->get_status() );
				self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $baseline->get_data() );

				$malformed_cases = array(
					'empty webhook-id'                 => array(
						'webhook-id'        => '',
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
					),
					'whitespace webhook-id'            => array(
						'webhook-id'        => " \t ",
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
					),
					'empty-array webhook-id'           => array(
						'webhook-id'        => array(),
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
					),
					'duplicate conflicting webhook-id' => array(
						'webhook-id'        => array( $id, 'msg_other' ),
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
					),
					'alias conflicting webhook-id'     => array(
						'webhook-id'        => $id,
						'WEBHOOK_ID'        => 'msg_other',
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
					),
					'alias valid+empty webhook-id'     => array(
						'webhook-id'        => $id,
						'WEBHOOK_ID'        => array(),
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
					),
					'empty webhook-timestamp'          => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => '',
						'webhook-signature' => $valid_sig,
					),
					'whitespace webhook-timestamp'     => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => '   ',
						'webhook-signature' => $valid_sig,
					),
					'empty-array webhook-timestamp'    => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => array(),
						'webhook-signature' => $valid_sig,
					),
					'conflicting webhook-timestamp'    => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => array( $ts, (string) ( $now + 1 ) ),
						'webhook-signature' => $valid_sig,
					),
					'alias conflicting timestamp'      => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => $ts,
						'WEBHOOK_TIMESTAMP' => (string) ( $now + 1 ),
						'webhook-signature' => $valid_sig,
					),
					'empty webhook-signature'          => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => $ts,
						'webhook-signature' => '',
					),
					'whitespace webhook-signature'     => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => $ts,
						'webhook-signature' => '  ',
					),
					'empty-array webhook-signature'    => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => $ts,
						'webhook-signature' => array(),
					),
					'conflicting webhook-signature'    => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => $ts,
						'webhook-signature' => array( $valid_sig, $wrong_sig ),
					),
					'alias conflicting signature'      => array(
						'webhook-id'        => $id,
						'webhook-timestamp' => $ts,
						'webhook-signature' => $valid_sig,
						'WEBHOOK_SIGNATURE' => $wrong_sig,
					),
				);

				foreach ( $malformed_cases as $label => $headers ) {
					$response = $processor->handle( 'gh', $this->request( $body, $headers ) );
					self::assertSame( $baseline->get_status(), $response->get_status(), $label );
					self::assertSame( $baseline->get_data(), $response->get_data(), $label );
				}

				self::assertSame( 0, $normalizer_runs );
				self::assertSame( 0, $spy->calls );
			}
		);
	}

	/** @param callable(OptionsLeaseDatabase): void $callback */
	private function with_replay_database( callable $callback ): void {
		$had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$database      = new OptionsLeaseDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = $database;
		try {
			$callback( $database );
		} finally {
			if ( $had_wpdb ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the previous WordPress database double after this test.
				$GLOBALS['wpdb'] = $previous_wpdb;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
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

	private function standard_webhook_secrets( string $secret ): SecretsFile {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_materials' )->willReturn(
			array(
				'repo-profile' => array(
					'scope'        => 'repository',
					'target'       => 'owner/repository',
					'authority_id' => '1001',
					'secret'       => $secret,
				),
			)
		);

		return $secrets;
	}

	private function standard_webhook_provider( ProviderWebhookPolicy $policy, int &$normalizer_runs ): WebhookProcessorProvider {
		return new WebhookProcessorProvider(
			static function ( WebhookRequest $request ) use ( &$normalizer_runs ): WebhookEnvelope {
				++$normalizer_runs;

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
			},
			$policy
		);
	}

	public function test_processor_auto_retains_signature_header_when_omitted_from_retained_headers(): void {
		$secret = 'auto-retain-signature-header-secret-01';
		$body   = '{"ref":"refs/heads/main"}';

		foreach ( array(
			'hub-hmac omitted lowercase'       => array(
				WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
				'x-hub-signature-256',
				array( 'x-github-event', 'x-github-delivery' ),
				array(
					'X-GitHub-Event'      => 'push',
					'X-GitHub-Delivery'   => 'delivery-hub-omitted',
					'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
				),
			),
			'hub-hmac mixed case already kept' => array(
				WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
				'X-Hub-Signature-256',
				array( 'x-github-event', 'x-hub-signature-256' ),
				array(
					'X-GitHub-Event'      => 'push',
					'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
				),
			),
			'raw-hmac omitted mixed case'      => array(
				WebhookVerificationSchemePolicy::RAW_HMAC_SHA256,
				'X-Forgejo-Signature',
				array( 'x-forgejo-event' ),
				array(
					'X-Forgejo-Event'     => 'push',
					'X-Forgejo-Signature' => hash_hmac( 'sha256', $body, $secret ),
				),
			),
			'shared-token omitted mixed case'  => array(
				WebhookVerificationSchemePolicy::SHARED_TOKEN,
				'X-Gitlab-Token',
				array( 'x-gitlab-event' ),
				array(
					'X-Gitlab-Event' => 'Push Hook',
					'X-Gitlab-Token' => $secret,
				),
			),
		) as $case => list( $scheme, $signature_header, $retained_headers, $request_headers ) ) {
			$policy          = $this->custom_scheme_policy( 'gh', $scheme, $signature_header, $retained_headers );
			$normalizer_runs = 0;
			$spy             = new WebhookProcessorCoordinatorSpy();
			$processor       = new WebhookProcessor(
				new ProviderRegistry(
					array(
						new WebhookProcessorProvider(
							static function ( WebhookRequest $request ) use ( &$normalizer_runs, $case ): WebhookEnvelope {
								unset( $request );
								++$normalizer_runs;

								return WebhookEnvelope::events(
									new PushEvent(
										ProviderCode::parse( 'gh' ),
										'owner/repository',
										'1001',
										'main',
										str_repeat( 'a', 40 ),
										'delivery-' . md5( $case )
									)
								);
							},
							$policy
						),
					)
				),
				new WebhookProcessorCoordinator( null, $spy ),
				new SignedWebhookVerifier( $this->standard_webhook_secrets( $secret ) )
			);

			$response = $processor->handle( 'gh', $this->request( $body, $request_headers ) );

			self::assertSame( 202, $response->get_status(), $case );
			self::assertSame( 1, $normalizer_runs, $case );
			self::assertSame( 1, $spy->calls, $case );
		}
	}

	public function test_processor_rejects_sensitive_signature_header_even_when_auto_retained(): void {
		$secret    = 'sensitive-signature-header-secret-0001';
		$policy    = $this->custom_scheme_policy( 'gh', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'Authorization', array( 'x-gitlab-event' ) );
		$spy       = new WebhookProcessorCoordinatorSpy();
		$processor = new WebhookProcessor(
			new ProviderRegistry(
				array(
					new WebhookProcessorProvider(
						static fn (): WebhookEnvelope => WebhookEnvelope::probe(),
						$policy
					),
				)
			),
			new WebhookProcessorCoordinator( null, $spy ),
			new SignedWebhookVerifier( $this->standard_webhook_secrets( $secret ) )
		);

		$response = $processor->handle(
			'gh',
			$this->request(
				'{}',
				array(
					'X-Gitlab-Event' => 'Push Hook',
					'Authorization'  => $secret,
				)
			)
		);

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 0, $spy->calls );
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
		) as $case => list( $scheme, $header, $valid_value, $wrong_value, $malformed_value ) ) {
			$policy          = $this->custom_scheme_policy( 'gh', $scheme, $header, array( 'x-event' ) );
			$normalizer_runs = 0;
			$spy             = new WebhookProcessorCoordinatorSpy();
			$processor       = new WebhookProcessor(
				new ProviderRegistry(
					array(
						new WebhookProcessorProvider(
							static function () use ( &$normalizer_runs ): WebhookEnvelope {
								++$normalizer_runs;

								return WebhookEnvelope::events(
									new PushEvent(
										ProviderCode::parse( 'gh' ),
										'owner/other-repo',
										'9999',
										'main',
										str_repeat( 'b', 40 ),
										'delivery-scope-check'
									)
								);
							},
							$policy
						),
					)
				),
				new WebhookProcessorCoordinator( null, $spy ),
				new SignedWebhookVerifier( $this->standard_webhook_secrets( $secret ) )
			);

			// Wrong or malformed credentials fail closed with 401 before normalization.
			foreach ( array( $wrong_value, $malformed_value ) as $bad_value ) {
				$rejected = $processor->handle( 'gh', $this->request( $body, array( $header => $bad_value ) ) );
				self::assertSame( 401, $rejected->get_status(), $case );
				self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $rejected->get_data(), $case );
			}
			self::assertSame( 0, $normalizer_runs, $case );

			// Empty header fails closed before verification.
			$empty = $processor->handle( 'gh', $this->request( $body, array( $header => '' ) ) );
			self::assertSame( 400, $empty->get_status(), $case );
			self::assertSame( 0, $normalizer_runs, $case );

			// Valid credential for another repository fails closed with 401 scope_mismatch.
			$out_of_scope = $processor->handle( 'gh', $this->request( $body, array( $header => $valid_value ) ) );
			self::assertSame( 401, $out_of_scope->get_status(), $case );
			self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $out_of_scope->get_data(), $case );
			self::assertSame( 1, $normalizer_runs, $case );
			self::assertSame( 0, $spy->calls, $case );
		}

		// Shared-token header boundary: 256 bytes verifies through WebhookRequest, while 257 bytes fails closed as 400 invalid_request.
		$max_token       = str_repeat( 't', 256 );
		$token_policy    = $this->custom_scheme_policy( 'gh', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-event' ) );
		$token_spy       = new WebhookProcessorCoordinatorSpy();
		$token_processor = new WebhookProcessor(
			new ProviderRegistry(
				array(
					new WebhookProcessorProvider(
						static fn (): WebhookEnvelope => WebhookEnvelope::events(
							new PushEvent(
								ProviderCode::parse( 'gh' ),
								'owner/repository',
								'1001',
								'main',
								str_repeat( 'c', 40 ),
								'delivery-token-cap'
							)
						),
						$token_policy
					),
				)
			),
			new WebhookProcessorCoordinator( null, $token_spy ),
			new SignedWebhookVerifier( $this->standard_webhook_secrets( $max_token ) )
		);
		self::assertSame( 202, $token_processor->handle( 'gh', $this->request( $body, array( 'X-Gitlab-Token' => $max_token ) ) )->get_status() );
		self::assertSame( 1, $token_spy->calls );
		self::assertSame( 400, $token_processor->handle( 'gh', $this->request( $body, array( 'X-Gitlab-Token' => $max_token . 'x' ) ) )->get_status() );
		self::assertSame( 1, $token_spy->calls );
	}

	public function test_push_authorizes_against_managed_locators_for_id_matched_packages(): void {
		$body             = '{"ref":"refs/heads/main"}';
		$owner_a_secret   = str_repeat( 'a', 40 );
		$new_owner_secret = str_repeat( 'n', 40 );
		$materials        = array(
			'owner_a_profile'   => array(
				'scope'        => 'owner',
				'target'       => 'owner-a',
				'authority_id' => '',
				'secret'       => $owner_a_secret,
			),
			'new_owner_profile' => array(
				'scope'        => 'owner',
				'target'       => 'new-owner',
				'authority_id' => '',
				'secret'       => $new_owner_secret,
			),
		);
		$managed          = array(
			array(
				'repository_id' => '9999',
				'repository'    => 'owner-b/victim-repo',
			),
			array(
				'repository_id' => '123',
				'repository'    => 'owner-a/old-name',
			),
			array(
				'repository_id' => '456',
				'repository'    => 'old-owner/repo',
			),
		);
		$directory        = sys_get_temp_dir() . '/ran-webhook-push-scope-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$now     = time();
		$capture = new \RAN\Logging\TemporaryDebugCapture(
			$directory . '/secrets.json',
			static function () use ( &$now ): int {
				$now += 5;
				return $now;
			}
		);
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			// 1. Owner-A secret + spoofed payload name "owner-a/anything" + Owner-B's provider_repository_id fails closed with 401 scope_mismatch, 0 coordinator calls, and 0 passive verification writes.
			$spoof_event = new PushEvent( ProviderCode::parse( 'gh' ), 'owner-a/anything', '9999', 'main', str_repeat( '1', 40 ), 'delivery-spoof' );
			$spoof_reg   = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $spoof_event ) ) ) );
			$spoof_spy   = new WebhookProcessorCoordinatorSpy();
			$spoof_store = $this->state_store();
			$capture->start();
			$spoof_response = $this->processor( $spoof_reg, new WebhookProcessorCoordinator( null, $spoof_spy ), $materials, $spoof_store['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_a_secret ) ) );
			self::assertSame( 401, $spoof_response->get_status() );
			self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $spoof_response->get_data() );
			self::assertSame( 0, $spoof_spy->calls );
			self::assertSame( array(), $spoof_store['store']->all() );
			self::assertNull( $spoof_store['store']->find( 'gh', '9999' ) );
			self::assertSame( 'scope_mismatch', $spoof_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $spoof_store['writes'] )() );
			self::assertSame(
				array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"scope_mismatch"}' ),
				array_column( $capture->snapshot()['entries'], 'line' )
			);

			// 2. Owner-A secret + legitimately renamed repository (owner-a/old-name stored with ID 123, payload owner-a/new-name with ID 123) succeeds, dispatches deployment, and records passive verification under owner_a_profile.
			$renamed_event = new PushEvent( ProviderCode::parse( 'gh' ), 'owner-a/new-name', '123', 'main', str_repeat( '2', 40 ), 'delivery-renamed' );
			$renamed_reg   = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $renamed_event ) ) ) );
			$renamed_spy   = new WebhookProcessorCoordinatorSpy();
			$renamed_store = $this->state_store();
			$renamed_resp  = $this->processor( $renamed_reg, new WebhookProcessorCoordinator( null, $renamed_spy ), $materials, $renamed_store['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_a_secret ) ) );
			self::assertSame( 202, $renamed_resp->get_status() );
			self::assertSame( 1, $renamed_spy->calls );
			self::assertCount( 1, $renamed_spy->events );
			self::assertSame( '123', $renamed_spy->events[0]->provider_repository_id );
			self::assertSame( 1, ( $renamed_store['writes'] )() );
			self::assertSame( 'owner_a_profile', $renamed_store['store']->find( 'gh', '123' )['last_verified_secret_id'] ?? null );

			// 3. Cross-owner transfer / rename (old-owner/repo stored with ID 456, secret scoped only to new-owner/*, payload new-owner/repo with ID 456) fails closed with 401 scope_mismatch until re-scoped/updated.
			$transfer_event = new PushEvent( ProviderCode::parse( 'gh' ), 'new-owner/repo', '456', 'main', str_repeat( '3', 40 ), 'delivery-transfer' );
			$transfer_reg   = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $transfer_event ) ) ) );
			$transfer_spy   = new WebhookProcessorCoordinatorSpy();
			$transfer_store = $this->state_store();
			$capture->start();
			$transfer_resp = $this->processor( $transfer_reg, new WebhookProcessorCoordinator( null, $transfer_spy ), $materials, $transfer_store['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $new_owner_secret ) ) );
			self::assertSame( 401, $transfer_resp->get_status() );
			self::assertSame( array( 'message' => 'Webhook authentication failed.' ), $transfer_resp->get_data() );
			self::assertSame( 0, $transfer_spy->calls );
			self::assertSame( array(), $transfer_store['store']->all() );
			self::assertNull( $transfer_store['store']->find( 'gh', '456' ) );
			self::assertSame( 'scope_mismatch', $transfer_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $transfer_store['writes'] )() );
			self::assertSame(
				array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"scope_mismatch"}' ),
				array_column( $capture->snapshot()['entries'], 'line' )
			);

			// 4. Multi-event envelope containing an authorized event followed by a spoofed event writes zero passive verification and makes zero coordinator calls.
			$mixed_reg   = new ProviderRegistry( array( new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::events( $renamed_event, $spoof_event ) ) ) );
			$mixed_spy   = new WebhookProcessorCoordinatorSpy();
			$mixed_store = $this->state_store();
			$mixed_resp  = $this->processor( $mixed_reg, new WebhookProcessorCoordinator( null, $mixed_spy ), $materials, $mixed_store['store'], $managed )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_a_secret ) ) );
			self::assertSame( 401, $mixed_resp->get_status() );
			self::assertSame( 0, $mixed_spy->calls );
			self::assertSame( array(), $mixed_store['store']->all() );
			self::assertNull( $mixed_store['store']->find( 'gh', '123' ) );
			self::assertSame( 'scope_mismatch', $mixed_store['store']->find_rejection( 'gh' )['reason'] ?? null );
			self::assertSame( 1, ( $mixed_store['writes'] )() );

			// 5. Managed-package storage read failures on push fail closed with retryable 500/503 before coordinator admission or passive verification.
			$failing_plugins = $this->createStub( PluginRepository::class );
			$failing_plugins->method( 'all_deployment_plugins' )->willThrowException( new RuntimeException( 'database offline' ) );
			$storage_spy   = new WebhookProcessorCoordinatorSpy();
			$storage_store = $this->state_store();
			$capture->start();
			$storage_resp = $this->processor( $renamed_reg, new WebhookProcessorCoordinator( null, $storage_spy ), $materials, $storage_store['store'], array(), $failing_plugins )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_a_secret ) ) );
			self::assertSame( 500, $storage_resp->get_status() );
			self::assertSame( array( 'message' => 'Webhook processing failed.' ), $storage_resp->get_data() );
			self::assertSame( 0, $storage_spy->calls );
			self::assertSame( 0, ( $storage_store['writes'] )() );
			self::assertSame(
				array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"storage_failure"}' ),
				array_column( $capture->snapshot()['entries'], 'line' )
			);

			$unsupported_themes = $this->createStub( ThemeRepository::class );
			$unsupported_themes->method( 'all_deployment_themes' )->willThrowException( PackageStorageFailure::unsupported_database() );
			$unsupported_spy   = new WebhookProcessorCoordinatorSpy();
			$unsupported_store = $this->state_store();
			$capture->start();
			$unsupported_resp = $this->processor( $renamed_reg, new WebhookProcessorCoordinator( null, $unsupported_spy ), $materials, $unsupported_store['store'], array(), null, $unsupported_themes )
				->handle( 'gh', $this->request( $body, $this->signed_headers( $body, $owner_a_secret ) ) );
			self::assertSame( 503, $unsupported_resp->get_status() );
			self::assertSame( array( 'message' => 'Webhook processing is temporarily unavailable.' ), $unsupported_resp->get_data() );
			self::assertSame( 0, $unsupported_spy->calls );
			self::assertSame( 0, ( $unsupported_store['writes'] )() );
			self::assertSame(
				array( '[ran-booster] Webhook intake {"step":"webhook","event":"intake","reason":"database_unsupported"}' ),
				array_column( $capture->snapshot()['entries'], 'line' )
			);
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	public function test_rejected_webhook_intake_records_bounded_throttled_reason_without_leaking_request_data(): void {
		// 1. Every closed WebhookRejected::REASONS code is accepted with UTC timestamp and zero extra fields.
		$all_reasons_store = $this->state_store();
		$base_epoch        = 1788429600;
		foreach ( WebhookRejected::REASONS as $index => $reason ) {
			$timestamp = gmdate( 'Y-m-d\TH:i:s\Z', $base_epoch + ( $index * WebhookStateStore::REJECTION_THROTTLE_SECONDS ) );
			self::assertSame(
				WebhookStateStore::WRITE_APPLIED,
				$all_reasons_store['store']->record_rejected( 'gh', $reason, $timestamp ),
				$reason
			);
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
		// Single-slot overwrite: all reasons share one slot per provider.
		self::assertSame( array( 'gh' ), array_keys( $all_reasons_store['store']->all_rejections() ) );
		self::assertSame( array(), $all_reasons_store['store']->all() );

		// 2. Arbitrary/unknown reasons, invalid dates, and invalid provider codes are refused with zero writes.
		$reject_invalid = $this->state_store();
		self::assertSame( WebhookStateStore::WRITE_FAILED, $reject_invalid['store']->record_rejected( 'gh', 'arbitrary_reason', '2026-09-03T10:00:00Z' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $reject_invalid['store']->record_rejected( 'gh', 'ghp_secretcanary1234567890', '2026-09-03T10:00:00Z' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $reject_invalid['store']->record_rejected( 'gh', 'signature_missing', '2026-02-31T10:00:00Z' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $reject_invalid['store']->record_rejected( 'gh', 'signature_missing', 'not-a-timestamp' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $reject_invalid['store']->record_rejected( '@bad', 'signature_missing', '2026-09-03T10:00:00Z' ) );
		self::assertSame( 0, ( $reject_invalid['writes'] )() );
		self::assertSame( array(), $reject_invalid['store']->all_rejections() );

		// 3. Per-provider 60-second write-rate throttle bounds writes to 1 within the window and preserves repo rows.
		$throttled = $this->state_store();
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->record_verified( 'gh', '4001', '2026-09-03T09:50:00Z', 'owner_hook' ) );
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00.000001Z' ) );
		self::assertSame( 2, ( $throttled['writes'] )() );
		// Within the 60s window (including 59.999999s later and earlier timestamps), writes are skipped even when the reason changes.
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $throttled['store']->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:00:00.000001Z' ) );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $throttled['store']->record_rejected( 'gh', 'signature_malformed', '2026-09-03T10:01:00.000000Z' ) );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $throttled['store']->record_rejected( 'gh', 'scope_mismatch', '2026-09-03T09:59:00Z' ) );
		self::assertSame( 2, ( $throttled['writes'] )() );
		self::assertSame( 'signature_missing', $throttled['store']->find_rejection( 'gh' )['reason'] ?? null );
		// Independent provider writes cleanly without touching gh.
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->record_rejected( 'bb', 'signature_mismatch', '2026-09-03T10:00:10Z' ) );
		self::assertSame( 3, ( $throttled['writes'] )() );
		// At exactly +60.000000s, gh overwrites its single slot in place.
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:01:00.000001Z' ) );
		self::assertSame( 4, ( $throttled['writes'] )() );
		self::assertSame( 'signature_mismatch', $throttled['store']->find_rejection( 'gh' )['reason'] ?? null );
		self::assertSame( 'signature_mismatch', $throttled['store']->find_rejection( 'bb' )['reason'] ?? null );
		// Repository verification rows remain intact across rejection writes, and rejection rows survive repo deletes.
		self::assertSame( 'owner_hook', $throttled['store']->find( 'gh', '4001' )['last_verified_secret_id'] ?? null );
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->delete( 'gh', '4001' ) );
		self::assertSame( 'signature_mismatch', $throttled['store']->find_rejection( 'gh' )['reason'] ?? null );

		// A newer verified delivery clears that provider's rejection slot in the same write without clearing other providers or newer rejections.
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->record_verified( 'gh', '4001', '2026-09-03T10:02:00Z', 'owner_hook' ) );
		self::assertNull( $throttled['store']->find_rejection( 'gh' ) );
		self::assertSame( 'signature_mismatch', $throttled['store']->find_rejection( 'bb' )['reason'] ?? null );
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $throttled['store']->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:05:00Z' ) );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $throttled['store']->record_verified( 'gh', '4001', '2026-09-03T10:02:00Z', 'owner_hook' ) );
		self::assertSame( 'signature_missing', $throttled['store']->find_rejection( 'gh' )['reason'] ?? null );

		// 3b. Shared within_window() helper enforces exact microsecond/second boundaries and fails closed on invalid inputs.
		self::assertSame( 60, WebhookStateStore::PUSH_COOLDOWN_SECONDS );
		self::assertTrue( WebhookStateStore::within_window( '2026-09-03T10:00:00Z', '2026-09-03T10:00:00Z', 60 ) );
		self::assertTrue( WebhookStateStore::within_window( '2026-09-03T10:00:00Z', '2026-09-03T10:00:59Z', 60 ) );
		self::assertFalse( WebhookStateStore::within_window( '2026-09-03T10:00:00Z', '2026-09-03T10:01:00Z', 60 ) );
		self::assertTrue( WebhookStateStore::within_window( '2026-09-03T10:00:00.000001Z', '2026-09-03T10:01:00.000000Z', 60 ) );
		self::assertFalse( WebhookStateStore::within_window( '2026-09-03T10:00:00.000001Z', '2026-09-03T10:01:00.000001Z', 60 ) );
		self::assertTrue( WebhookStateStore::within_window( '2026-09-03T10:00:00Z', '2026-09-03T09:59:00Z', 60 ) );
		self::assertFalse( WebhookStateStore::within_window( '2026-09-03T10:00:00Z', '2026-09-03T10:00:00Z', 0 ) );
		self::assertFalse( WebhookStateStore::within_window( 'not-a-timestamp', '2026-09-03T10:00:10Z', 60 ) );

		// 3c. MAX_REJECTION_RECORDS (32) cap, single-attempt CAS conflict loser, and >1000 repo-row fail-closed refusal.
		$capped = $this->state_store();
		for ( $i = 1; $i <= 32; ++$i ) {
			self::assertSame( WebhookStateStore::WRITE_APPLIED, $capped['store']->record_rejected( 'p' . $i, 'signature_missing', '2026-09-03T10:00:00Z' ) );
		}
		self::assertSame( 32, ( $capped['writes'] )() );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $capped['store']->record_rejected( 'p33', 'signature_missing', '2026-09-03T10:00:00Z' ) );
		self::assertSame( 32, ( $capped['writes'] )() );
		self::assertCount( 32, $capped['store']->all_rejections() );

		$conflict_store = $this->state_store( array(), false );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $conflict_store['store']->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00Z' ) );
		self::assertSame( 1, ( $conflict_store['writes'] )() );

		$oversized_repos = array();
		for ( $i = 1; $i <= 1001; ++$i ) {
			$oversized_repos[ 'gh:' . $i ] = array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-09-03T09:00:00Z',
				'last_verified_secret_id' => 'owner_hook',
				'created_secret_id'       => null,
				'created_secret_revision' => null,
			);
		}
		$oversized_store = $this->state_store( $oversized_repos );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $oversized_store['store']->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00Z' ) );
		self::assertSame( 0, ( $oversized_store['writes'] )() );
		self::assertCount( 1001, ( $oversized_store['get'] )() );

		// 4. End-to-end WebhookProcessor 401 flood is throttled to 1 write and leaks zero payload/header/signature/secret/IP data.
		$secret_canary    = 'super-secret-signing-key-canary-' . str_repeat( 's', 16 );
		$payload_canary   = '{"secret_payload":"payload-canary-987654","ip":"203.0.113.42"}';
		$signature_canary = 'sha256=' . str_repeat( 'a', 64 );
		$materials        = array(
			'repo_secret' => array(
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => '4001',
				'secret'       => $secret_canary,
			),
		);
		$registry         = new ProviderRegistry(
			array(
				new WebhookProcessorProvider( static fn (): WebhookEnvelope => WebhookEnvelope::probe( '4001', 'owner/repo' ) ),
			)
		);
		$intake_store     = $this->state_store();
		$processor        = $this->processor( $registry, new WebhookProcessorCoordinator(), $materials, $intake_store['store'] );

		// First unauthenticated 401 (missing header) writes once.
		$missing_response = $processor->handle(
			'gh',
			$this->request(
				$payload_canary,
				array(
					'X-Forwarded-For' => '203.0.113.42',
					'X-Custom-Header' => 'header-canary-value',
				)
			)
		);
		self::assertSame( 401, $missing_response->get_status() );
		self::assertSame( 1, ( $intake_store['writes'] )() );
		self::assertSame( 'signature_missing', $intake_store['store']->find_rejection( 'gh' )['reason'] ?? null );

		// Rapid burst of 5 more 401s (mismatch + malformed) stays bounded to 1 write total.
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$burst_headers  = 0 === $attempt % 2
				? array( 'X-Hub-Signature-256' => $signature_canary )
				: array( 'X-Hub-Signature-256' => 'malformed-signature-canary' );
			$burst_response = $processor->handle( 'gh', $this->request( $payload_canary, $burst_headers ) );
			self::assertSame( 401, $burst_response->get_status() );
		}
		self::assertSame( 1, ( $intake_store['writes'] )() );

		// Unknown provider (404) never writes to WebhookStateStore.
		self::assertSame( 404, $processor->handle( 'unknown-provider', $this->request( $payload_canary, array() ) )->get_status() );
		self::assertSame( 1, ( $intake_store['writes'] )() );
		self::assertNull( $intake_store['store']->find_rejection( 'unknown-provider' ) );

		// Serialized stored option contains zero secret, payload, header, signature, or IP data.
		$serialized = serialize( ( $intake_store['get'] )() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inspect exact persisted bytes for zero-leakage assertion.
		foreach ( array( $secret_canary, $payload_canary, 'payload-canary-987654', '203.0.113.42', 'header-canary-value', $signature_canary, 'malformed-signature-canary', 'X-Hub-Signature-256' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $serialized );
		}
	}

	public function test_standard_webhooks_scope_lookup_storage_failure_releases_replay_claim_for_retry(): void {
		$this->with_replay_database(
			function ( OptionsLeaseDatabase $database ): void {
				$now      = 1700000000;
				$secret   = $this->standard_webhook_secret( 'processor-scope-retry-key-000032' );
				$body     = '{"ref":"refs/heads/main"}';
				$policy   = $this->scheme_policy( 'gh', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
				$secrets  = $this->standard_webhook_secrets( $secret );
				$verifier = new SignedWebhookVerifier( $secrets, static fn (): int => $now );

				$cases = array(
					'storage_unavailable'  => array( new RuntimeException( 'database offline' ), 500 ),
					'unsupported_database' => array( PackageStorageFailure::unsupported_database(), 503 ),
				);

				foreach ( $cases as $label => [ $failure, $expected_status ] ) {
					$database->rows  = array();
					$webhook_id      = 'msg_scope_retry_' . $label;
					$headers         = array(
						'webhook-id'        => $webhook_id,
						'webhook-timestamp' => (string) $now,
						'webhook-signature' => $this->standard_webhook_signature( $webhook_id, (string) $now, $body, $secret ),
					);
					$normalizer_runs = 0;
					$provider        = $this->standard_webhook_provider( $policy, $normalizer_runs );
					$failing_plugins = $this->createStub( PluginRepository::class );
					$failing_plugins->method( 'all_deployment_plugins' )->willThrowException( $failure );
					$spy   = new WebhookProcessorCoordinatorSpy();
					$store = $this->state_store();

					$failing = new WebhookProcessor(
						new ProviderRegistry( array( $provider ) ),
						new WebhookProcessorCoordinator( null, $spy ),
						$verifier,
						$store['store'],
						$failing_plugins
					);
					$failed  = $failing->handle( 'gh', $this->request( $body, $headers ) );
					self::assertSame( $expected_status, $failed->get_status(), $label );
					self::assertSame( 0, $spy->calls, $label );
					self::assertSame( 0, ( $store['writes'] )(), $label );
					self::assertSame( array(), $database->rows, $label . ' must release its replay claim.' );

					// Once managed-package storage recovers, a retry with the exact same delivery ID succeeds with 202.
					$healthy_plugins = $this->createStub( PluginRepository::class );
					$healthy_plugins->method( 'all_deployment_plugins' )->willReturn( array() );
					$recovered = new WebhookProcessor(
						new ProviderRegistry( array( $provider ) ),
						new WebhookProcessorCoordinator( null, $spy ),
						$verifier,
						$store['store'],
						$healthy_plugins
					);
					$retried   = $recovered->handle( 'gh', $this->request( $body, $headers ) );
					self::assertSame( 202, $retried->get_status(), $label . ' retry must succeed.' );
					self::assertSame( 1, $spy->calls, $label );
					self::assertCount( 1, $database->rows, $label . ' accepted retry must retain its replay claim.' );
				}
			}
		);
	}

	private function scheme_policy( string $provider, string $scheme ): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return $this->custom_scheme_policy(
			$provider,
			$scheme,
			'webhook-signature',
			array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' )
		);
	}

	/** @param list<string> $retained_headers */
	private function custom_scheme_policy(
		string $provider,
		string $scheme,
		string $signature_header,
		array $retained_headers
	): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return new class( $provider, $scheme, $signature_header, $retained_headers ) implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
			/** @param list<string> $retained_headers */
			public function __construct(
				private string $provider,
				private string $scheme,
				private string $signature_header,
				private array $retained_headers
			) {
			}

			public function get_provider(): ProviderCode {
				return ProviderCode::parse( $this->provider );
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

			public function get_constant_names(): array {
				return array();
			}

			public function webhook_from_constants( array $constants ): ?array {
				unset( $constants );

				return null;
			}

			public function authorize_webhook( \RAN\RepositoryProvider\SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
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

			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );
				return null;
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final readonly class WebhookProcessorProvider implements RepositoryProvider, WebhookNormalizer {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	private \Closure $normalizer;

	public function __construct( callable $normalizer, private ?ProviderWebhookPolicy $policy = null ) {
		$this->normalizer = \Closure::fromCallable( $normalizer );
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

	public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
		return new \RAN\RepositoryProvider\ProviderDiagnosticResult(
			\RAN\RepositoryProvider\ProviderDiagnosticResult::WARNING,
			'test.webhook.delivery_unverified',
			'Test webhook delivery is not verified.',
			'Use a provider test delivery.'
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class WebhookProcessorCoordinator extends DeploymentCoordinator {

	private bool $committed = false;

	/**
	 * @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result
	 */
	public function __construct(
		private ?array $result = null,
		private ?WebhookProcessorCoordinatorSpy $spy = null,
		private ?Throwable $failure = null,
		private bool $committed_before_failure = false
	) {
	}

	public function accept_webhook(
		array $events,
		string $authenticated_body_digest
	): array {
		$this->committed = false;
		if ( null !== $this->spy ) {
			++$this->spy->calls;
			$this->spy->events                    = $events;
			$this->spy->authenticated_body_digest = $authenticated_body_digest;
		}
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
		if ( null !== $this->spy ) {
			$this->spy->rejected[] = array( $provider, $reason );
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class WebhookProcessorCoordinatorSpy {

	public int $calls = 0;
	/** @var list<PushEvent> */
	public array $events                     = array();
	public string $authenticated_body_digest = '';
	/** @var list<array{string, string}> */
	public array $rejected = array();
}
