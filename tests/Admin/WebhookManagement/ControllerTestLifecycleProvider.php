<?php
/**
 * Shared lifecycle provider test double for webhook management controller tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

final class ControllerTestLifecycleProvider implements RepositoryProvider, RepositoryWebhookLifecycle, WebhookNormalizer {
	use SuppliesProviderDiagnostics;

	/** @var list<string> */
	public array $calls = array();

	/** @var list<array{operation:string,credential_id:?string}> */
	public array $call_credentials = array();

	/** @var array{credential_id:?string,signing_secret:string}|null */
	public ?array $last_upsert = null;

	/** @var list<RepositoryWebhookOperationResult> */
	private array $upsert_results;

	/**
	 * @param list<RepositoryWebhookOperationResult> $upsert_results
	 */
	public function __construct(
		private readonly ?RepositoryWebhookOperationResult $upsert_result = null,
		private readonly ?RepositoryWebhookOperationResult $check_result = null,
		private readonly ?RepositoryWebhookOperationResult $ping_result = null,
		private readonly ?RepositoryWebhookOperationResult $delete_result = null,
		private readonly ?\Throwable $upsert_throw = null,
		private readonly ?\Throwable $check_throw = null,
		private readonly ?\Throwable $ping_throw = null,
		private readonly ?\Throwable $delete_throw = null,
		array $upsert_results = array(),
		private readonly ?ProviderWebhookPolicy $webhook_policy = null
	) {
		$this->upsert_results = $upsert_results;
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}

	public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'upsert';
		$this->call_credentials[] = array(
			'operation'     => 'upsert',
			'credential_id' => $credential_profile_id,
		);
		$this->last_upsert        = array(
			'credential_id'  => $credential_profile_id,
			'signing_secret' => $signing_secret,
		);
		if ( null !== $this->upsert_throw ) {
			throw $this->upsert_throw;
		}
		if ( array() !== $this->upsert_results ) {
			return array_shift( $this->upsert_results );
		}

		return $this->upsert_result ?? WebhookManagementControllerTestCase::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' );
	}

	public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'check';
		$this->call_credentials[] = array(
			'operation'     => 'check',
			'credential_id' => $credential_profile_id,
		);
		if ( null !== $this->check_throw ) {
			throw $this->check_throw;
		}

		return $this->check_result ?? WebhookManagementControllerTestCase::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' );
	}

	public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'ping';
		$this->call_credentials[] = array(
			'operation'     => 'ping',
			'credential_id' => $credential_profile_id,
		);
		if ( null !== $this->ping_throw ) {
			throw $this->ping_throw;
		}

		return $this->ping_result ?? WebhookManagementControllerTestCase::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' );
	}

	public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'delete';
		$this->call_credentials[] = array(
			'operation'     => 'delete',
			'credential_id' => $credential_profile_id,
		);
		if ( null !== $this->delete_throw ) {
			throw $this->delete_throw;
		}

		return $this->delete_result ?? WebhookManagementControllerTestCase::op_result( 'succeeded', 'removed', 'absent', 'unknown', null );
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		unset( $request );

		return WebhookEnvelope::probe( '101' );
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->webhook_policy ?? new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			'test.webhook.delivery_unverified',
			'Test webhook delivery is not verified.',
			'Use a provider test delivery.'
		);
	}
}
