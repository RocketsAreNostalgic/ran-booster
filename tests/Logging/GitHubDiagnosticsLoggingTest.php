<?php
/**
 * Verify that GitHub diagnostic failures expose only safe metadata in debug capture.
 */

declare(strict_types=1);

namespace RAN\Tests\Logging;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\Diagnostics as GitHubDiagnostics;
use RAN\BoosterGitHubProvider\V1\RepositoryBrowser;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use Throwable;

final class GitHubDiagnosticsLoggingTest extends TestCase {

	private const string TOKEN_PREFIX  = 'github_';
	private const string SECRET_CANARY = self::TOKEN_PREFIX . 'pat_diagnostic_canary_secret';

	private string $capture_directory = '';
	private TemporaryDebugCapture $capture;

	/** Start a fresh capture for each diagnostic request. */
	#[Before]
	protected function set_up(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-github-diagnostics-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->capture_directory = $directory;
		$this->capture           = new TemporaryDebugCapture(
			$this->capture_directory . '/secrets.php',
			static fn(): int => strtotime( '2026-08-13T12:00:00Z' )
		);
		$this->capture->start();
		BoosterLogger::configure_capture( $this->capture );
	}

	/** Disconnect the global logger before removing the flat capture directory. */
	#[After]
	protected function tear_down(): void {
		BoosterLogger::configure_capture( null );
		$directory = $this->capture_directory;
		if ( '' !== $directory && ! is_link( $directory ) && is_dir( $directory ) ) {
			foreach ( new FilesystemIterator( $directory ) as $path => $entry ) {
				if ( is_link( $path ) || is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only isolated capture entries.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated capture directory.
			rmdir( $directory );
		}
	}

	/** @return iterable<string, array{bool,string,int}> */
	public static function unexpected_failures(): iterable {
		yield 'credential' => array( true, 'credential-secret-canary', 73 );
		yield 'repository' => array( false, 'owner/repository-secret-canary', 74 );
	}

	/** Preserve the original exception while excluding its message and inputs. */
	#[DataProvider( 'unexpected_failures' )]
	public function test_unexpected_failure_is_logged_without_provider_input_or_exception_message(
		bool $credential,
		#[\SensitiveParameter] string $provider_input,
		int $code
	): void {
		$failure     = new LogicException( self::SECRET_CANARY . "\r\n\x01", $code );
		$browser     = new RepositoryBrowser(
			$this->createStub( ProviderCredentialStore::class ),
			static fn() => throw $failure
		);
		$diagnostics = new class( new GitHubDiagnostics( $browser ) ) implements ProviderDiagnostics {
			/** @var list<ProviderDiagnosticResult> */
			public array $results = array();

			public function __construct( private readonly GitHubDiagnostics $inner ) {
			}

			public function diagnose( ProviderDiagnosticRequest $request ): array {
				$this->results = $this->inner->diagnose( $request );

				return $this->results;
			}
		};
		$this->service( $diagnostics )->diagnose(
			'gh',
			$credential ? $provider_input : null,
			$credential ? null : $provider_input
		);

		$result = $diagnostics->results[ $credential ? 0 : 1 ];
		self::assertSame( $failure, $result->failure );

		$line = $this->assert_failure_logged( 'provider_diagnostics', $code );
		self::assertStringNotContainsString( $provider_input, $line );
	}

	/** @return iterable<string, array{bool,string}> */
	public static function escaping_failures(): iterable {
		yield 'diagnostics' => array( false, 'provider_diagnostics' );
		yield 'webhook readiness' => array( true, 'provider_webhook_readiness' );
	}

	/** Check both exception paths that Core catches directly. */
	#[DataProvider( 'escaping_failures' )]
	public function test_escaping_provider_failure_is_logged_only_at_the_core_boundary( bool $readiness, string $step ): void {
		$failure     = new LogicException( self::SECRET_CANARY . "\r\n\x01", 75 );
		$diagnostics = $this->createStub( ProviderDiagnostics::class );
		if ( $readiness ) {
			$diagnostics->method( 'diagnose' )->willReturn( array() );
		} else {
			$diagnostics->method( 'diagnose' )->willThrowException( $failure );
		}
		$payload = $this->service( $diagnostics, $readiness ? $failure : null )->diagnose( 'gh', null, null );

		self::assertSame( 'provider_unavailable', $payload['partial_reason'] );
		$this->assert_failure_logged( $step, 75 );
	}

	/** Check the entire log line before testing case-specific exclusions. */
	private function assert_failure_logged( string $step, int $code ): string {
		$entries = $this->capture->snapshot()['entries'];
		self::assertCount( 1, $entries );
		$line = $entries[0]['line'];
		self::assertSame(
			'[ran-booster] provider diagnostic operation failed {"provider":"gh","step":"' . $step . '","exception_class":"LogicException","exception_code":"' . $code . '"}',
			$line
		);
		self::assertStringNotContainsString( self::SECRET_CANARY, $line );

		return $line;
	}

	/** Keep local checks successful so each request reaches the provider. */
	private function passing_local_service(): LocalTroubleshootingService {
		return new class( new SecretsFile( null, array() ) ) extends LocalTroubleshootingService {
			public function diagnose(): array {
				$results = array();
				for ( $index = 1; $index <= 5; ++$index ) {
					$results[] = new ProviderDiagnosticResult(
						ProviderDiagnosticResult::PASSED,
						'local.fixture.' . $index,
						'Local fixture passed.',
						'No action is required.'
					);
				}

				return array(
					'results' => $results,
					'partial' => false,
				);
			}
		};
	}

	/** Exercise Core's registry and readiness checks with the supplied diagnostics. */
	private function service( ProviderDiagnostics $diagnostics, #[\SensitiveParameter] ?Throwable $readiness_failure = null ): TroubleshootingService {
		$provider = new class( $diagnostics, $readiness_failure ) implements RepositoryProvider, WebhookNormalizer {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;

			public function __construct(
				private ProviderDiagnostics $diagnostics,
				#[\SensitiveParameter] private ?Throwable $readiness_failure
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Fixture', 'https://example.test/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				if ( null !== $this->readiness_failure ) {
					throw $this->readiness_failure;
				}

				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::PASSED,
					'gh.webhook.ready',
					'Fixture webhook readiness passed.',
					'No action is required.'
				);
			}

			public function normalize_webhook( #[\SensitiveParameter] WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				return WebhookEnvelope::ignored();
			}
		};

		return new TroubleshootingService( $this->passing_local_service(), new ProviderRegistry( array( $provider ) ) );
	}
}
