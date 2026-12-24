<?php

declare(strict_types=1);

namespace RAN\Tests\Logging;

// Direct local filesystem operations inspect the bounded temporary capture under test.

use LogicException;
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
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use Throwable;

final class GitHubDiagnosticsLoggingTest extends TestCase {

	private const SECRET_CANARY = 'github_pat_diagnostic_canary_secret';

	private string $capture_directory;
	private TemporaryDebugCapture $capture;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->capture_directory = sys_get_temp_dir() . '/ran-booster-github-diagnostics-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $this->capture_directory, 0700 ) );
		$this->capture = new TemporaryDebugCapture(
			$this->capture_directory . '/secrets.php',
			static fn(): int => strtotime( '2026-08-13T12:00:00Z' )
		);
		$this->capture->start();
		BoosterLogger::configure_capture( $this->capture );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );
		foreach ( array( 'ran-booster-debug.php', 'ran-booster-debug.php.lock' ) as $name ) {
			$path = $this->capture_directory . '/' . $name;
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $path );
			}
		}
		if ( is_dir( $this->capture_directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $this->capture_directory );
		}
	}

	/** @return iterable<string, array{bool,string,int}> */
	public static function unexpected_failures(): iterable {
		yield 'credential' => array( true, 'credential-secret-canary', 73 );
		yield 'repository' => array( false, 'owner/repository-secret-canary', 74 );
	}

	#[DataProvider( 'unexpected_failures' )]
	public function test_unexpected_failure_is_logged_without_provider_input_or_exception_message(
		bool $credential,
		string $provider_input,
		int $code
	): void {
		$failure     = new LogicException( self::SECRET_CANARY, $code );
		$credentials = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				return null;
			}
		};
		$browser     = new RepositoryBrowser(
			$credentials,
			static function () use ( $failure ): void {
				throw $failure;
			}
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
		$provider    = new EscapingDiagnosticProvider( $diagnostics );
		$service     = new TroubleshootingService( $this->passing_local_service(), new ProviderRegistry( array( $provider ) ) );

		$service->diagnose(
			'gh',
			$credential ? $provider_input : null,
			$credential ? null : $provider_input
		);

		$result = $diagnostics->results[ $credential ? 0 : 1 ];
		self::assertSame( $failure, $result->failure );

		$line = $this->capture->snapshot()['entries'][0]['line'];
		self::assertSame(
			'[ran-booster] provider diagnostic operation failed {"provider":"gh","step":"provider_diagnostics","exception_class":"LogicException","exception_code":"' . $code . '"}',
			$line
		);
		self::assertStringNotContainsString( self::SECRET_CANARY, $line );
		self::assertStringNotContainsString( $provider_input, $line );
	}

	/** @return iterable<string, array{bool,string}> */
	public static function escaping_failures(): iterable {
		yield 'diagnostics' => array( false, 'provider_diagnostics' );
		yield 'webhook readiness' => array( true, 'provider_webhook_readiness' );
	}

	#[DataProvider( 'escaping_failures' )]
	public function test_escaping_provider_failure_is_logged_only_at_the_core_boundary( bool $readiness, string $step ): void {
		$failure     = new LogicException( self::SECRET_CANARY, 75 );
		$diagnostics = new class( $failure, $readiness ) implements ProviderDiagnostics {
			public function __construct( private Throwable $failure, private bool $fail_readiness ) {
			}

			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );
				if ( ! $this->fail_readiness ) {
					throw $this->failure;
				}

				return array();
			}
		};
		$provider    = new EscapingDiagnosticProvider( $diagnostics, $readiness ? $failure : null );
		$payload     = ( new TroubleshootingService( $this->passing_local_service(), new ProviderRegistry( array( $provider ) ) ) )->diagnose( 'gh', null, null );

		self::assertSame( 'provider_unavailable', $payload['partial_reason'] );
		$line = $this->capture->snapshot()['entries'][0]['line'];
		self::assertSame(
			'[ran-booster] provider diagnostic operation failed {"provider":"gh","step":"' . $step . '","exception_class":"LogicException","exception_code":"75"}',
			$line
		);
		self::assertStringNotContainsString( self::SECRET_CANARY, $line );
	}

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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class EscapingDiagnosticProvider implements RepositoryProvider, WebhookNormalizer {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;

	public function __construct(
		private ProviderDiagnostics $diagnostics,
		private ?Throwable $readiness_failure = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Fixture', 'https://example.test/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->diagnostics;
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return new class() implements ProviderWebhookPolicy {
			public function get_provider(): ProviderCode {
				return ProviderCode::parse( 'gh' );
			}
			public function get_retained_headers(): array {
				return array();
			}
			public function get_signature_header(): string {
				return 'x-fixture-signature';
			}
			public function normalize_webhook( array $metadata, mixed $secret ): array {
				unset( $metadata, $secret );
				return array(
					'label'        => '',
					'scope'        => '',
					'target'       => '',
					'authority_id' => '',
					'secret'       => '',
				);
			}
			public function authorize_webhook( \RAN\RepositoryProvider\SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
				unset( $verification, $repository_authority_id, $repository );
				return false;
			}
			public function repository_target_matches( string $target, string $repository_locator ): bool {
				return $target === $repository_locator;
			}
			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );
				return null;
			}
		};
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

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		unset( $request );
		return WebhookEnvelope::ignored();
	}
}
