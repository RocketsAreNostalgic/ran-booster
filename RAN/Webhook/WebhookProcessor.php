<?php

declare(strict_types=1);

namespace RAN\Webhook;

use InvalidArgumentException;
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Logging\BoosterLogger;
use RAN\Deployment\DeploymentStorageFailure;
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
use Throwable;

/** Verifies, scope-authorizes, and admits signed provider webhooks and probe deliveries. */
final readonly class WebhookProcessor {

	public function __construct(
		private ProviderRegistry $providers,
		private DeploymentCoordinator $coordinator,
		private SignedWebhookVerifier $verifier,
		private ?WebhookStateStore $webhook_state = null
	) {
	}

	/** @param callable(): array{body: string, headers: array<string, string|list<string>>} $request */
	public function handle( string $provider, callable $request ): WebhookResponse {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return $this->response( 503, 'Webhook processing is unavailable on WordPress Multisite.' );
		}

		try {
			$provider_code = ProviderCode::parse( $provider );
			$normalizer    = $this->providers->require_capability( $provider_code, WebhookNormalizer::class );
			$policy        = $normalizer->get_webhook_policy();
			$input         = $request();
			$webhook       = new WebhookRequest( $provider_code, $input['body'], $input['headers'], $policy->get_retained_headers() );
			$verification  = $this->verifier->verify( $webhook, $policy );
			$envelope      = $normalizer->normalize_webhook( $webhook->with_verification( $verification ) );
			if ( count( $envelope->get_events() ) > 32 ) {
				throw new WebhookRejected( 400, 'Webhook event fan-out is too large.', 'event_fanout_exceeded' );
			}

			if ( $envelope->is_probe() ) {
				$repository_id   = $envelope->get_repository_id();
				$repository      = $envelope->get_repository();
				$authorizing_ids = array();
				if ( null !== $repository_id || null !== $repository ) {
					$authorizing_ids = null !== $repository_id && $policy->authorize_webhook( $verification, $repository_id, $repository ?? '' )
						? $this->authorizing_secret_ids( $verification, $policy, $repository_id, $repository )
						: array();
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

				return $this->response( 202, 'Webhook event ignored.' );
			}

			foreach ( $envelope->get_events() as $event ) {

				$authorized = $policy->authorize_webhook( $verification, $event->provider_repository_id, $event->repository );
				if ( ! $authorized ) {
					throw new WebhookRejected( 401, 'Webhook authentication failed.', 'scope_mismatch' );
				}
			}
			foreach ( $envelope->get_events() as $event ) {
				$this->mark_delivery_verified(
					$verification,
					$event->provider_repository_id,
					$this->authorizing_secret_ids( $verification, $policy, $event->provider_repository_id, $event->repository )
				);
			}
			$result = $this->coordinator->accept_webhook(
				$envelope->get_events(),
				hash( 'sha256', $webhook->get_body() )
			);

			return $this->response( 202, 'Webhook accepted.', $result );
		} catch ( WebhookRejected $exception ) {
			$reason = $exception->get_reason() ?? 'rejected';
			// An unreadable secrets store is Booster's fault, so the provider may retry; every other refusal stays 401.
			$status = 'secret_store_unavailable' === $reason ? 503 : $this->rejection_status( $exception->get_status_code() );
			BoosterLogger::capture_webhook( $reason );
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
			BoosterLogger::capture_webhook( 'processing_failure' );
			return $this->response( 500, 'Webhook processing failed.' );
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
	 * Return every matched secret ID that individually authorizes this repository
	 * delivery under the provider's webhook policy.
	 *
	 * @return list<string>
	 */
	private function authorizing_secret_ids(
		SignedWebhookVerification $verification,
		ProviderWebhookPolicy $policy,
		string $repository_id,
		?string $repository
	): array {
		$candidates = array();
		foreach ( $verification->get_profiles() as $profile ) {
			if ( $policy->authorize_webhook( new SignedWebhookVerification( $verification->get_provider(), array( $profile ) ), $repository_id, $repository ?? '' ) ) {
				$candidates[] = $profile['id'];
			}
		}

		return $candidates;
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

	/**
	 * @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result
	 */
	private function response( int $status, string $message, ?array $result = null ): WebhookResponse {
		$data = array( 'message' => $message );

		if ( null !== $result ) {
			$data['status']           = $result['status'];
			$data['correlation_id']   = $result['correlation_id'];
			$data['accepted_targets'] = $result['accepted_targets'];
			$data['runner_status']    = $result['runner_status'];
		}

		return new WebhookResponse( $status, $data );
	}
}
