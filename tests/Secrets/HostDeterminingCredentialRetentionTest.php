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
				};
			}
		};

		$registry = new ProviderRegistry( array(), $catalog );
		$registry->register( $provider );

		return SecretsFileTestFactory::create( $this->path, array(), $catalog );
	}
}
