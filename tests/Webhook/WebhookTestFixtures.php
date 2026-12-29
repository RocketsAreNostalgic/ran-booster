<?php
/**
 * Shared fixture builders for Webhook unit and admission-boundary tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Webhook;

use BadMethodCallException;
use Closure;
use PHPUnit\Framework\Assert;
use RAN\Deployment\DeploymentCoordinator;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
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
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Webhook\WebhookResponse;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** Provides shared webhook policy, provider, secrets, coordinator, and Standard Webhooks fixtures. */
trait WebhookTestFixtures {

	private const array STANDARD_WEBHOOK_HEADERS = array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' );

	protected static function set_global_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install or restore the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = $database;
	}

	protected static function assert_webhook_response( WebhookResponse $response, int $status, string $message, string $label = '' ): void {
		Assert::assertSame( $status, $response->get_status(), $label );
		Assert::assertSame( array( 'message' => $message ), $response->get_data(), $label );
	}

	protected static function standard_webhook_secret( #[SensitiveParameter] string $raw_bytes, bool $with_prefix = true ): string {
		$encoded = sodium_bin2base64( $raw_bytes, SODIUM_BASE64_VARIANT_ORIGINAL );

		return $with_prefix ? 'whsec_' . $encoded : $encoded;
	}

	protected static function standard_webhook_signature( string $webhook_id, string $timestamp, string $body, #[SensitiveParameter] string $raw_key ): string {
		return sodium_bin2base64( hash_hmac( 'sha256', $webhook_id . '.' . $timestamp . '.' . $body, $raw_key, true ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/** @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string} */
	protected static function standard_webhook_headers( string $webhook_id, int $timestamp, string $body, #[SensitiveParameter] string $raw_key ): array {
		$ts = (string) $timestamp;

		return array(
			'webhook-id'        => $webhook_id,
			'webhook-timestamp' => $ts,
			'webhook-signature' => 'v1,' . self::standard_webhook_signature( $webhook_id, $ts, $body, $raw_key ),
		);
	}

	/** @return array<string, string> */
	protected static function signed_hub_headers( string $body, #[SensitiveParameter] string $secret, string $header = 'X-Hub-Signature-256' ): array {
		return array( $header => 'sha256=' . hash_hmac( 'sha256', $body, $secret ) );
	}

	/** @return array{scope: string, target: string, authority_id: string, secret: string} */
	protected static function webhook_profile( #[SensitiveParameter] string $secret, string $scope = 'owner', string $target = 'owner', string $authority_id = '' ): array {
		return array(
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => $authority_id,
			'secret'       => $secret,
		);
	}

	/**
	 * @param array<string, string|list<string>> $headers
	 * @return Closure(): array{body: string, headers: array<string, string|list<string>>}
	 */
	protected static function webhook_request_callback( string $body, array $headers ): Closure {
		return static fn (): array => array(
			'body'    => $body,
			'headers' => $headers,
		);
	}

	protected static function webhook_push_event( string $repository = 'owner/example', string $repository_id = '4001', string $branch = 'main', string $commit = '', string $delivery_id = 'delivery-one' ): PushEvent {
		return new PushEvent( ProviderCode::parse( 'gh' ), $repository, $repository_id, $branch, '' !== $commit ? $commit : str_repeat( 'a', 40 ), $delivery_id );
	}

	protected static function standard_webhook_policy( string $provider = 'gl', bool $strict_unused = false ): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return self::scheme_webhook_policy( WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS, 'webhook-signature', self::STANDARD_WEBHOOK_HEADERS, $provider, strict_unused: $strict_unused );
	}

	/**
	 * @param list<string>|null                                              $retained_headers
	 * @param (callable(SignedWebhookVerification, string, string): bool)|null $authorize
	 * @param (callable(string, string): bool)|null                          $target_matches
	 */
	protected static function scheme_webhook_policy(
		?string $scheme = WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
		string $signature_header = 'x-hub-signature-256',
		?array $retained_headers = null,
		string $provider = 'gh',
		?callable $authorize = null,
		?callable $target_matches = null,
		bool $strict_unused = false
	): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		$authorize_cb      = null !== $authorize ? Closure::fromCallable( $authorize ) : null;
		$target_matches_cb = null !== $target_matches ? Closure::fromCallable( $target_matches ) : null;

		return new class( $provider, $scheme, $signature_header, $retained_headers ?? array( $signature_header ), $authorize_cb, $target_matches_cb, $strict_unused ) implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
			/** @param list<string> $retained_headers */
			public function __construct(
				private string $provider,
				private ?string $scheme,
				private string $signature_header,
				private array $retained_headers,
				private ?Closure $authorize,
				private ?Closure $target_matches,
				private bool $strict_unused
			) {}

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
				return $this->scheme ?? throw new RuntimeException( 'Scheme lookup failed.' );
			}

			public function normalize_webhook( array $metadata, #[SensitiveParameter] mixed $secret ): array {
				unset( $metadata, $secret );

				return $this->strict_unused
					? throw new BadMethodCallException( 'Unexpected policy call.' )
					: array(
						'label'        => '',
						'scope'        => 'repository',
						'target'       => '',
						'authority_id' => '',
						'secret'       => '',
					);
			}

			public function authorize_webhook( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
				if ( $this->strict_unused ) {
					throw new BadMethodCallException( 'Unexpected policy call.' );
				}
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
				if ( $this->strict_unused ) {
					throw new BadMethodCallException( 'Unexpected policy call.' );
				}

				return null !== $this->target_matches ? (bool) ( $this->target_matches )( $target, $repository_locator ) : 0 === strcasecmp( $target, $repository_locator );
			}

			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );

				return $this->strict_unused ? throw new BadMethodCallException( 'Unexpected policy call.' ) : null;
			}
		};
	}

	/** @param (callable(WebhookRequest): WebhookEnvelope)|WebhookEnvelope $normalizer_or_envelope */
	protected static function webhook_provider_registry( callable|WebhookEnvelope $normalizer_or_envelope, ProviderWebhookPolicy $policy ): ProviderRegistry {
		$normalizer = $normalizer_or_envelope instanceof WebhookEnvelope
			? static fn (): WebhookEnvelope => $normalizer_or_envelope
			: Closure::fromCallable( $normalizer_or_envelope );

		$provider = new readonly class( $normalizer, $policy ) implements RepositoryProvider, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			public function __construct( private Closure $normalizer, private ProviderWebhookPolicy $policy ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				return ( $this->normalizer )( $request );
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->policy;
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult( ProviderDiagnosticResult::WARNING, 'test.webhook.delivery_unverified', 'Test webhook delivery is not verified.', 'Use a provider test delivery.' );
			}
		};

		return new ProviderRegistry( array( $provider ) );
	}

	/**
	 * @param array<int|string, array<string, mixed>>|Throwable $materials_or_failure
	 * @return SecretsFile&object{calls: int, last_intake: ?bool}
	 */
	protected static function stub_secrets_file( array|Throwable $materials_or_failure ): SecretsFile {
		return new class( $materials_or_failure ) extends SecretsFile {
			public int $calls         = 0;
			public ?bool $last_intake = null;

			/** @param array<int|string, array<string, mixed>>|Throwable $materials_or_failure */
			public function __construct( private array|Throwable $materials_or_failure ) {
				parent::__construct( '/unused/webhook-test-secrets.php', array() );
			}

			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider );
				++$this->calls;
				$this->last_intake = $intake;
				if ( $this->materials_or_failure instanceof Throwable ) {
					throw $this->materials_or_failure;
				}

				// @phpstan-ignore return.type (Verifier tests deliberately pass malformed/non-string profile keys and values to prove fail-closed rejection.)
				return $this->materials_or_failure;
			}
		};
	}

	/**
	 * @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result
	 * @return DeploymentCoordinator&object{calls: int, events: list<PushEvent>, authenticated_body_digest: string, rejected: list<array{string, string}>}
	 */
	protected static function stub_deployment_coordinator( ?array $result = null, ?Throwable $failure = null, bool $committed_before_failure = false ): DeploymentCoordinator {
		return new class( $result, $failure, $committed_before_failure ) extends DeploymentCoordinator {
			public int $calls = 0;
			/** @var list<PushEvent> */
			public array $events                     = array();
			public string $authenticated_body_digest = '';
			/** @var list<array{string, string}> */
			public array $rejected  = array();
			private bool $committed = false;

			/** @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result */
			public function __construct( private ?array $result, private ?Throwable $failure, private bool $committed_before_failure ) {}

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

				return $this->result ?? array(
					'status'           => 'accepted',
					'correlation_id'   => str_repeat( 'a', 32 ),
					'accepted_targets' => 1,
					'runner_status'    => 'scheduled',
				);
			}

			public function last_webhook_admission_committed(): bool {
				return $this->committed;
			}

			public function record_rejected_delivery( string $provider, string $reason ): void {
				$this->rejected[] = array( $provider, $reason );
			}
		};
	}
}
