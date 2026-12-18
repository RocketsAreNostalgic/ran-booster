<?php
/**
 * Inbound signed webhook verification, scope authorization, and deployment intake processor.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Webhook;

use Closure;
use InvalidArgumentException;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Logging\BoosterLogger;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Package;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Runtime\RuntimeSupport;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

/** Verifies, scope-authorizes, and admits signed provider webhooks and probe deliveries. */
final readonly class WebhookProcessor {

	public function __construct(
		private ProviderRegistry $providers,
		private DeploymentCoordinator $coordinator,
		private SignedWebhookVerifier $verifier,
		private ?WebhookStateStore $webhook_state = null,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null
	) {
	}

	/** @param callable(): array{body: string, headers: array<string, string|list<string>>} $request */
	public function handle( string $provider, callable $request ): WebhookResponse {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return $this->response( 503, 'Webhook processing is unavailable on WordPress Multisite.' );
		}

		$release_replay_claim = null;
		$entered_admission    = false;

		try {
			$provider_code        = ProviderCode::parse( $provider );
			$normalizer           = $this->providers->require_capability( $provider_code, WebhookNormalizer::class );
			$policy               = $normalizer->get_webhook_policy();
			$input                = $request();
			$webhook              = new WebhookRequest( $provider_code, $input['body'], $input['headers'], $this->retained_headers_for( $policy ) );
			$verified             = $this->verifier->verify_with_claim( $webhook, $policy );
			$verification         = $verified['verification'];
			$release_replay_claim = $verified['release_claim'];
			$envelope             = $normalizer->normalize_webhook( $webhook->with_verification( $verification ) );
			if ( count( $envelope->get_events() ) > 32 ) {
				throw new WebhookRejected( 400, 'Webhook event fan-out is too large.', 'event_fanout_exceeded' );
			}

			if ( $envelope->is_probe() ) {
				$repository_id      = $envelope->get_repository_id();
				$payload_repository = $envelope->get_repository();
				$authorizing_ids    = array();
				if ( null !== $repository_id || null !== $payload_repository ) {
					$authorizing_ids = $this->authorize_probe( $provider_code, $verification, $policy, $repository_id, $payload_repository );
					if ( array() === $authorizing_ids ) {
						throw new WebhookRejected( 401, 'Webhook authentication failed.', 'scope_mismatch' );
					}
				}
				BoosterLogger::capture_webhook( 'probe_verified' );
				$this->mark_delivery_verified( $verification, $repository_id, $authorizing_ids );

				return $this->response( 200, 'Webhook verified.' );
			}

			if ( $envelope->is_ignored() ) {
				BoosterLogger::capture_webhook( $envelope->get_reason() ?? 'ignored' );

				return $this->response( 202, 'Webhook accepted.' );
			}

			$verified_deliveries = array();
			foreach ( $envelope->get_events() as $event ) {
				$managed_locators = $this->managed_repository_locators( $provider_code, $event->provider_repository_id );
				if ( array() !== $managed_locators ) {
					$authorizing_ids = $this->authorize_managed_locators( $verification, $policy, $event->provider_repository_id, $managed_locators );
					if ( array() === $authorizing_ids ) {
						throw new WebhookRejected( 401, 'Webhook authentication failed.', 'scope_mismatch' );
					}
					$verified_deliveries[] = array( $event->provider_repository_id, $authorizing_ids );
					continue;
				}

				if ( ! $policy->authorize_webhook( $verification, $event->provider_repository_id, $event->repository ) ) {
					throw new WebhookRejected( 401, 'Webhook authentication failed.', 'scope_mismatch' );
				}
			}
			foreach ( $verified_deliveries as list( $repository_id, $authorizing_ids ) ) {
				$this->mark_delivery_verified( $verification, $repository_id, $authorizing_ids );
			}
			$entered_admission = true;
			$this->coordinator->accept_webhook(
				$envelope->get_events(),
				hash( 'sha256', $webhook->get_body() )
			);

			return $this->response( 202, 'Webhook accepted.' );
		} catch ( WebhookRejected $exception ) {
			$reason = $exception->get_reason() ?? 'rejected';
			// An unreadable secrets store is Booster's fault, so the provider may retry; every other refusal stays 401.
			$status = 'secret_store_unavailable' === $reason ? 503 : $this->rejection_status( $exception->get_status_code() );
			BoosterLogger::capture_webhook( $reason );
			$this->record_intake_rejection( $provider_code, $reason );
			if ( in_array( $reason, DeploymentCoordinator::REJECTED_DELIVERY_REASONS, true ) ) {
				$this->coordinator->record_rejected_delivery( $provider, $reason );
			}

			return $this->response(
				$status,
				$this->rejection_message( $status )
			);
		} catch ( InvalidProviderCode | UnknownProvider | UnsupportedProviderCapability ) {
			BoosterLogger::capture_webhook( 'provider_not_found' );
			return $this->response( 404, 'Webhook provider not found.' );
		} catch ( DeploymentStorageFailure $failure ) {
			if ( $failure->is_delivery_conflict() ) {
				BoosterLogger::capture_webhook( 'delivery_conflict' );
				return $this->response( 409, 'Webhook delivery conflict.' );
			}
			// Release only confirmed pre-commit retryable failures; retain the claim if commit outcome is uncertain or already durable.
			if ( ! $failure->is_commit_failure() && ! ( $entered_admission && $this->coordinator->last_webhook_admission_committed() ) ) {
				$this->release_replay_claim( $release_replay_claim );
			}

			BoosterLogger::capture_webhook( $failure->is_database_unsupported() ? 'database_unsupported' : ( $failure->is_capacity_exhausted() ? 'capacity_exhausted' : 'storage_failure' ) );
			return $failure->is_database_unsupported() || $failure->is_capacity_exhausted()
				? $this->response( 503, 'Webhook processing is temporarily unavailable.' )
				: $this->response( 500, 'Webhook processing failed.' );
		} catch ( CredentialShapedRef ) {
			BoosterLogger::capture_webhook( 'configured_ref_refused' );
			return $this->response( 400, 'Invalid webhook request.' );
		} catch ( InvalidArgumentException ) {
			BoosterLogger::capture_webhook( 'invalid_request' );
			return $this->response( 400, 'Invalid webhook request.' );
		} catch ( Throwable ) {
			if ( ! ( $entered_admission && $this->coordinator->last_webhook_admission_committed() ) ) {
				$this->release_replay_claim( $release_replay_claim );
			}
			BoosterLogger::capture_webhook( 'processing_failure' );
			return $this->response( 500, 'Webhook processing failed.' );
		}
	}

	/** @return list<string> */
	private function retained_headers_for( ProviderWebhookPolicy $policy ): array {
		$headers          = $policy->get_retained_headers();
		$signature_header = str_replace( '_', '-', strtolower( trim( $policy->get_signature_header() ) ) );
		if ( '' !== $signature_header && ! in_array( $signature_header, $headers, true ) ) {
			$headers[] = $signature_header;
		}

		return $headers;
	}

	/**
	 * Persist only the closed rejection reason and UTC timestamp for this provider,
	 * subject to WebhookStateStore's single-slot overwrite and write-rate throttle.
	 */
	private function record_intake_rejection( ProviderCode $provider_code, string $reason ): void {
		if ( null === $this->webhook_state ) {
			return;
		}
		try {
			$this->webhook_state->record_rejected(
				$provider_code->value,
				$reason,
				WebhookStateStore::now_utc()
			);
		} catch ( Throwable ) {
			// Best-effort diagnostic retention must never alter or block the webhook response.
			return;
		}
	}

	/**
	 * Record a passive inbound verification timestamp and verifying secret ID
	 * whenever Core cryptographically verifies and authorizes a signed ping or
	 * push for this repository (works identically for Booster-created and
	 * hand-made webhooks).
	 *
	 * @param list<string> $authorizing_secret_ids
	 */
	private function mark_delivery_verified(
		SignedWebhookVerification $verification,
		?string $repository_id,
		array $authorizing_secret_ids
	): void {
		if ( null === $this->webhook_state
			|| null === $repository_id
			|| '' === trim( $repository_id )
			|| array() === $authorizing_secret_ids
		) {
			return;
		}
		$verifying_secret_id = 1 === count( $authorizing_secret_ids ) ? $authorizing_secret_ids[0] : null;
		try {
			$write = $this->webhook_state->record_verified(
				$verification->get_provider()->value,
				$repository_id,
				WebhookStateStore::now_utc(),
				$verifying_secret_id
			);
		} catch ( Throwable ) {
			// Recording is best effort; the delivery response never depends on it.
			$write = WebhookStateStore::WRITE_FAILED;
		}
		if ( WebhookStateStore::WRITE_UNCHANGED === $write ) {
			return;
		}
		BoosterLogger::log(
			WebhookStateStore::WRITE_APPLIED === $write ? 'Webhook delivery verified the repository webhook.' : 'Webhook delivery verification could not be recorded.',
			array( 'provider' => $verification->get_provider()->value )
		);
	}

	/**
	 * Resolve every matched secret ID that authorizes a repository-identifying
	 * probe against Core's trusted managed repository storage, or an empty list
	 * when authorization fails.
	 *
	 * @return list<string>
	 */
	private function authorize_probe(
		ProviderCode $provider_code,
		SignedWebhookVerification $verification,
		ProviderWebhookPolicy $policy,
		?string $repository_id,
		?string $payload_repository
	): array {
		if ( null === $repository_id ) {
			return array();
		}

		try {
			$managed_locators = $this->managed_repository_locators( $provider_code, $repository_id );
		} catch ( DeploymentStorageFailure ) {
			return array();
		}
		if ( array() === $managed_locators ) {
			return array();
		}
		if ( null !== $payload_repository ) {
			$matches_managed = false;
			foreach ( $managed_locators as $managed_locator ) {
				if ( $policy->repository_target_matches( $managed_locator, $payload_repository ) ) {
					$matches_managed = true;
					break;
				}
			}
			if ( ! $matches_managed ) {
				return array();
			}
		}

		return $this->authorize_managed_locators( $verification, $policy, $repository_id, $managed_locators );
	}

	/**
	 * Authorize a verified delivery against every trusted managed repository
	 * locator and return every matched secret ID that individually authorizes all
	 * of them, or an empty list when authorization fails.
	 *
	 * @param non-empty-list<string> $managed_locators
	 * @return list<string>
	 */
	private function authorize_managed_locators(
		SignedWebhookVerification $verification,
		ProviderWebhookPolicy $policy,
		string $repository_id,
		array $managed_locators
	): array {
		// Always authorize managed deliveries against Core's trusted managed locator(s), never an unverified payload locator.
		foreach ( $managed_locators as $locator ) {
			if ( ! $policy->authorize_webhook( $verification, $repository_id, $locator ) ) {
				return array();
			}
		}

		return $this->authorizing_secret_ids( $verification, $policy, $repository_id, $managed_locators );
	}

	/**
	 * Resolve every trusted managed-package repository locator bound to this
	 * provider and stable repository ID from Core storage, preserving exact
	 * provider locators verbatim.
	 *
	 * @return list<string>
	 * @throws DeploymentStorageFailure When managed-package storage cannot be read.
	 */
	private function managed_repository_locators( ProviderCode $provider_code, string $repository_id ): array {
		$packages = array();
		try {
			if ( null !== $this->plugins ) {
				$packages = array_merge( $packages, $this->plugins->all_deployment_plugins() );
			}
			if ( null !== $this->themes ) {
				$packages = array_merge( $packages, $this->themes->all_deployment_themes() );
			}
		} catch ( Throwable $failure ) {
			if ( ( $failure instanceof PackageStorageFailure || $failure instanceof DeploymentStorageFailure )
				&& $failure->is_database_unsupported()
			) {
				throw DeploymentStorageFailure::unsupported_database();
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe message with internal exception cause preserved for diagnostics; never rendered.
			throw DeploymentStorageFailure::unavailable( $failure );
		}

		$locators = array();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package || $package->get_provider_code() !== $provider_code->value ) {
				continue;
			}
			$managed_id = $package->get_provider_repository_id();
			if ( ! is_string( $managed_id ) || '' === trim( $managed_id ) || ! hash_equals( $managed_id, $repository_id ) ) {
				continue;
			}
			$locator = (string) $package->get_repository();
			if ( '' !== trim( $locator ) && ! in_array( $locator, $locators, true ) ) {
				$locators[] = $locator;
			}
		}

		return $locators;
	}

	/**
	 * Return every matched secret ID that individually authorizes every supplied
	 * repository locator under the provider's webhook policy.
	 *
	 * @param non-empty-list<string> $locators
	 * @return list<string>
	 */
	private function authorizing_secret_ids(
		SignedWebhookVerification $verification,
		ProviderWebhookPolicy $policy,
		string $repository_id,
		array $locators
	): array {
		$candidates = array();
		foreach ( $verification->get_profiles() as $profile ) {
			$single     = new SignedWebhookVerification( $verification->get_provider(), array( $profile ) );
			$authorized = true;
			foreach ( $locators as $locator ) {
				if ( ! $policy->authorize_webhook( $single, $repository_id, $locator ) ) {
					$authorized = false;
					break;
				}
			}
			if ( $authorized ) {
				$candidates[] = $profile['id'];
			}
		}

		return $candidates;
	}

	/** @param (Closure(): bool)|null $release */
	private function release_replay_claim( ?Closure $release ): void {
		if ( null === $release ) {
			return;
		}
		try {
			$release();
		} catch ( Throwable ) {
			// Best-effort claim release must never mask the retryable failure response.
			return;
		}
	}

	private function rejection_status( int $status ): int {
		if ( in_array( $status, array( 401, 403, 503 ), true ) ) {
			return 401;
		}

		return in_array( $status, array( 400, 401, 413 ), true ) ? $status : 500;
	}

	private function rejection_message( int $status ): string {
		return match ( $status ) {
			400 => 'Invalid webhook request.',
			401 => 'Webhook authentication failed.',
			413 => 'Webhook request is too large.',
			503 => 'Webhook processing is temporarily unavailable.',
			default => 'Webhook request rejected.',
		};
	}

	private function response( int $status, string $message ): WebhookResponse {
		return new WebhookResponse( $status, array( 'message' => $message ) );
	}
}
