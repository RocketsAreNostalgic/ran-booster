<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

// Native temporary files exercise the encrypted provider-policy boundary.

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsRuntimeAvailability;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RuntimeException;

final class GitHubCredentialPolicyHostIntegrationTest extends TestCase {

	public function test_constant_credential_enforces_gh_token_name_and_kind_shape(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$legacy = SecretsFileTestFactory::create(
			null,
			array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'a', 36 ) ),
			$catalog
		);
		self::assertNull( $legacy->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE ) );

		$classic_token = 'ghp_' . str_repeat( 'a', 36 );
		$classic       = SecretsFileTestFactory::create(
			null,
			array( 'RAN_BOOSTER_GH_TOKEN' => $classic_token ),
			$catalog
		);
		$credential    = $classic->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE );
		self::assertNotNull( $credential );
		self::assertSame( 'classic', $credential['kind'] );
		self::assertSame( $classic_token, $credential['secret'] );

		$fg_token = 'github_pat_' . str_repeat( 'b', 40 );
		$fg       = SecretsFileTestFactory::create(
			null,
			array(
				'RAN_BOOSTER_GH_TOKEN' => array(
					'kind'  => 'fine-grained',
					'owner' => 'rocketsarenostalgic',
					'token' => $fg_token,
				),
			),
			$catalog
		);
		$fg_mat   = $fg->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE );
		self::assertNotNull( $fg_mat );
		self::assertSame( 'fine-grained', $fg_mat['kind'] );
		self::assertSame( $fg_token, $fg_mat['secret'] );
		self::assertSame( array( 'owner' => 'rocketsarenostalgic' ), $fg_mat['configuration'] );
	}

	public function test_blank_secret_edit_retains_the_existing_token_without_submitted_validation(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-github-legacy-edit-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create this isolated test-owned fixture directory without a WordPress filesystem runtime.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$secrets = SecretsFileTestFactory::create( $path, array(), $catalog );

		try {
			$id = $secrets->save_credential(
				'gh',
				null,
				array(
					'label'         => 'Legacy access',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				'ghp_' . str_repeat( 'a', 36 ),
				true
			);

			$secrets->save_credential(
				'gh',
				$id,
				array(
					'label'         => 'Renamed legacy access',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				null,
				true
			);
			$material = $secrets->credential_material( 'gh', $id );
			self::assertNotNull( $material );
			self::assertSame( 'ghp_' . str_repeat( 'a', 36 ), $material['secret'] );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned temporary fixture during cleanup.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test-owned temporary fixture during cleanup.
				rmdir( $directory );
			}
		}
	}

	public function test_recovery_fitness_rejects_adecryptable_stored_git_hub_prefix_mismatch(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-github-recovery-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create this isolated test-owned fixture directory without a WordPress filesystem runtime.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$secrets = SecretsFileTestFactory::create( $path, array(), $catalog );

		try {
			$id = $secrets->save_credential(
				'gh',
				null,
				array(
					'label'         => 'Legacy mismatched access',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				'github_pat_' . str_repeat( 'a', 40 ),
				false
			);

			self::assertFalse( $secrets->recovery_credentials_fit_at( $path ) );
			$secrets->save_credential(
				'gh',
				$id,
				array(
					'label'         => 'Restored classic access',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				'ghp_' . str_repeat( 'b', 36 ),
				true
			);
			self::assertTrue( $secrets->recovery_credentials_fit_at( $path ) );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned temporary fixture during cleanup.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test-owned temporary fixture during cleanup.
				rmdir( $directory );
			}
		}
	}

	public function test_encrypted_store_preserves_only_the_closed_submitted_token_failure(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-github-input-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create this isolated test-owned fixture directory without a WordPress filesystem runtime.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$secrets = SecretsFileTestFactory::create( $path, array(), $catalog );

		$token = 'github_pat_' . str_repeat( 'a', 40 );
		try {
			$secrets->save_credential(
				'gh',
				null,
				array(
					'label'         => 'Repository access',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				$token,
				true
			);
			self::fail( 'The submitted token prefix mismatch must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $failure->reason );
			// The provider's copy names no token prefix, so it passes the shared display screen and is shown as written.
			self::assertSame( 'This token does not look like a classic personal access token. Choose Fine-grained personal access token if it is a fine-grained token.', $failure->getMessage() );
			self::assertFalse(
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON encoding preserves the exact fixture payload or secret-containment evidence without a WordPress runtime.
				str_contains( (string) json_encode( $failure->getTrace() ), $token ),
				'The submitted token must not survive in the boundary exception trace.'
			);
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned temporary fixture during cleanup.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test-owned temporary fixture during cleanup.
				rmdir( $directory );
			}
		}
	}

	public function test_blueprint_import_rejects_amismatched_decoded_token_before_persistence(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-github-blueprint-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create this isolated test-owned fixture directory without a WordPress filesystem runtime.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$secrets    = SecretsFileTestFactory::create( $path, array(), $catalog );
		$package    = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$credential = new BlueprintCredential(
			'gh',
			'Repository access',
			'classic',
			array( 'owner' => '' ),
			'github_pat_' . str_repeat( 'a', 40 ),
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			)
		);
		$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );

		try {
			$secrets->import_credentials_if_absent( $blueprint, $credential );
			self::fail( 'Blueprint material with a mismatched token prefix must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $failure->reason );
			self::assertFileDoesNotExist( $path );
			self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned temporary fixture during cleanup.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test-owned temporary fixture during cleanup.
				rmdir( $directory );
			}
		}
	}

	/** @return array<string, array{mixed, string, string}> */
	public static function invalid_github_constant_cases(): array {
		$fg_token = 'github_pat_' . str_repeat( 'b', 40 );

		return array(
			'getenv false'       => array(
				false,
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.',
			),
			'empty string'       => array(
				'',
				InvalidCredentialInput::INVALID_SECRET_SHAPE,
				'RAN_BOOSTER_GH_TOKEN must be a non-empty personal access token or associative array.',
			),
			'plain fine-grained' => array(
				$fg_token,
				InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
				'Fine-grained personal access tokens in RAN_BOOSTER_GH_TOKEN must use an associative array with kind, owner, and token.',
			),
			'missing owner'      => array(
				array(
					'kind'  => 'fine-grained',
					'token' => $fg_token,
				),
				InvalidCredentialInput::INVALID_CONFIGURATION,
				"Enter the GitHub user or organisation selected as the token's resource owner, not an email address.",
			),
		);
	}

	#[DataProvider( 'invalid_github_constant_cases' )]
	public function test_invalid_github_constant_keeps_saved_profiles_working_and_fails_closed_on_constant_execution(
		#[\SensitiveParameter] mixed $constant_value,
		string $expected_reason,
		string $expected_message
	): void {
		require_once dirname( __DIR__ ) . '/Secrets/MaterialTagWordPressFunctions.php';

		$directory = sys_get_temp_dir() . '/ran-booster-github-invalid-const-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );

		try {
			$saved_token = 'ghp_' . str_repeat( 'a', 36 );
			$writer      = SecretsFileTestFactory::create( $path, array(), $catalog );
			$saved_id    = $writer->save_credential(
				'gh',
				null,
				array(
					'label'         => 'Saved classic token',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				$saved_token,
				true
			);

			$secrets = SecretsFileTestFactory::create(
				$path,
				array( 'RAN_BOOSTER_GH_TOKEN' => $constant_value ),
				$catalog
			);

			$profiles = $secrets->credential_profiles( 'gh' );
			self::assertSame( array( $saved_id ), array_keys( $profiles ) );
			self::assertSame( $profiles, $secrets->credential_profiles_including_temporary( 'gh' ) );
			self::assertNull( $secrets->constant_credential_profile( 'gh' ) );
			self::assertNull( $secrets->credential_material_tag( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			$invalid = $secrets->invalid_constant_credential( 'gh' );
			self::assertSame(
				array(
					'message'        => $expected_message,
					'constant_names' => array( 'RAN_BOOSTER_GH_TOKEN' ),
				),
				$invalid
			);
			self::assertStringNotContainsString( 'github_pat_', $invalid['message'] );

			// Saved credentials stay usable while direct constant resolution fails closed.
			self::assertTrue( $secrets->has_available_credential( 'gh', $saved_id ) );
			self::assertSame( $saved_token, $secrets->credential_material( 'gh', $saved_id )['secret'] ?? null );
			self::assertFalse( $secrets->has_available_credential( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			self::assertFalse( $secrets->has_available_credential( 'gh', null ) );
			self::assertFalse( $secrets->has_available_credential( 'gh', '' ) );

			foreach ( array( SecretsFile::CONSTANT_PROFILE, '', null ) as $target_id ) {
				try {
					$secrets->credential_material( 'gh', $target_id );
					self::fail( 'Direct constant material resolution must fail closed for invalid constant values.' );
				} catch ( InvalidCredentialInput $failure ) {
					self::assertSame( $expected_reason, $failure->reason );
					self::assertSame( $expected_message, $failure->getMessage() );
					self::assertFalse(
						// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Secret-containment proof without a WordPress runtime.
						str_contains( (string) json_encode( $failure->getTrace() ), 'github_pat_' ),
						'Invalid constant values must not survive in the boundary exception trace.'
					);
				}
			}

			// Unavailable encrypted storage runtime still keeps projection non-fatal and surfaces the safe error.
			$unavailable = new SecretsFile(
				path: '/nonexistent/ran-booster-store.json',
				constants: array( 'RAN_BOOSTER_GH_TOKEN' => $constant_value ),
				provider_policies: $catalog,
				availability: new SecretsRuntimeAvailability( false, false )
			);
			self::assertSame( array(), $unavailable->credential_profiles( 'gh' ) );
			self::assertNull( $unavailable->constant_credential_profile( 'gh' ) );
			self::assertSame(
				array(
					'message'        => $expected_message,
					'constant_names' => array( 'RAN_BOOSTER_GH_TOKEN' ),
				),
				$unavailable->invalid_constant_credential( 'gh' )
			);
			self::assertFalse( $unavailable->has_available_credential( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			self::assertFalse( $unavailable->has_available_credential( 'gh', null ) );
			foreach ( array( SecretsFile::CONSTANT_PROFILE, null ) as $target_id ) {
				try {
					$unavailable->credential_material( 'gh', $target_id );
					self::fail( 'Unavailable runtime must still fail closed on invalid constants.' );
				} catch ( InvalidCredentialInput $failure ) {
					self::assertSame( $expected_reason, $failure->reason );
					self::assertSame( $expected_message, $failure->getMessage() );
				}
			}
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned temporary fixture during cleanup.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test-owned temporary fixture during cleanup.
				rmdir( $directory );
			}
		}
	}

	public function test_invalid_constant_screening_blocks_secret_bearing_and_arbitrary_throwable_messages(): void {
		$leaked_input_token   = 'ghp_' . str_repeat( 'z', 36 );
		$leaked_runtime_token = 'ghp_' . str_repeat( 'q', 36 );

		$policy_for = static function ( \Closure $thrower ): ProviderCredentialPolicy {
			return new class( $thrower ) implements ProviderCredentialPolicy {
				public function __construct( private readonly \Closure $thrower ) {}

				public function get_provider(): ProviderCode {
					return ProviderCode::parse( 'gh' );
				}

				public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
					unset( $metadata );

					return array(
						'label'         => 'Fixture',
						'kind'          => 'classic',
						'configuration' => array(),
						'secret'        => is_string( $secret ) ? $secret : '',
					);
				}

				public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
					unset( $metadata, $secret );
				}

				public function get_constant_names(): array {
					return array( 'RAN_BOOSTER_GH_TOKEN' );
				}

				public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
					unset( $constants );
					( $this->thrower )();
					return null;
				}
			};
		};

		// 1. Secret-bearing InvalidCredentialInput message is screened by FailureText::display() to fixed generic copy.
		$input_catalog = new ProviderSecretPolicyCatalog();
		$input_catalog->register(
			ProviderCode::parse( 'gh' ),
			$policy_for(
				static function () use ( $leaked_input_token ): void {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic hostile provider message used to verify FailureText screening.
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Rejected secret ' . $leaked_input_token );
				}
			),
			null
		);
		$input_secrets = SecretsFileTestFactory::create( null, array( 'RAN_BOOSTER_GH_TOKEN' => $leaked_input_token ), $input_catalog );
		$input_error   = $input_secrets->invalid_constant_credential( 'gh' );
		self::assertSame(
			array(
				'message'        => 'The credential settings were not accepted. Check them and try again.',
				'constant_names' => array( 'RAN_BOOSTER_GH_TOKEN' ),
			),
			$input_error
		);
		self::assertStringNotContainsString( $leaked_input_token, $input_error['message'] );

		// 2. Arbitrary RuntimeException message never crosses the boundary in projection or direct execution.
		$runtime_catalog = new ProviderSecretPolicyCatalog();
		$runtime_catalog->register(
			ProviderCode::parse( 'gh' ),
			$policy_for(
				static function () use ( $leaked_runtime_token ): void {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic hostile provider message used to verify boundary redaction.
					throw new RuntimeException( 'Internal provider crash ' . $leaked_runtime_token );
				}
			),
			null
		);
		$runtime_secrets = SecretsFileTestFactory::create( null, array( 'RAN_BOOSTER_GH_TOKEN' => $leaked_runtime_token ), $runtime_catalog );
		self::assertSame( array(), $runtime_secrets->credential_profiles( 'gh' ) );
		self::assertNull( $runtime_secrets->constant_credential_profile( 'gh' ) );
		self::assertFalse( $runtime_secrets->has_available_credential( 'gh', SecretsFile::CONSTANT_PROFILE ) );
		self::assertFalse( $runtime_secrets->has_available_credential( 'gh', null ) );
		$runtime_error = $runtime_secrets->invalid_constant_credential( 'gh' );
		self::assertSame(
			array(
				'message'        => 'Provider credential constants could not be validated.',
				'constant_names' => array( 'RAN_BOOSTER_GH_TOKEN' ),
			),
			$runtime_error
		);
		self::assertStringNotContainsString( $leaked_runtime_token, $runtime_error['message'] );
		self::assertStringNotContainsString( 'Internal provider crash', $runtime_error['message'] );

		try {
			$runtime_secrets->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE );
			self::fail( 'Unexpected constant provider throwables must fail closed with generic RuntimeException.' );
		} catch ( RuntimeException $failure ) {
			self::assertNotInstanceOf( InvalidCredentialInput::class, $failure );
			self::assertSame( 'Provider credential constants could not be validated.', $failure->getMessage() );
			self::assertStringNotContainsString( $leaked_runtime_token, $failure->getMessage() );
		}
	}
}
