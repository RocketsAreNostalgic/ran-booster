<?php
/**
 * Unit tests for BlueprintRepositoryVerifier credential, identity, rate-limit, and preview-budget invariants.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use Closure;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RuntimeException;
use SplFileInfo;

#[CoversClass( BlueprintRepositoryVerifier::class )]
final class BlueprintRepositoryVerifierTest extends TestCase {
	private string $directory = '';
	private string $path      = '';

	#[Before]
	protected function set_up(): void {
		$this->directory = sys_get_temp_dir() . '/ran-booster-portability-' . bin2hex( random_bytes( 8 ) );
		$this->path      = $this->directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	#[After]
	protected function tear_down(): void {
		if ( '' === $this->directory ) {
			return;
		}
		$this->remove_tree( $this->directory );
		$this->directory = '';
		$this->path      = '';
	}

	public function test_api_four_selected_install_is_verified_in_preview_and_apply(): void {
		self::assertTrue( class_exists( BranchDeploymentRunner::class ) );
		$provider = $this->mock_github_provider( 2 );
		$provider->expects( self::exactly( 2 ) )->method( 'resolve_repository' )->willReturn( $this->github_descriptor() );
		$provider->expects( self::never() )->method( 'prepare_archive' );
		$verifier = new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ) ), $this->createStub( SecretsFile::class ) );
		$item     = $this->install_item( selection: array( 'commit' => str_repeat( 'a', 40 ) ) );
		foreach ( array( $verifier->for_preview(), $verifier ) as $verification ) {
			$result = $verification->verify( $item, null );
			self::assertSame( TargetPackageAction::INSTALL, $result->action );
			self::assertSame( $item->package->selection, $result->package->selection );
		}
	}

	#[DataProvider( 'unsupported_selected_installs' )]
	public function test_selected_install_capability_refuses_before_credential_or_provider_access( int $archive_api, int $commit_length ): void {
		$provider = $this->mock_github_provider( $archive_api );
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$provider->expects( self::never() )->method( 'prepare_archive' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$secrets->expects( self::never() )->method( 'credential_profiles' );
		$secrets->expects( self::never() )->method( 'with_temporary_credential' );
		$verifier = new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ) ), $secrets );
		$item     = $this->install_item( selection: array( 'commit' => str_repeat( 'a', $commit_length ) ) );
		foreach ( array( $verifier->for_preview(), $verifier ) as $verification ) {
			self::assertSame( TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION, $verification->verify( $item, $this->credential(), BlueprintCredentialAction::IMPORT )->reason );
		}
	}

	/** @return iterable<string,array{int,int}> */
	public static function unsupported_selected_installs(): iterable {
		yield 'provider lacks historical archive' => array( 1, 40 );
		yield 'GitHub cannot accept SHA256' => array( 2, 64 );
	}

	#[DataProvider( 'anonymous_retryable_status_provider' )]
	public function test_it_retries_an_anonymous_failure_with_a_temporary_credential_without_persisting_it( int $anonymous_status ): void {
		[$verifier, $provider, $secrets] = $this->verifier( $anonymous_status, 'repository-id' );
		$result                          = $verifier->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT );

		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( TargetPackageReason::NONE, $result->reason );
		self::assertSame( array( $provider->temporary_credential_id ), $provider->credential_ids );
		self::assertNotNull( $provider->temporary_credential_id );
		self::assertNull( $secrets->credential_material( 'gh', $provider->temporary_credential_id ) );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		self::assertFileDoesNotExist( $this->path );
	}

	/** @return iterable<string,array{int}> */
	public static function anonymous_retryable_status_provider(): iterable {
		yield 'access failure (404)' => array( 404 );
		yield 'rate limit (429)' => array( 429 );
	}

	public function test_release_callback_observes_an_imported_temporary_credential_without_persisting_it(): void {
		[$verifier, $provider, $secrets] = $this->verifier( 404, 'repository-id' );
		$observed_id                     = null;
		$observed_private                = true;
		$observed_temporary              = false;
		$callback                        = static function ( BlueprintPlanItem $item, ?string $credential_id, bool $repository_private ) use ( &$observed_id, &$observed_private, &$observed_temporary, $provider, $secrets ): BlueprintPlanItem {
			$observed_id        = $credential_id;
			$observed_private   = $repository_private;
			$observed_temporary = $provider->temporary_credential_id === $credential_id;
			self::assertNotNull( $credential_id );
			self::assertSame(
				array(
					'id'            => $credential_id,
					'provider'      => 'gh',
					'label'         => 'Imported credential',
					'kind'          => 'classic',
					'configuration' => array(),
					'secret'        => self::classic_token(),
					'source'        => 'temporary',
					'immutable'     => true,
				),
				$secrets->credentials_for( 'gh' )->credential_material( $credential_id )
			);
			return $item;
		};

		$result = $verifier->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT, release_reviewer: $callback );
		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( $provider->temporary_credential_id, $observed_id );
		self::assertFalse( $observed_private );
		self::assertTrue( $observed_temporary );
		self::assertNull( $secrets->credential_material( 'gh', $provider->temporary_credential_id ) );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
	}

	#[DataProvider( 'identity_mismatch_modes' )]
	public function test_repository_identity_mismatch_blocks_without_invoking_release_callback( bool $with_import_credential ): void {
		[$verifier] = $this->verifier( 0, 'different-repository-id' );
		$called     = false;
		$result     = $verifier->verify(
			$this->install_item(),
			$with_import_credential ? $this->credential() : null,
			$with_import_credential ? BlueprintCredentialAction::IMPORT : null,
			release_reviewer: static function ( BlueprintPlanItem $item ) use ( &$called ): BlueprintPlanItem {
				$called = true;
				return $item;
			}
		);
		self::assertSame( TargetPackageAction::BLOCKED, $result->action );
		self::assertSame( TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH, $result->reason );
		self::assertFalse( $called );
	}

	/** @return iterable<string,array{bool}> */
	public static function identity_mismatch_modes(): iterable {
		yield 'anonymous lookup' => array( false );
		yield 'imported credential' => array( true );
	}

	/** @param array<string, string> $configuration */
	#[DataProvider( 'transferred_provider_credential_provider' )]
	public function test_transferred_credential_verification_is_provider_neutral( string $provider_code, string $kind, array $configuration, string $secret ): void {
		[$verifier, $provider, $secrets] = $this->verifier( 404, 'repository-id', false, $provider_code, $secret );
		$result                          = $verifier->verify(
			$this->install_item( $provider_code ),
			$this->credential( provider: $provider_code, kind: $kind, configuration: $configuration, secret: $secret ),
			BlueprintCredentialAction::IMPORT
		);
		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertCount( 1, $provider->credential_ids );
		self::assertNotNull( $provider->temporary_credential_id );
		self::assertNull( $secrets->credential_material( $provider_code, $provider->temporary_credential_id ) );
		self::assertSame( array(), $secrets->credential_profiles( $provider_code ) );
	}

	/** @return iterable<string, array{string,string,array<string,string>,string}> */
	public static function transferred_provider_credential_provider(): iterable {
		yield 'GitHub classic' => array( 'gh', 'classic', array( 'owner' => '' ), self::classic_token() );
		yield 'GitHub fine-grained' => array( 'gh', 'fine-grained', array( 'owner' => 'RocketsAreNostalgic' ), implode( '', array( 'github_pat_', 'abcdefghijklmnopqrstuvwxyz0123456789ABCD' ) ) );
		yield 'Bitbucket API token' => array( 'bb', 'api-token', array( 'account_email' => 'canary@example.test' ), 'sentinel-bitbucket-portability-token' );
	}

	public function test_transferred_material_is_attempted_before_an_explicit_target_credential_without_preview_persistence(): void {
		[$verifier, $provider, $secrets] = $this->verifier( 404, 'repository-id' );
		$this->save_github_credential( $secrets );
		$before = $this->read_secrets_file();
		$result = $verifier->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT, 'target-pat' );

		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( TargetPackageReason::NONE, $result->reason );
		self::assertNotNull( $provider->temporary_credential_id );
		self::assertSame( array( $provider->temporary_credential_id ), $provider->credential_ids );
		self::assertNotSame( 'target-pat', $provider->temporary_credential_id );
		self::assertNull( $secrets->credential_material( 'gh', $provider->temporary_credential_id ) );
		self::assertSame( array( 'target-pat' ), array_keys( $secrets->credential_profiles( 'gh' ) ) );
		self::assertSame( $before, $this->read_secrets_file() );
	}

	#[DataProvider( 'repository_privacy_provider' )]
	public function test_it_preserves_an_associated_credential_for_public_and_private_repositories( bool $is_private ): void {
		[$verifier, $provider] = $this->verifier( 0, 'repository-id', $is_private );
		$repository_private    = null;
		$result                = $verifier->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT, null, $repository_private );

		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( array( $provider->temporary_credential_id ), $provider->credential_ids );
		self::assertNotNull( $provider->temporary_credential_id );
		self::assertSame( $is_private, $repository_private );
	}

	/** @return iterable<string, array{bool}> */
	public static function repository_privacy_provider(): iterable {
		yield 'public' => array( false );
		yield 'private' => array( true );
	}

	public function test_it_leaves_a_package_only_public_repository_anonymous(): void {
		[$verifier, $provider] = $this->verifier( 0, 'repository-id' );
		$repository_private    = null;
		$result                = $verifier->verify( $this->install_item(), null, null, null, $repository_private );

		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( array( null ), $provider->credential_ids );
		self::assertFalse( $repository_private );
	}

	#[DataProvider( 'blocked_credential_decision_cases' )]
	public function test_invalid_missing_or_unbound_credentials_block_without_provider_attempt( int $anonymous_failure, bool $managed, ?string $credential_identifier, ?string $credential_secret, ?BlueprintCredentialAction $action, ?string $target_credential_id ): void {
		[$verifier, $provider] = $this->verifier( $anonymous_failure, 'repository-id' );
		$item                  = $managed ? $this->managed_item() : $this->install_item();
		$credential            = null === $credential_identifier ? null : $this->credential( $credential_identifier, $credential_secret ?? self::classic_token() );
		$result                = $verifier->verify( $item, $credential, $action, $target_credential_id );

		self::assertSame( TargetPackageAction::BLOCKED, $result->action );
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $result->reason );
		self::assertSame( array(), $provider->credential_ids );
	}

	/** @return iterable<string, array{int,bool,string|null,string|null,BlueprintCredentialAction|null,string|null}> */
	public static function blocked_credential_decision_cases(): iterable {
		yield 'invalid transferred credential' => array( 0, false, 'example/example.php', 'expired-token', BlueprintCredentialAction::IMPORT, null );
		yield 'missing target choice on package-only row' => array( 0, false, null, null, null, 'deleted-profile' );
		yield 'managed row import bound to another package' => array( 404, true, 'other/other.php', null, BlueprintCredentialAction::IMPORT, null );
		yield 'install import bound to another package' => array( 404, false, 'other/other.php', null, BlueprintCredentialAction::IMPORT, null );
		yield 'credential-bearing row without decision' => array( 0, false, 'example/example.php', null, null, null );
		yield 'credential-bearing row with leave decision' => array( 0, false, 'example/example.php', null, BlueprintCredentialAction::LEAVE, null );
	}

	public function test_it_does_not_resolve_managed_or_protected_rows(): void {
		[$verifier, $provider] = $this->verifier( 502, 'repository-id' );
		$managed               = $this->managed_item();
		$result                = $verifier->verify( $managed, $this->credential() );

		self::assertSame( $managed->package, $result->package );
		self::assertSame( $managed->action, $result->action );
		self::assertSame( $managed->reason, $result->reason );
		self::assertEquals( $result, $verifier->verify( $managed, $this->credential(), BlueprintCredentialAction::LEAVE ) );
		self::assertEquals( $result, $verifier->verify( $managed, $this->credential(), BlueprintCredentialAction::TARGET, 'target-pat' ) );
		self::assertSame( array(), $provider->credential_ids );
	}

	public function test_it_verifies_only_an_explicit_managed_row_import(): void {
		[$verifier, $provider, $secrets] = $this->verifier( 404, 'repository-id' );
		$managed                         = $this->managed_item();
		$repository_private              = null;
		$result                          = $verifier->verify( $managed, $this->credential(), BlueprintCredentialAction::IMPORT, null, $repository_private );

		self::assertSame( $managed->package, $result->package );
		self::assertSame( $managed->action, $result->action );
		self::assertSame( $managed->reason, $result->reason );
		self::assertFalse( $repository_private );
		self::assertSame( array( $provider->temporary_credential_id ), $provider->credential_ids );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		self::assertFileDoesNotExist( $this->path );
	}

	#[DataProvider( 'explicit_target_credential_cases' )]
	public function test_explicit_target_credential_is_used_and_forwarded_to_release_review( bool $with_carried_credential ): void {
		[$verifier, $provider, $secrets] = $this->verifier( 404, 'repository-id' );
		$this->save_github_credential( $secrets );
		$reviewed_credential_id = null;
		$result                 = $verifier->verify(
			$this->install_item(),
			$with_carried_credential ? $this->credential() : null,
			$with_carried_credential ? BlueprintCredentialAction::TARGET : null,
			'target-pat',
			release_reviewer: static function ( BlueprintPlanItem $item, ?string $credential_id, bool $repository_private ) use ( &$reviewed_credential_id ): BlueprintPlanItem {
				self::assertFalse( $repository_private );
				$reviewed_credential_id = $credential_id;
				return $item;
			}
		);
		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( 'target-pat', $reviewed_credential_id );
		self::assertSame( array( 'target-pat' ), $provider->credential_ids );
		self::assertSame( 'target-pat', $provider->temporary_credential_id );
	}

	/** @return iterable<string,array{bool}> */
	public static function explicit_target_credential_cases(): iterable {
		yield 'package-only target profile' => array( false );
		yield 'carried credential target choice' => array( true );
	}

	public function test_wrong_provider_target_choice_blocks_without_any_fallback(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$secrets  = SecretsFileTestFactory::create( $this->path, array(), $catalog );
		$provider = new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 404, 'repository-id' );
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$catalog->register( ProviderCode::parse( 'bb' ), new TemporaryProviderCredentialPolicy( ProviderCode::parse( 'bb' ) ), null );
		$secrets->save_credential(
			'bb',
			'wrong-provider-profile',
			array(
				'label'         => 'Wrong provider token',
				'kind'          => 'api-token',
				'configuration' => array( 'account_email' => 'canary@example.test' ),
			),
			'sentinel-bitbucket-portability-token'
		);

		$verifier = new BlueprintRepositoryVerifier( $registry, $secrets );
		$carried  = $verifier->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::TARGET, 'wrong-provider-profile' );
		self::assertSame( TargetPackageAction::BLOCKED, $carried->action );
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $carried->reason );
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $verifier->verify( $this->install_item(), null, null, 'wrong-provider-profile' )->reason );
		self::assertSame( array(), $provider->credential_ids );
	}

	#[DataProvider( 'descriptor_credential_mismatches' )]
	public function test_each_selected_credential_source_requires_the_exact_descriptor_identity( string $source, ?string $reported_id ): void {
		[$verifier, $provider, $secrets] = $this->verifier( 0, 'repository-id' );
		$this->save_github_credential( $secrets );
		$provider->reported_credential_id = $reported_id;

		if ( 'candidate' === $source ) {
			$result = $verifier->resolve_candidate( new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main', null, 'target-pat' ) );
			self::assertNull( $result['package'] );
			self::assertNull( $result['private'] );
			self::assertSame( TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH, $result['reason'] );
		} else {
			$action = match ( $source ) {
				'import' => BlueprintCredentialAction::IMPORT,
				'target' => BlueprintCredentialAction::TARGET,
				default  => null,
			};
			$result = $verifier->verify( $this->install_item(), 'package' === $source ? null : $this->credential(), $action, 'import' === $source ? null : 'target-pat' );
			self::assertSame( TargetPackageAction::BLOCKED, $result->action );
			self::assertSame( TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH, $result->reason );
		}

		self::assertCount( 1, $provider->credential_ids );
		self::assertNotNull( $provider->credential_ids[0] );
		if ( 'import' === $source ) {
			self::assertNotNull( $provider->temporary_credential_id );
			self::assertNull( $secrets->credential_material( 'gh', $provider->temporary_credential_id ) );
		} else {
			self::assertSame( array( 'target-pat' ), $provider->credential_ids );
		}
		self::assertSame( array( 'target-pat' ), array_keys( $secrets->credential_profiles( 'gh' ) ) );
	}

	/** @return iterable<string, array{string,string|null}> */
	public static function descriptor_credential_mismatches(): iterable {
		foreach ( array( 'package', 'target', 'import', 'candidate' ) as $source ) {
			foreach ( array(
				'missing'      => null,
				'other'        => 'other-profile',
				'case changed' => 'TARGET-PAT',
			) as $label => $id ) {
				yield $source . ': ' . $label => array( $source, $id );
			}
		}
	}

	public function test_anonymous_lookup_cannot_accept_a_credentialed_or_private_descriptor(): void {
		[$verifier, $provider]            = $this->verifier( 0, 'repository-id' );
		$provider->reported_credential_id = 'target-pat';
		self::assertSame( TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH, $verifier->verify( $this->install_item() )->reason );
		self::assertSame( array( null ), $provider->credential_ids );

		[$private_verifier, $private_provider] = $this->verifier( 0, 'repository-id', true );
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $private_verifier->verify( $this->install_item() )->reason );
		self::assertSame( array( null ), $private_provider->credential_ids );
	}

	public function test_public_candidate_retains_existing_constant_profile_support(): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				SecretsFile::CONSTANT_PROFILE => array(
					'id'            => SecretsFile::CONSTANT_PROFILE,
					'provider'      => 'gh',
					'label'         => 'Configured credential',
					'kind'          => 'classic',
					'configuration' => array(),
					'source'        => 'constant',
					'immutable'     => true,
					'configured'    => true,
					'self_destruct' => false,
					'destroy_on'    => null,
				),
			)
		);
		$provider = $this->mock_github_provider();
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturnCallback(
			function ( RepositoryLookupRequest $request ): RepositoryDescriptor {
				self::assertSame( SecretsFile::CONSTANT_PROFILE, $request->credential_id );
				return $this->github_descriptor( is_private: true, credential_id: $request->credential_id );
			}
		);
		$verifier = new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ) ), $secrets );
		$result   = $verifier->resolve_candidate( new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main', null, SecretsFile::CONSTANT_PROFILE ) );

		self::assertNotNull( $result['package'] );
		self::assertTrue( $result['private'] );
		self::assertSame( TargetPackageReason::NONE, $result['reason'] );
	}

	public function test_inactive_provider_blocks_transferred_material_and_cleans_the_temporary_profile(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$secrets  = SecretsFileTestFactory::create( $this->path, array(), $catalog );
		$verifier = new BlueprintRepositoryVerifier( new ProviderRegistry(), $secrets );
		$result   = $verifier->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT );

		self::assertSame( TargetPackageAction::BLOCKED, $result->action );
		self::assertSame( TargetPackageReason::PROVIDER_UNAVAILABLE, $result->reason );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		self::assertFileDoesNotExist( $this->path );
	}

	#[DataProvider( 'anonymous_failure_block_cases' )]
	public function test_anonymous_provider_failures_block_with_the_expected_reason( int $status, bool $has_saved_target, TargetPackageReason $expected_reason ): void {
		[$verifier, $provider, $secrets] = $this->verifier( $status, 'repository-id' );
		if ( $has_saved_target ) {
			$this->save_github_credential( $secrets );
		}
		$result = $verifier->verify( $this->install_item() );

		self::assertSame( TargetPackageAction::BLOCKED, $result->action );
		self::assertSame( $expected_reason, $result->reason );
		self::assertSame( array( null ), $provider->credential_ids );
	}

	/** @return iterable<string, array{int,bool,TargetPackageReason}> */
	public static function anonymous_failure_block_cases(): iterable {
		yield 'access failure without credentials' => array( 404, false, TargetPackageReason::CREDENTIAL_REQUIRED );
		yield 'rate limit with saved target credential' => array( 429, true, TargetPackageReason::CREDENTIAL_REQUIRED );
		yield 'rate limit without credentials' => array( 429, false, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE );
		yield 'temporary provider failure' => array( 502, false, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE );
	}

	public function test_preview_reuses_128_successful_rows_but_next_preview_and_apply_are_fresh(): void {
		[$verifier, $provider] = $this->verifier( 0, 'repository-id' );
		foreach ( array( $verifier->for_preview(), $verifier->for_preview() ) as $preview ) {
			for ( $row = 0; $row < 128; ++$row ) {
				self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $this->install_item() )->action );
			}
		}
		self::assertCount( 2, $provider->credential_ids );
		$verifier->verify( $this->install_item() );
		self::assertCount( 3, $provider->credential_ids );
	}

	public function test_preview_keeps_each_row_identity_check_after_reuse(): void {
		[$verifier, $provider] = $this->verifier( 0, 'repository-id' );
		$preview               = $verifier->for_preview();
		$preview->verify( $this->install_item() );
		$other = $this->install_item( identifier: 'other/other.php', repository_id: 'wrong-id' );

		self::assertSame( TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH, $preview->verify( $other )->reason );
		self::assertCount( 1, $provider->credential_ids );
	}

	public function test_preview_temporary_equivalence_requires_identical_validated_material(): void {
		[$verifier, $provider, $secrets] = $this->verifier( 0, 'repository-id' );
		$preview                         = $verifier->for_preview();
		for ( $row = 0; $row < 128; ++$row ) {
			self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT )->action );
		}
		self::assertCount( 1, $provider->credential_ids );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		self::assertNull( $secrets->credential_material( 'gh', $provider->temporary_credential_id ) );
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $preview->verify( $this->install_item(), $this->credential( secret: self::classic_token( true ) ), BlueprintCredentialAction::IMPORT )->reason );
		self::assertCount( 2, $provider->credential_ids );
	}

	public function test_preview_saved_identity_and_rotated_material_never_share_observations(): void {
		[$verifier, $provider, $secrets] = $this->verifier( 0, 'repository-id' );
		$preview                         = $verifier->for_preview();
		foreach ( array( 'one', 'two' ) as $id ) {
			$this->save_github_credential( $secrets, $id );
			self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $this->install_item(), null, null, $id )->action );
		}
		self::assertCount( 2, $provider->credential_ids );
		$this->save_github_credential( $secrets, 'one', self::classic_token( true ) );
		self::assertSame( TargetPackageReason::REPOSITORY_ACCESS_FAILED, $preview->verify( $this->install_item(), null, null, 'one' )->reason );
		self::assertCount( 3, $provider->credential_ids );
	}

	public function test_preview_rate_limit_stops_its_scope_but_not_explicit_credentials_or_next_preview(): void {
		[$verifier, $provider] = $this->verifier( 429, 'repository-id' );
		$preview               = $verifier->for_preview();
		self::assertSame( TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, $preview->verify( $this->install_item() )->reason );
		for ( $row = 1; $row < 128; ++$row ) {
			$item = $this->install_item( identifier: 'other/other.php', repository: 'owner/repository-' . $row );
			self::assertSame( TargetPackageReason::PREVIEW_RATE_LIMITED, $preview->verify( $item )->reason );
		}
		self::assertCount( 1, $provider->credential_ids );
		self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $this->install_item(), $this->credential(), BlueprintCredentialAction::IMPORT )->action );
		$verifier->for_preview()->verify( $this->install_item() );
		self::assertCount( 3, $provider->credential_ids );
	}

	public function test_preview_repository_failures_are_not_cached_or_scope_failures(): void {
		foreach ( array( 403, 404, 502 ) as $status ) {
			[$verifier, $provider] = $this->verifier( $status, 'repository-id' );
			$preview               = $verifier->for_preview();
			$preview->verify( $this->install_item() );
			$preview->verify( $this->install_item() );
			self::assertCount( 2, $provider->credential_ids );
		}
	}

	public function test_preview_budget_preserves_successful_observations_and_marks_unchecked_rows(): void {
		$now                   = 0.0;
		[$verifier, $provider] = $this->verifier( 0, 'repository-id', clock: $this->mutable_clock( $now ) );
		$preview               = $verifier->for_preview();
		$preview->verify( $this->install_item() );
		$now   = 9.0;
		$other = $this->install_item( identifier: 'other/other.php', repository: 'owner/other' );

		self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $this->install_item() )->action );
		self::assertSame( TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, $preview->verify( $other )->reason );
		self::assertCount( 1, $provider->credential_ids );
		self::assertSame( TargetPackageAction::INSTALL, $verifier->verify( $other )->action );
		self::assertCount( 2, $provider->credential_ids );
	}

	public function test_preview_budget_stops_cached_repository_release_checks_before_invoking_release_reviewer(): void {
		$now                   = 0.0;
		[$verifier, $provider] = $this->verifier( 0, 'repository-id', clock: $this->mutable_clock( $now ) );
		$preview               = $verifier->for_preview();
		$release_calls         = 0;
		$release_reviewer      = static function ( BlueprintPlanItem $item ) use ( &$release_calls ): BlueprintPlanItem {
			++$release_calls;
			return $item;
		};
		$first                 = $this->install_item( identifier: 'first/first.php', release_configuration: new ManagedReleaseConfiguration( 'first', 'first.php' ) );
		$second                = $this->install_item( identifier: 'second/second.php', release_configuration: new ManagedReleaseConfiguration( 'second', 'second.php' ) );

		self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $first, release_reviewer: $release_reviewer )->action );
		self::assertSame( 1, $release_calls );
		$now       = 9.0;
		$exhausted = $preview->verify( $second, release_reviewer: $release_reviewer );
		self::assertSame( TargetPackageAction::BLOCKED, $exhausted->action );
		self::assertSame( TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, $exhausted->reason );
		self::assertSame( 1, $release_calls );
		self::assertCount( 1, $provider->credential_ids );
	}

	public function test_preview_rate_limit_never_poisons_another_provider(): void {
		$catalog   = new ProviderSecretPolicyCatalog();
		$secrets   = SecretsFileTestFactory::create( $this->path, array(), $catalog );
		$github    = new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 429, 'repository-id' );
		$bitbucket = new TemporaryCredentialProvider( $secrets->credentials_for( 'bb' ), 0, 'repository-id', false, 'bb' );
		$preview   = ( new BlueprintRepositoryVerifier( new ProviderRegistry( array( $github, $bitbucket ), $catalog ), $secrets ) )->for_preview();

		$preview->verify( $this->install_item() );
		self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $this->install_item( 'bb' ) )->action );
		self::assertCount( 1, $github->credential_ids );
		self::assertCount( 1, $bitbucket->credential_ids );
	}

	public function test_preview_repository_specific_forbidden_does_not_skip_accessible_repository(): void {
		$provider = $this->mock_github_provider();
		$provider->expects( self::exactly( 2 ) )->method( 'resolve_repository' )->willReturnCallback(
			function ( RepositoryLookupRequest $request ): RepositoryDescriptor {
				if ( 'owner/repository' === $request->locator ) {
					throw new RuntimeException( 'Forbidden fixture repository.', 403 );
				}
				return $this->github_descriptor( 'owner/accessible' );
			}
		);
		$preview = ( new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ) ), $this->createStub( SecretsFile::class ) ) )->for_preview();

		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $preview->verify( $this->install_item() )->reason );
		$item = $this->install_item( identifier: 'other/other.php', repository: 'owner/accessible' );
		self::assertSame( TargetPackageAction::INSTALL, $preview->verify( $item )->action );
	}

	public function test_preview_stops_after_a_transport_failure_consumes_the_elapsed_budget(): void {
		$now      = 0.0;
		$provider = $this->mock_github_provider();
		$preview  = ( new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ) ), $this->createStub( SecretsFile::class ), $this->mutable_clock( $now ) ) )->for_preview();
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturnCallback(
			static function () use ( &$now ): never {
				// Simulate a slow transport boundary without sleeping or claiming latency.
				$now = 9.0;
				throw new RuntimeException( 'Simulated transport timeout.' );
			}
		);
		self::assertSame( TargetPackageReason::REPOSITORY_ACCESS_FAILED, $preview->verify( $this->install_item() )->reason );
		for ( $row = 1; $row < 128; ++$row ) {
			$item = $this->install_item( identifier: 'other/other.php', repository: 'owner/repository-' . $row );
			self::assertSame( TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, $preview->verify( $item )->reason );
		}
	}

	/** Keep fixture token prefixes split from bodies so secret scanners never treat them as live PATs. */
	private static function classic_token( bool $rotated = false ): string {
		return implode( '', array( 'ghp_', $rotated ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcd' : 'abcdefghijklmnopqrstuvwxyz0123456789ABCD' ) );
	}

	/** @return array{BlueprintRepositoryVerifier, TemporaryCredentialProvider, SecretsFile} */
	private function verifier( int $anonymous_failure, string $provider_repository_id, bool $is_private = false, string $provider_code = 'gh', ?string $accepted_secret = null, ?callable $clock = null ): array {
		$catalog  = new ProviderSecretPolicyCatalog();
		$secrets  = SecretsFileTestFactory::create( $this->path, array(), $catalog );
		$provider = new TemporaryCredentialProvider( $secrets->credentials_for( $provider_code ), $anonymous_failure, $provider_repository_id, $is_private, $provider_code, 'gh' === $provider_code ? 'GitHub' : 'Bitbucket', $accepted_secret ?? self::classic_token() );
		return array( new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ), $catalog ), $secrets, $clock ), $provider, $secrets );
	}

	/** @return RepositoryProvider&MockObject */
	private function mock_github_provider( int $archive_api_version = 1 ): RepositoryProvider {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: $archive_api_version ) );
		return $provider;
	}

	private function github_descriptor( string $locator = 'owner/repository', bool $is_private = false, ?string $credential_id = null ): RepositoryDescriptor {
		return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $locator, 'example', 'repository-id', $is_private, 'main', $credential_id );
	}

	private function save_github_credential( SecretsFile $secrets, string $id = 'target-pat', ?string $secret = null ): void {
		$secrets->save_credential(
			'gh',
			$id,
			array(
				'label'         => 'Target PAT',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$secret ?? self::classic_token()
		);
	}

	/** @param array{commit:string}|null $selection */
	private function install_item( string $provider = 'gh', string $identifier = 'example/example.php', string $repository_id = 'repository-id', string $repository = 'owner/repository', ?ManagedReleaseConfiguration $release_configuration = null, ?array $selection = null ): BlueprintPlanItem {
		return new BlueprintPlanItem( new BlueprintPackage( 'plugin', $identifier, 'Example', $provider, $repository_id, $repository, null === $release_configuration ? 'main' : '', null, $release_configuration, $selection ), TargetPackageAction::INSTALL, TargetPackageReason::NONE );
	}

	private function managed_item(): BlueprintPlanItem {
		return new BlueprintPlanItem( $this->install_item()->package, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );
	}

	/** @param array<string, string> $configuration */
	private function credential( string $identifier = 'example/example.php', ?string $secret = null, string $provider = 'gh', string $kind = 'classic', array $configuration = array( 'owner' => '' ) ): BlueprintCredential {
		return new BlueprintCredential(
			$provider,
			'Imported credential',
			$kind,
			$configuration,
			$secret ?? self::classic_token(),
			array(
				array(
					'type'       => 'plugin',
					'identifier' => $identifier,
				),
			),
		);
	}

	/** @return Closure(): float */
	private function mutable_clock( float &$now ): Closure {
		return static function () use ( &$now ): float {
			return $now;
		};
	}

	private function read_secrets_file(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for the non-persistence assertion without WordPress filesystem indirection.
		return (string) file_get_contents( $this->path );
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( new FilesystemIterator( $path, FilesystemIterator::SKIP_DOTS ) as $entry ) {
			$this->remove_tree( $entry instanceof SplFileInfo ? $entry->getPathname() : $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $path );
	}
}
