<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use DirectoryIterator;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsRuntimeAvailability;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RuntimeException;

/** Exercises GitHub credential validation and redaction at the encrypted store boundary. */
final class GitHubCredentialPolicyHostIntegrationTest extends TestCase {

	private ?string $directory = null;

	private static function github_catalog(): ProviderSecretPolicyCatalog {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		return $catalog;
	}

	/** @return array{SecretsFile, string, ProviderSecretPolicyCatalog} */
	private function temporary_store(): array {
		$directory = sys_get_temp_dir() . '/ran-booster-github-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated encrypted store without a WordPress filesystem runtime.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->directory = $directory;
		$path            = $directory . '/secrets.json';
		$catalog         = self::github_catalog();

		return array( SecretsFileTestFactory::create( $path, array(), $catalog ), $path, $catalog );
	}

	/** Remove store artifacts, including hidden files, without following links. */
	#[After]
	protected function remove_temporary_store(): void {
		$directory = $this->directory;
		if ( null === $directory ) {
			return;
		}

		InMemorySiteKeyStore::reset( $directory . '/secrets.json' );
		if ( is_link( $directory ) || ! is_dir( $directory ) ) {
			return;
		}

		foreach ( new DirectoryIterator( $directory ) as $file ) {
			if ( $file->isDot() ) {
				continue;
			}
			$entry = $file->getPathname();
			if ( is_link( $entry ) || is_file( $entry ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only entries in this test's private store.
				unlink( $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty test-owned directory.
		rmdir( $directory );
	}

	/** @return array{label: string, kind: string, configuration: array{owner: string}} */
	private static function classic_metadata( string $label ): array {
		return array(
			'label'         => $label,
			'kind'          => 'classic',
			'configuration' => array( 'owner' => '' ),
		);
	}

	/** Keep raw trace content out of assertion diagnostics. */
	private static function assert_trace_excludes(
		#[\SensitiveParameter] InvalidCredentialInput $failure,
		#[\SensitiveParameter] string $needle,
		string $message
	): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect the native trace without a WordPress runtime.
		$trace = json_encode( $failure->getTrace(), JSON_THROW_ON_ERROR );
		self::assertFalse( str_contains( $trace, $needle ), $message );
	}

	public function test_constant_credential_enforces_gh_token_name_and_kind_shape(): void {
		$catalog = self::github_catalog();
		$legacy  = SecretsFileTestFactory::create(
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
		list( $secrets ) = $this->temporary_store();

		$id = $secrets->save_credential( 'gh', null, self::classic_metadata( 'Legacy access' ), 'ghp_' . str_repeat( 'a', 36 ), true );

		$secrets->save_credential( 'gh', $id, self::classic_metadata( 'Renamed legacy access' ), null, true );
		$material = $secrets->credential_material( 'gh', $id );
		self::assertNotNull( $material );
		self::assertSame( 'ghp_' . str_repeat( 'a', 36 ), $material['secret'] );
	}

	public function test_recovery_fitness_rejects_adecryptable_stored_git_hub_prefix_mismatch(): void {
		list( $secrets, $path ) = $this->temporary_store();

		$id = $secrets->save_credential( 'gh', null, self::classic_metadata( 'Legacy mismatched access' ), 'github_pat_' . str_repeat( 'a', 40 ), false );

		self::assertFalse( $secrets->recovery_credentials_fit_at( $path ) );
		$secrets->save_credential( 'gh', $id, self::classic_metadata( 'Restored classic access' ), 'ghp_' . str_repeat( 'b', 36 ), true );
		self::assertTrue( $secrets->recovery_credentials_fit_at( $path ) );
	}

	public function test_encrypted_store_preserves_only_the_closed_submitted_token_failure(): void {
		list( $secrets ) = $this->temporary_store();

		$token = 'github_pat_' . str_repeat( 'a', 40 );
		try {
			$secrets->save_credential( 'gh', null, self::classic_metadata( 'Repository access' ), $token, true );
			self::fail( 'The submitted token prefix mismatch must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $failure->reason );
			// The provider's copy names no token prefix, so it passes the shared display screen and is shown as written.
			self::assertSame( 'This token does not look like a classic personal access token. Choose Fine-grained personal access token if it is a fine-grained token.', $failure->getMessage() );
			self::assert_trace_excludes( $failure, $token, 'The submitted token must not survive in the boundary exception trace.' );
		}
	}

	public function test_blueprint_import_rejects_amismatched_decoded_token_before_persistence(): void {
		list( $secrets, $path ) = $this->temporary_store();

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

		list( $writer, $path, $catalog ) = $this->temporary_store();

		$saved_token = 'ghp_' . str_repeat( 'a', 36 );
		$saved_id    = $writer->save_credential( 'gh', null, self::classic_metadata( 'Saved classic token' ), $saved_token, true );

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
				self::assert_trace_excludes( $failure, 'github_pat_', 'Invalid constant values must not survive in the boundary exception trace.' );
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
	}

	public function test_invalid_constant_screening_blocks_secret_bearing_and_arbitrary_throwable_messages(): void {
		$leaked_input_token   = 'ghp_' . str_repeat( 'z', 36 );
		$leaked_runtime_token = 'ghp_' . str_repeat( 'q', 36 );

		$policy_for = static function ( #[\SensitiveParameter] \Closure $thrower ): ProviderCredentialPolicy {
			return new class( $thrower ) implements ProviderCredentialPolicy {
				public function __construct( #[\SensitiveParameter] private readonly \Closure $thrower ) {}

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
