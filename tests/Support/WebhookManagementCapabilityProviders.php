<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\RepositoryWebhookSettingsLink;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;

abstract class WebhookManagementCapabilityProvider implements RepositoryProvider {
	public int $provider_operation_calls = 0;

	public function __construct(
		private readonly string $code,
		private readonly string $label
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( $this->code ), $this->label, 'https://' . $this->code . '.example.test/', $this->label );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );

				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		unset( $request );
		++$this->provider_operation_calls;
		throw new RuntimeException( 'Repository resolution is outside this presentation test.' );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		++$this->provider_operation_calls;
		throw new RuntimeException( 'Archive preparation is outside this presentation test.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
trait SuppliesWebhookLifecycle {
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The fixture implementation of upsert retains the production method contract; these inputs do not affect this controlled result.
	public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		return $this->unexpected_management_operation();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The fixture implementation of check retains the production method contract; these inputs do not affect this controlled result.
	public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->unexpected_management_operation();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The fixture implementation of ping retains the production method contract; these inputs do not affect this controlled result.
	public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->unexpected_management_operation();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The fixture implementation of delete retains the production method contract; these inputs do not affect this controlled result.
	public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		return $this->unexpected_management_operation();
	}

	private function unexpected_management_operation(): RepositoryWebhookOperationResult {
		++$this->provider_operation_calls;
		throw new RuntimeException( 'Capability presence checks must not mutate a remote provider.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class CompleteWebhookManagementCapabilityProvider extends WebhookManagementCapabilityProvider implements RepositoryWebhookLifecycle, RepositoryWebhookSettingsLink, WebhookNormalizer {
	use SuppliesWebhookLifecycle;

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return new InertWebhookPolicy( $this->get_metadata()->code );
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'fixture_webhook_ready', 'Fixture webhook policy is ready.', 'No fixture remediation is required.' );
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		unset( $request );

		return WebhookEnvelope::ignored();
	}

	public function repository_webhook_settings_url( string $locator ): string {
		return 'https://fixture-provider.example.test/' . rawurlencode( $locator ) . '/settings/hooks';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class UnnormalizedWebhookManagementCapabilityProvider extends WebhookManagementCapabilityProvider implements RepositoryWebhookLifecycle {
	use SuppliesWebhookLifecycle;
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class AbsentWebhookManagementCapabilityProvider extends WebhookManagementCapabilityProvider {
}
