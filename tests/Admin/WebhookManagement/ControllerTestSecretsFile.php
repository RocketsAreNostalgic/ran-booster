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

/** Minimal SecretsFile double exposing one credential profile, one assisted webhook secret, and revision-checked delete. */
final class ControllerTestSecretsFile extends SecretsFile {
	/** @var list<array{string, string, int}> */
	public array $deleted_revisions = array();
	public bool $fail_delete        = false;

	public function __construct( private readonly string $secret_id, private readonly string $repository_id ) {
		parent::__construct( '/unused/controller-secrets.php', array() );
	}

	public function assert_managed_storage_ready(): void {
	}

	public function credential_profiles( ProviderCode|string $provider ): array {
		unset( $provider );

		return array( 'cred_1' => WebhookManagementControllerTestCase::credential_profile( 'cred_1', 'Primary token' ) );
	}

	public function webhook_profiles( ProviderCode|string $provider ): array {
		unset( $provider );

		return array( $this->secret_id => WebhookManagementControllerTestCase::webhook_profile_entry( 'Repository secret', 'repository', 'owner/repo', $this->repository_id ) );
	}

	public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
		unset( $provider, $intake );

		return array(
			$this->secret_id => WebhookManagementControllerTestCase::webhook_profile_entry( 'Repository secret', 'repository', 'owner/repo', $this->repository_id, origin: 'assisted' ) + array(
				'revision' => 3,
				'secret'   => 'signed-secret-value-0123456789abcdef',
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
