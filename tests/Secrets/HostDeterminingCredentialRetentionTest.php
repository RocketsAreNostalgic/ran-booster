<?php
/**
 * Storage-boundary tests for host-determining credential field secret-retention enforcement.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RuntimeException;

/**
 * Proves SecretsFile::save_credential() refuses secret retention whenever any
 * host-determining configuration field changes, at the storage boundary shared by all callers.
 */
final class HostDeterminingCredentialRetentionTest extends TestCase {

	private string $directory = '';
	private string $path      = '';

	#[Before]
	protected function set_up(): void {
		$directory = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-host-field-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the isolated temporary directory for this secrets fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->directory = $directory;
		$this->path      = $directory . '/ran-booster-store.json';
	}

	#[After]
	protected function tear_down(): void {
		if ( '' !== $this->directory ) {
			InMemorySiteKeyStore::reset( $this->path );
			self::remove_tree( $this->directory );
		}
	}

	/** Remove hidden fixture files too, without following links. */
	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable test fixture files.
			unlink( $path );
		} elseif ( is_dir( $path ) ) {
			$entries = scandir( $path );
			if ( false === $entries ) {
				return;
			}
			foreach ( $entries as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					self::remove_tree( $path . '/' . $entry );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable test fixture directory.
			rmdir( $path );
		}
	}

	/** Owner edits retain the material tag, while moving hosts requires a fresh secret. */
	public function test_blank_secret_allows_non_host_edits_and_refuses_host_determining_changes(): void {
		$secrets = $this->self_hosted_secrets();

		$id           = $secrets->save_credential(
			'selfhosted',
			'cred_selfhosted',
			self::metadata( 'Initial instance', 'self-hosted', self::configuration() ),
			'initial-secret-canary'
		);
		$original_tag = $secrets->credential_material_tag( 'selfhosted', $id );
		self::assertIsString( $original_tag );

		// 1. Editing label and non-host-determining fields with blank or omitted secret retains secret and tag.
		foreach ( array( '', null ) as $index => $blank_secret ) {
			$owner = 0 === $index ? 'beta' : 'gamma';
			$secrets->save_credential(
				'selfhosted',
				$id,
				self::metadata( 'Updated label ' . $owner, 'self-hosted', self::configuration( owner: $owner ) ),
				$blank_secret
			);

			$material = $secrets->credential_material( 'selfhosted', $id );
			self::assertIsArray( $material );
			self::assertSame( 'initial-secret-canary', $material['secret'] );
			self::assertSame( $owner, $material['configuration']['owner'] );
			self::assertSame( 'https://git.one.example', $material['configuration']['instance_url'] );
			self::assertSame( $original_tag, $secrets->credential_material_tag( 'selfhosted', $id ) );
		}

		// 2. Changing, removing, or switching kind away from a host-determining field refuses blank/null secret retention.
		$migrated          = self::configuration( 'https://git.two.example', 'gamma' );
		$refused_mutations = array(
			self::metadata( 'Mutated host', 'self-hosted', $migrated ),
			self::metadata( 'Removed host', 'self-hosted', array( 'owner' => 'gamma' ) ),
			self::metadata( 'Switched kind', 'cloud', array( 'owner' => 'gamma' ) ),
		);

		foreach ( $refused_mutations as $metadata ) {
			foreach ( array( '', null ) as $blank_secret ) {
				self::assert_retention_refused( $secrets, 'selfhosted', $id, $metadata, $blank_secret );

				$material = $secrets->credential_material( 'selfhosted', $id );
				self::assertIsArray( $material );
				self::assertSame( 'initial-secret-canary', $material['secret'] );
				self::assertSame( 'https://git.one.example', $material['configuration']['instance_url'] );
				self::assertSame( $original_tag, $secrets->credential_material_tag( 'selfhosted', $id ) );
			}
		}

		// 3. Adding a host-determining field where none existed also refuses secret retention.
		$secrets->save_credential(
			'selfhosted',
			'cred_optional_host',
			self::metadata( 'No host yet', 'self-hosted', array( 'owner' => 'acme' ) ),
			'optional-secret-canary'
		);
		$added = self::metadata( 'Added host', 'self-hosted', self::configuration( 'https://git.added.example' ) );
		foreach ( array( '', null ) as $blank_secret ) {
			self::assert_retention_refused( $secrets, 'selfhosted', 'cred_optional_host', $added, $blank_secret );
		}
		self::assertArrayNotHasKey( 'instance_url', $secrets->credential_material( 'selfhosted', 'cred_optional_host' )['configuration'] ?? array() );

		// 4. Supplying a fresh secret allows changing the host-determining field and rotates the material tag.
		$secrets->save_credential(
			'selfhosted',
			$id,
			self::metadata( 'Migrated instance', 'self-hosted', $migrated ),
			'fresh-secret-canary'
		);

		$updated = $secrets->credential_material( 'selfhosted', $id );
		self::assertIsArray( $updated );
		self::assertSame( 'fresh-secret-canary', $updated['secret'] );
		self::assertSame( 'https://git.two.example', $updated['configuration']['instance_url'] );
		self::assertNotSame( $original_tag, $secrets->credential_material_tag( 'selfhosted', $id ) );
	}

	/** Without a known policy, only a label change may retain the secret. */
	public function test_unknown_provider_or_kind_policy_fails_closed_on_configuration_or_kind_changes(): void {
		// 1. Unregistered provider: label-only edit preserves secret, but any config or kind edit refuses secret retention.
		$empty_catalog = new ProviderSecretPolicyCatalog();
		$unregistered  = SecretsFileTestFactory::create( $this->path, array(), $empty_catalog );
		$unregistered->save_credential(
			'offline',
			'cred_offline',
			self::metadata( 'Offline initial', 'pat', self::configuration() ),
			'offline-secret-canary'
		);

		$unregistered->save_credential(
			'offline',
			'cred_offline',
			self::metadata( 'Offline renamed only', 'pat', self::configuration() ),
			''
		);
		self::assertSame( 'Offline renamed only', $unregistered->credential_material( 'offline', 'cred_offline' )['label'] ?? null );
		self::assertSame( 'offline-secret-canary', $unregistered->credential_material( 'offline', 'cred_offline' )['secret'] ?? null );

		$refused_unregistered = array(
			self::metadata( 'Offline config mutated', 'pat', self::configuration( 'https://git.two.example' ) ),
			self::metadata( 'Offline owner mutated', 'pat', self::configuration( owner: 'beta' ) ),
			self::metadata( 'Offline kind mutated', 'oauth', self::configuration() ),
		);
		foreach ( $refused_unregistered as $metadata ) {
			foreach ( array( '', null ) as $blank_secret ) {
				self::assert_retention_refused( $unregistered, 'offline', 'cred_offline', $metadata, $blank_secret );
			}
		}

		// 2. Registered provider with an unregistered/legacy kind also fails closed on config or kind change.
		$secrets = $this->self_hosted_secrets();
		$secrets->save_credential(
			'selfhosted',
			'cred_legacy_kind',
			self::metadata( 'Legacy kind record', 'legacy-unregistered', array( 'endpoint' => 'https://legacy.one.example' ) ),
			'legacy-secret-canary'
		);

		foreach ( array(
			self::metadata( 'Legacy mutated', 'legacy-unregistered', array( 'endpoint' => 'https://legacy.two.example' ) ),
			self::metadata( 'Legacy switched to cloud', 'cloud', array( 'endpoint' => 'https://legacy.one.example' ) ),
		) as $metadata ) {
			self::assert_retention_refused( $secrets, 'selfhosted', 'cred_legacy_kind', $metadata, '' );
		}
	}

	/** Identical host keys do not permit reuse across hosted kinds. */
	public function test_switching_between_host_determining_kinds_with_identical_field_keys_refuses_secret_retention(): void {
		$secrets = $this->self_hosted_secrets();
		$secrets->save_credential(
			'selfhosted',
			'cred_same_keys',
			self::metadata( 'Self-hosted PAT', 'self-hosted', self::configuration() ),
			'same-keys-secret-canary'
		);

		$oauth = self::metadata( 'Self-hosted OAuth', 'self-hosted-oauth', self::configuration() );
		foreach ( array( '', null ) as $blank_secret ) {
			self::assert_retention_refused( $secrets, 'selfhosted', 'cred_same_keys', $oauth, $blank_secret );
		}

		// Supplying a fresh secret permits switching between the two host-determining kinds.
		$secrets->save_credential(
			'selfhosted',
			'cred_same_keys',
			$oauth,
			'fresh-oauth-secret-canary'
		);
		$saved = $secrets->credential_material( 'selfhosted', 'cred_same_keys' );
		self::assertSame( 'self-hosted-oauth', $saved['kind'] ?? null );
		self::assertSame( 'fresh-oauth-secret-canary', $saved['secret'] ?? null );
	}

	/** Destruction takes precedence over a simultaneous host change. */
	public function test_destroyed_record_guard_takes_precedence_over_host_determining_retention_check(): void {
		$secrets = $this->self_hosted_secrets();
		$secrets->save_credential(
			'selfhosted',
			'cred_expired',
			array(
				'label'         => 'Expired self-hosted',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
				),
				'self_destruct' => true,
				'destroy_on'    => '2020-01-01',
			),
			'expired-secret-canary'
		);

		try {
			$secrets->save_credential(
				'selfhosted',
				'cred_expired',
				self::metadata( 'Resurrection attempt', 'self-hosted', array( 'instance_url' => 'https://git.two.example' ) ),
				''
			);
			self::fail( 'Destroyed credential secret retention must fail closed.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'A destroyed repository credential secret cannot be retained.', $failure->getMessage() );
		}
	}

	/** Fixed-host changes still require a compatible token format. */
	public function test_kind_change_with_retained_secret_revalidates_against_new_kind_format(): void {
		$secrets = $this->registered_secrets(
			new ProviderMetadata(
				ProviderCode::parse( 'patcheck' ),
				'PAT Check',
				'https://patcheck.example/',
				'Owner',
				new ProviderAdminMetadata(
					array(
						new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', 'Classic token', array() ),
						new CredentialKindMetadata( 'fine-grained', 'Fine-grained PAT', 'Token', 'Fine-grained token', array() ),
					),
					array()
				)
			)
		);
		$id      = $secrets->save_credential(
			'patcheck',
			'cred_pat',
			self::metadata( 'Classic token', 'classic', array() ),
			'classic_token_value',
			true
		);

		// Neither kind selects a host, so the retained token must pass the new format check.
		try {
			$secrets->save_credential(
				'patcheck',
				$id,
				self::metadata( 'Fine-grained token', 'fine-grained', array() ),
				'',
				true
			);
			self::fail( 'Changing credential kind with a retained mismatched secret must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $failure->reason );
		}
		self::assertSame( 'classic', $secrets->credential_profiles( 'patcheck' )[ $id ]['kind'] ?? null );
	}

	/** @return array{instance_url: string, owner: string} */
	private static function configuration( #[\SensitiveParameter] string $url = 'https://git.one.example', #[\SensitiveParameter] string $owner = 'acme' ): array {
		return array(
			'instance_url' => $url,
			'owner'        => $owner,
		);
	}

	/**
	 * @param array<string, string> $configuration
	 * @return array{label: string, kind: string, configuration: array<string, string>}
	 */
	private static function metadata( string $label, string $kind, #[\SensitiveParameter] array $configuration ): array {
		return array(
			'label'         => $label,
			'kind'          => $kind,
			'configuration' => $configuration,
		);
	}

	/** @param array{label: string, kind: string, configuration: array<string, string>} $metadata */
	private static function assert_retention_refused(
		#[\SensitiveParameter] SecretsFile $secrets,
		string $provider,
		string $id,
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] ?string $blank_secret
	): void {
		try {
			$secrets->save_credential( $provider, $id, $metadata, $blank_secret );
			self::fail( 'Expected secret retention to be refused for ' . $metadata['label'] );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $failure->reason );
			self::assertSame( 'Enter the credential secret again when changing a host setting.', $failure->getMessage() );
		}
	}

	/** Both hosted kinds share a host key, while cloud has only an owner. */
	private function self_hosted_secrets(): SecretsFile {
		$fields = array(
			new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', false, 'https://git.example', 'API host URL for this instance.', true ),
			new CredentialFieldMetadata( 'owner', 'Owner', 'text', false, 'acme', 'Default owner namespace.' ),
		);
		$kinds  = array(
			new CredentialKindMetadata( 'self-hosted', 'Self-hosted token', 'Access token', 'tok_...', $fields ),
			new CredentialKindMetadata( 'self-hosted-oauth', 'Self-hosted OAuth token', 'OAuth token', 'oauth_...', $fields ),
			new CredentialKindMetadata( 'cloud', 'Cloud token', 'Access token', 'tok_...', array( new CredentialFieldMetadata( 'owner', 'Owner', 'text', false ) ) ),
		);

		return $this->registered_secrets(
			new ProviderMetadata( ProviderCode::parse( 'selfhosted' ), 'Self Hosted', 'https://git.example/', 'Owner', new ProviderAdminMetadata( $kinds, array() ) )
		);
	}

	/** Register the fixture policy and its host fields through the real provider registry. */
	private function registered_secrets( ProviderMetadata $metadata ): SecretsFile {
		$provider = new class( $metadata ) implements RepositoryProvider, ProviderCredentialPolicySupplier, ProviderCredentialPolicy {
			use SuppliesProviderDiagnostics;

			public function __construct( private ProviderMetadata $metadata ) {
			}

			public function get_metadata(): ProviderMetadata {
				return $this->metadata;
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this;
			}

			public function get_provider(): ProviderCode {
				return $this->metadata->code;
			}

			/** Preserve the submitted configuration for host comparisons. */
			public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
				return array(
					'label'         => (string) ( $metadata['label'] ?? '' ),
					'kind'          => (string) ( $metadata['kind'] ?? '' ),
					'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
					'secret'        => (string) $secret,
				);
			}

			public function get_constant_names(): array {
				return array();
			}

			public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
				unset( $constants );
				return null;
			}

			/** @throws InvalidCredentialInput When the retained token fails the new kind's format. */
			public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
				if ( 'fine-grained' === ( $metadata['kind'] ?? '' ) && ! str_starts_with( $secret, 'fg_' ) ) {
					throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'Secret does not match fine-grained format.' );
				}
			}
		};
		$catalog  = new ProviderSecretPolicyCatalog();
		( new ProviderRegistry( array(), $catalog ) )->register( $provider );

		return SecretsFileTestFactory::create( $this->path, array(), $catalog );
	}
}
