<?php
/**
 * Bounded webhook rejection exception carrying safe status and closed Core intake reason.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RuntimeException;

/** Rejects an inbound webhook with a bounded HTTP status and optional closed Core intake reason. */
final class WebhookRejected extends RuntimeException {

	/** Core-owned observations; separate from the frozen ProviderFailure vocabulary. */
	public const REASONS = array(
		'provider_not_found',
		'event_fanout_exceeded',
		'delivery_conflict',
		'database_unsupported',
		'capacity_exhausted',
		'storage_failure',
		'configured_ref_refused',
		'invalid_request',
		'processing_failure',
		'rejected',
		'ignored',
		'probe_verified',
		'verification_scheme_unsupported',
		'signature_missing',
		'signature_malformed',
		'signature_mismatch',
		'timestamp_expired',
		'delivery_replayed',
		'secret_store_unavailable',
		'profiles_missing',
		'profile_invalid',
		'profiles_over_limit',
		'secret_invalid',
		'scope_mismatch',
		'request_too_large',
		'payload_invalid',
		'ignored_type',
		'ignored_ref',
		'ignored_deletion',
		'ignored_zero_commits',
	);

	private readonly ?string $reason;

	public function __construct(
		private readonly int $status_code,
		string $safe_message,
		?string $reason = null
	) {
		parent::__construct( $safe_message );
		$this->reason = in_array( $reason, self::REASONS, true ) ? $reason : null;
	}

	public function get_reason(): ?string {
		return $this->reason;
	}

	public function get_status_code(): int {
		return $this->status_code;
	}
}
