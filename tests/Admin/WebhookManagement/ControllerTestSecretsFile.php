<?php
/**
 * Shared secrets file test double for webhook management controller tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use RAN\RepositoryProvider\ProviderCode;
use RAN\Secrets\SecretsFile;

final class ControllerTestSecretsFile extends SecretsFile {
	/** @var list<array{string, string, int}> */
	public array $deleted_revisions = array();
	public bool $fail_delete        = false;

	public function __construct( private readonly string $secret_id, private readonly string $repository_id ) {
		parent::__construct( '/unused/controller-secrets.php', array() );
	}

	public function assert_managed_storage_ready(): void {
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed credential profiles.
	public function credential_profiles( ProviderCode|string $provider ): array {
		return array(
			'cred_1' => array(
				'id'            => 'cred_1',
				'provider'      => 'gh',
				'label'         => 'Primary token',
				'kind'          => 'fine_grained',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => null,
			),
		);
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook profiles.
	public function webhook_profiles( ProviderCode|string $provider ): array {
		return array(
			$this->secret_id => array(
				'label'        => 'Repository secret',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => $this->repository_id,
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
			),
		);
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook secret material.
	public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
		unset( $provider, $intake );
		return array(
			$this->secret_id => array(
				'label'        => 'Repository secret',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => $this->repository_id,
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
				'revision'     => 3,
				'origin'       => 'assisted',
				'secret'       => 'signed-secret-value-0123456789abcdef',
			),
		);
	}

	public function delete_webhook_if_revision( ProviderCode|string $provider, string $profile_id, int $expected_revision ): bool {
		if ( $this->fail_delete ) {
			throw new \RuntimeException( 'Secrets file is not writable.' );
		}
		$code                      = $provider instanceof ProviderCode ? $provider->value : $provider;
		$this->deleted_revisions[] = array( $code, $profile_id, $expected_revision );

		return true;
	}
}
