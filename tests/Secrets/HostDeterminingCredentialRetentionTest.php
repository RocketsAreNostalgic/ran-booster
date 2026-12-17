<?php
/**
 * Storage-boundary tests for host-determining credential field secret-retention enforcement.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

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
 * host-determining configuration field changes, across direct, admin, and CLI callers.
 */
final class HostDeterminingCredentialRetentionTest extends TestCase {

	private string $directory = '';
	private string $path      = '';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$this->directory = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-host-field-' . bin2hex( random_bytes( 8 ) );
		$this->path      = $this->directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the isolated temporary directory for this secrets fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		InMemorySiteKeyStore::reset( $this->path );
		foreach ( array( $this->path, $this->path . '.lock' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable test fixture files.
				unlink( $file );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable test fixture directory.
			rmdir( $this->directory );
		}
		parent::tearDown();
	}

	public function test_blank_secret_allows_non_host_edits_and_refuses_host_determining_changes(): void {
		$secrets = $this->create_registered_secrets();

		$id           = $secrets->save_credential(
			'selfhosted',
			'cred_selfhosted',
			array(
				'label'         => 'Initial instance',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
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
				array(
					'label'         => 'Updated label ' . $owner,
					'kind'          => 'self-hosted',
					'configuration' => array(
						'instance_url' => 'https://git.one.example',
						'owner'        => $owner,
					),
				),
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
		$refused_mutations = array(
			'altered host URL'       => array(
				'label'         => 'Mutated host',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'instance_url' => 'https://git.two.example',
					'owner'        => 'gamma',
				),
			),
			'removed host URL'       => array(
				'label'         => 'Removed host',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'owner' => 'gamma',
				),
			),
			'switched kind to cloud' => array(
				'label'         => 'Switched kind',
				'kind'          => 'cloud',
				'configuration' => array(
					'owner' => 'gamma',
				),
			),
		);

		foreach ( $refused_mutations as $case => $metadata ) {
			foreach ( array( '', null ) as $blank_secret ) {
				try {
					$secrets->save_credential( 'selfhosted', $id, $metadata, $blank_secret );
					self::fail( 'Expected secret retention to be refused for: ' . $case );
				} catch ( InvalidCredentialInput $failure ) {
					self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $failure->reason );
					self::assertSame( 'Enter the credential secret again when changing a host setting.', $failure->getMessage() );
				}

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
			array(
				'label'         => 'No host yet',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'owner' => 'acme',
				),
			),
			'optional-secret-canary'
		);
		foreach ( array( '', null ) as $blank_secret ) {
			try {
				$secrets->save_credential(
					'selfhosted',
					'cred_optional_host',
					array(
						'label'         => 'Added host',
						'kind'          => 'self-hosted',
						'configuration' => array(
							'instance_url' => 'https://git.added.example',
							'owner'        => 'acme',
						),
					),
					$blank_secret
				);
				self::fail( 'Adding a host-determining field with blank secret must be refused.' );
			} catch ( InvalidCredentialInput $failure ) {
				self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $failure->reason );
			}
		}
		self::assertArrayNotHasKey( 'instance_url', $secrets->credential_material( 'selfhosted', 'cred_optional_host' )['configuration'] ?? array() );

		// 4. Supplying a fresh secret allows changing the host-determining field and rotates the material tag.
		$secrets->save_credential(
			'selfhosted',
			$id,
			array(
				'label'         => 'Migrated instance',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'instance_url' => 'https://git.two.example',
					'owner'        => 'gamma',
				),
			),
			'fresh-secret-canary'
		);

		$updated = $secrets->credential_material( 'selfhosted', $id );
		self::assertIsArray( $updated );
		self::assertSame( 'fresh-secret-canary', $updated['secret'] );
		self::assertSame( 'https://git.two.example', $updated['configuration']['instance_url'] );
		self::assertNotSame( $original_tag, $secrets->credential_material_tag( 'selfhosted', $id ) );
	}

	public function test_unknown_provider_or_kind_policy_fails_closed_on_configuration_or_kind_changes(): void {
		// 1. Unregistered provider: label-only edit preserves secret, but any config or kind edit refuses secret retention.
		$empty_catalog = new ProviderSecretPolicyCatalog();
		$unregistered  = SecretsFileTestFactory::create( $this->path, array(), $empty_catalog );
		$unregistered->save_credential(
			'offline',
			'cred_offline',
			array(
				'label'         => 'Offline initial',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
			'offline-secret-canary'
		);

		$unregistered->save_credential(
			'offline',
			'cred_offline',
			array(
				'label'         => 'Offline renamed only',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
			''
		);
		self::assertSame( 'Offline renamed only', $unregistered->credential_material( 'offline', 'cred_offline' )['label'] ?? null );
		self::assertSame( 'offline-secret-canary', $unregistered->credential_material( 'offline', 'cred_offline' )['secret'] ?? null );

		$refused_unregistered = array(
			'config change on unregistered provider' => array(
				'label'         => 'Offline config mutated',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => 'https://git.two.example',
					'owner'        => 'acme',
				),
			),
			'non-host-looking config change on unregistered provider' => array(
				'label'         => 'Offline owner mutated',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'beta',
				),
			),
			'kind change on unregistered provider'   => array(
				'label'         => 'Offline kind mutated',
				'kind'          => 'oauth',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
		);
		foreach ( $refused_unregistered as $case => $metadata ) {
			foreach ( array( '', null ) as $blank_secret ) {
				try {
					$unregistered->save_credential( 'offline', 'cred_offline', $metadata, $blank_secret );
					self::fail( 'Expected fail-closed secret retention refusal for: ' . $case );
				} catch ( InvalidCredentialInput $failure ) {
					self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $failure->reason );
				}
			}
		}

		// 2. Registered provider with an unregistered/legacy kind also fails closed on config or kind change.
		$secrets = $this->create_registered_secrets();
		$secrets->save_credential(
			'selfhosted',
			'cred_legacy_kind',
			array(
				'label'         => 'Legacy kind record',
				'kind'          => 'legacy-unregistered',
				'configuration' => array(
					'endpoint' => 'https://legacy.one.example',
				),
			),
			'legacy-secret-canary'
		);

		foreach ( array(
			'config change on unregistered kind' => array(
				'label'         => 'Legacy mutated',
				'kind'          => 'legacy-unregistered',
				'configuration' => array(
					'endpoint' => 'https://legacy.two.example',
				),
			),
			'switching from unregistered kind to registered fixed-host kind' => array(
				'label'         => 'Legacy switched to cloud',
				'kind'          => 'cloud',
				'configuration' => array(
					'endpoint' => 'https://legacy.one.example',
				),
			),
		) as $case => $metadata ) {
			try {
				$secrets->save_credential( 'selfhosted', 'cred_legacy_kind', $metadata, '' );
				self::fail( 'Expected fail-closed secret retention refusal for: ' . $case );
			} catch ( InvalidCredentialInput $failure ) {
				self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $failure->reason );
			}
		}
	}

	public function test_switching_between_host_determining_kinds_with_identical_field_keys_refuses_secret_retention(): void {
		$secrets = $this->create_registered_secrets();
		$secrets->save_credential(
			'selfhosted',
			'cred_same_keys',
			array(
				'label'         => 'Self-hosted PAT',
				'kind'          => 'self-hosted',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
			'same-keys-secret-canary'
		);

		foreach ( array( '', null ) as $blank_secret ) {
			try {
				$secrets->save_credential(
					'selfhosted',
					'cred_same_keys',
					array(
						'label'         => 'Self-hosted OAuth',
						'kind'          => 'self-hosted-oauth',
						'configuration' => array(
							'instance_url' => 'https://git.one.example',
							'owner'        => 'acme',
						),
					),
					$blank_secret
				);
				self::fail( 'Switching between host-determining kinds with identical keys must refuse secret retention.' );
			} catch ( InvalidCredentialInput $failure ) {
				self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $failure->reason );
				self::assertSame( 'Enter the credential secret again when changing a host setting.', $failure->getMessage() );
			}
		}

		// Supplying a fresh secret permits switching between the two host-determining kinds.
		$secrets->save_credential(
			'selfhosted',
			'cred_same_keys',
			array(
				'label'         => 'Self-hosted OAuth',
				'kind'          => 'self-hosted-oauth',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
			'fresh-oauth-secret-canary'
		);
		$saved = $secrets->credential_material( 'selfhosted', 'cred_same_keys' );
		self::assertSame( 'self-hosted-oauth', $saved['kind'] ?? null );
		self::assertSame( 'fresh-oauth-secret-canary', $saved['secret'] ?? null );
	}

	public function test_destroyed_record_guard_takes_precedence_over_host_determining_retention_check(): void {
		$secrets = $this->create_registered_secrets();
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
				array(
					'label'         => 'Resurrection attempt',
					'kind'          => 'self-hosted',
					'configuration' => array(
						'instance_url' => 'https://git.two.example',
					),
				),
				''
			);
			self::fail( 'Destroyed credential secret retention must fail closed.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'A destroyed repository credential secret cannot be retained.', $failure->getMessage() );
		}
	}

	public function test_kind_change_with_retained_secret_revalidates_against_new_kind_format(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$provider = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'patcheck' ),
					'PAT Check',
					'https://patcheck.example/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', 'ghp_...', array() ),
							new CredentialKindMetadata( 'fine-grained', 'Fine-grained PAT', 'Token', 'github_pat_...', array() ),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new class() implements ProviderCredentialPolicy {
					public function get_provider(): ProviderCode {
						return ProviderCode::parse( 'patcheck' );
					}

					public function normalize_credential( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
						return array(
							'label'         => (string) ( $metadata['label'] ?? '' ),
							'kind'          => (string) ( $metadata['kind'] ?? '' ),
							'configuration' => array(),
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

					public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
						if ( 'fine-grained' === ( $metadata['kind'] ?? '' ) && ! str_starts_with( $secret, 'fg_' ) ) {
							throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, 'Secret does not match fine-grained format.' );
						}
					}
				};
			}
		};
		( new ProviderRegistry( array( $provider ), $catalog ) );
		$secrets = SecretsFileTestFactory::create( $this->path, array(), $catalog );
		$id      = $secrets->save_credential(
			'patcheck',
			'cred_pat',
			array(
				'label'         => 'Classic token',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'classic_token_value',
			true
		);

		// Switching between kinds with identical host_determining fields without re-entering secret must re-run format validation.
		try {
			$secrets->save_credential(
				'patcheck',
				$id,
				array(
					'label'         => 'Fine-grained token',
					'kind'          => 'fine-grained',
					'configuration' => array(),
				),
				'',
				true
			);
			self::fail( 'Changing credential kind with a retained mismatched secret must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $failure->reason );
		}
		self::assertSame( 'classic', $secrets->credential_profiles( 'patcheck' )[ $id ]['kind'] ?? null );
	}

	private function create_registered_secrets(): SecretsFile {
		$catalog  = new ProviderSecretPolicyCatalog();
		$provider = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'selfhosted' ),
					'Self Hosted',
					'https://git.example/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'self-hosted',
								'Self-hosted token',
								'Access token',
								'tok_...',
								array(
									new CredentialFieldMetadata(
										'instance_url',
										'Instance URL',
										'url',
										false,
										'https://git.example',
										'API host URL for this instance.',
										true
									),
									new CredentialFieldMetadata(
										'owner',
										'Owner',
										'text',
										false,
										'acme',
										'Default owner namespace.'
									),
								)
							),
							new CredentialKindMetadata(
								'self-hosted-oauth',
								'Self-hosted OAuth token',
								'OAuth token',
								'oauth_...',
								array(
									new CredentialFieldMetadata(
										'instance_url',
										'Instance URL',
										'url',
										false,
										'https://git.example',
										'API host URL for this OAuth instance.',
										true
									),
									new CredentialFieldMetadata(
										'owner',
										'Owner',
										'text',
										false,
										'acme',
										'Default owner namespace.'
									),
								)
							),
							new CredentialKindMetadata(
								'cloud',
								'Cloud token',
								'Access token',
								'tok_...',
								array(
									new CredentialFieldMetadata( 'owner', 'Owner', 'text', false ),
								)
							),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new class() implements ProviderCredentialPolicy {
					public function get_provider(): ProviderCode {
						return ProviderCode::parse( 'selfhosted' );
					}

					public function normalize_credential( array $metadata, mixed $secret ): array {
						$configuration = is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array();
						return array(
							'label'         => (string) ( $metadata['label'] ?? '' ),
							'kind'          => (string) ( $metadata['kind'] ?? '' ),
							'configuration' => $configuration,
							'secret'        => (string) $secret,
						);
					}

					public function get_constant_names(): array {
						return array();
					}

					public function credential_from_constants( array $constants ): ?array {
						unset( $constants );
						return null;
					}

					public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
						unset( $metadata, $secret );
					}
				};
			}
		};

		$registry = new ProviderRegistry( array(), $catalog );
		$registry->register( $provider );

		return SecretsFileTestFactory::create( $this->path, array(), $catalog );
	}
}
