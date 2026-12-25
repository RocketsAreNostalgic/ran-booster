<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\InvalidPackageSubdirectory;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RuntimeException;

/** Contracts for server-side package repository resolution, branch verification, public lookup profiles, and unchanged-edit fallback. */
final class PackageRepositoryRequestResolverTest extends TestCase {

	use AssertsExceptions;

	/** @return array<string, array{array<string, mixed>, ?string, bool}> */
	public static function credential_choices(): array {
		$own = array(
			'provider'               => 'gh',
			'repository'             => 'owner/example',
			'credential_id'          => 'own-profile',
			'expected_credential_id' => 'own-profile',
		);

		return array(
			'another credential'          => array( array( 'credential_id' => 'other-profile' ) + $own, 'own-profile', true ),
			'a first credential'          => array( $own, '', true ),
			'any credential on install'   => array( $own, null, true ),
			'its own, as read'            => array(
				array(
					'credential_id'          => " own-profile\n",
					'expected_credential_id' => ' own-profile ',
				) + $own,
				" own-profile\t",
				false,
			),
			'its own, without a provider' => array( array( 'provider' => null ) + $own, 'own-profile', true ),
			'its own, slashed as posted'  => array( array( 'repository' => 'owner\\/example' ) + $own, 'own-profile', false ),
			'anonymous'                   => array( array( 'credential_id' => '  ' ) + $own, 'own-profile', false ),
			'no credential fields'        => array( array(), '', false ),
			'values that are not text'    => array( array( 'credential_id' => array( 'other-profile' ) ), '', false ),
		);
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'credential_choices' )]
	public function test_a_request_chooses_a_credential_only_when_it_names_one_the_package_does_not_use( array $request, ?string $own, bool $chooses ): void {
		$package = null;
		if ( null !== $own ) {
			$package = new Plugin();
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main', true, $own ) );
		}

		self::assertSame( $chooses, PackageRepositoryRequestResolver::chooses_credential( $request, $package ) );
	}

	#[TestWith( array( false ), 'empty revision' )]
	#[TestWith( array( true ), 'typed provider failure' )]
	public function test_save_discards_preparation_when_revision_cannot_be_verified( bool $typed_failure ): void {
		$provider = $this->mocked_provider( 'bb', self::descriptor( locator: 'owner/repository', provider_repository_id: 'repo-42' ) );
		$archive  = $this->verification_archive();
		if ( $typed_failure ) {
			$failure = new ProviderRequestFailed( new ProviderFailure( 'ref_not_found' ) );
			$archive->method( 'get_resolved_ref' )->willThrowException( $failure );
			$this->expectExceptionObject( $failure );
		} else {
			$archive->method( 'get_resolved_ref' )->willReturn( '' );
			$this->expectException( RuntimeException::class );
		}
		$provider->method( 'prepare_archive' )->willReturn( $archive );

		$this->resolver( $provider )->resolve_branch(
			array(
				'provider'   => 'bb',
				'repository' => 'owner/repository',
			)
		);
	}

	#[TestWith( array( '', false, null ), 'default branch public' )]
	#[TestWith( array( 'feature/é', false, null ), 'utf8 branch public' )]
	#[TestWith( array( 'feature/private', true, 'deployment-profile' ), 'explicit branch private' )]
	public function test_save_verifies_the_chosen_branch_with_the_resolved_access( string $branch, bool $is_private, ?string $credential ): void {
		$provider        = $this->mocked_provider(
			'bb',
			self::descriptor(
				locator: 'owner/repository',
				provider_repository_id: 'repo-42',
				is_private: $is_private,
				default_branch: 'trunk',
				credential_id: $credential
			)
		);
		$archive         = $this->verification_archive();
		$expected_ref    = str_repeat( 'a', 40 );
		$expected_branch = '' === $branch ? 'trunk' : $branch;
		$archive->method( 'get_resolved_ref' )->willReturn( $expected_ref );
		$provider->expects( self::once() )
			->method( 'prepare_archive' )
			->with(
				self::callback(
					static fn ( ArchiveRequest $request ): bool => $expected_branch === $request->ref
						&& 'repo-42' === $request->repository->provider_repository_id
						&& $is_private === $request->repository->private
						&& $credential === $request->repository->credential_id
				)
			)
			->willReturn( $archive );

		$result = $this->resolver( $provider )->resolve_branch(
			array(
				'provider'      => 'bb',
				'repository'    => 'owner/repository',
				'branch'        => $branch,
				'credential_id' => $credential ?? '',
			)
		);

		self::assertSame( $expected_branch, $result['branch'] );
		self::assertSame( $expected_ref, $result['resolved_ref'] );
	}

	#[TestWith( array( false ), 'resolve' )]
	#[TestWith( array( true ), 'resolve_unchanged' )]
	public function test_invalid_subdirectory_keeps_typed_admin_refusal_in_both_paths( bool $unchanged ): void {
		[ $provider, $recorded ] = $this->recording_provider( self::descriptor( is_private: true, credential_id: 'bitbucket-deploy' ) );
		$resolver                = $this->resolver( $provider );
		$request                 = $this->edit_request( array( 'subdirectory' => '../invalid' ) );

		self::assert_throws(
			InvalidPackageSubdirectory::class,
			fn (): ?array => $unchanged
				? $resolver->resolve_unchanged( $request, $this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true ) )
				: $resolver->resolve( $request ),
			'Invalid path accepted.',
			'The package subdirectory must be a normalized relative path.'
		);
		self::assertNull( $recorded->request );
	}

	/** @param array<string, mixed> $input */
	#[TestWith( array( array() ), 'missing provider' )]
	#[TestWith( array( array( 'provider' => 'GitHub!' ) ), 'invalid provider syntax' )]
	public function test_install_commands_require_an_exact_provider_code( array $input ): void {
		$this->expectException( InvalidArgumentException::class );

		PackageOperation::from_input(
			'install-plugin',
			array_merge(
				array(
					'repository'   => 'owner/repository',
					'branch'       => 'main',
					'package_slug' => 'repository',
				),
				$input
			)
		);
	}

	public function test_resolved_metadata_overrides_missing_client_identity_and_scopes_the_selected_credential(): void {
		$opaque_locator          = 'workspace/%2Frepository<tag>';
		[ $provider, $recorded ] = $this->recording_provider(
			self::descriptor(
				locator: $opaque_locator,
				package_slug: 'resolved-repository',
				is_private: true,
				default_branch: 'trunk',
				credential_id: 'bitbucket-deploy'
			)
		);

		$result = $this->resolver( $provider )->resolve(
			array(
				'provider'                            => 'bb',
				'repository'                          => $opaque_locator,
				'provider_repository_identity_source' => 'client',
				'private'                             => '0',
				'credential_id'                       => 'bitbucket-deploy',
				'branch'                              => '',
				'subdirectory'                        => 'packages/resolved-package',
				'deployment_policy'                   => DeploymentPolicy::AUTOMATIC->value,
			)
		);

		self::assertSame( 'bb', $result['provider'] );
		self::assertSame( $opaque_locator, $result['repository'] );
		self::assertSame( 'provider-id-42', $result['provider_repository_id'] );
		self::assertSame( 'resolved', $result['provider_repository_identity_source'] );
		self::assertSame( '1', $result['private'] );
		self::assertSame( 'bitbucket-deploy', $result['credential_id'] );
		self::assertSame( 'trunk', $result['branch'] );
		self::assertNull( $recorded->archive_request, 'Generic repository resolution remains metadata-only.' );
		self::assertInstanceOf( RepositoryLookupRequest::class, $recorded->request );
		self::assertSame( $opaque_locator, $recorded->request->locator );
		self::assertSame( 'resolved-package', $result['package_slug'] );
		self::assertSame( 'packages/resolved-package', $result['subdirectory'] );
		self::assertSame( 'bitbucket-deploy', $recorded->request->credential_id );
		self::assertFalse( $recorded->request->public_only );
	}

	public function test_matching_opaque_repository_identity_expectation_is_accepted(): void {
		[ $provider ] = $this->recording_provider( self::descriptor( provider_repository_id: "opaque\\id'42" ) );
		$resolver     = $this->resolver( $provider );
		$result       = $resolver->resolve(
			array(
				'provider'               => 'bb',
				'repository'             => 'workspace/repository',
				'provider_repository_id' => "opaque\\\\id\\'42",
			)
		);
		$typed        = $resolver->resolve_repository( 'bb', 'workspace/repository', null, "opaque\\id'42" );

		self::assertSame( "opaque\\id'42", $result['provider_repository_id'] );
		self::assertSame( "opaque\\id'42", $typed->provider_repository_id );
	}

	public function test_mismatched_or_malformed_repository_identity_expectation_is_refused_after_resolution(): void {
		[ $provider, $recorded ] = $this->recording_provider( self::descriptor( provider_repository_id: "opaqueid'42" ) );
		$resolver                = $this->resolver( $provider );

		self::assert_throws(
			RuntimeException::class,
			static fn (): array => $resolver->resolve(
				array(
					'provider'               => 'bb',
					'repository'             => 'workspace/repository',
					'provider_repository_id' => "opaque\\\\id\\'42",
				)
			),
			'Expected a stale browser repository identity expectation to be refused.',
			'Repository identity no longer matches the provider resolution.'
		);
		self::assertNotNull( $recorded->request );

		self::assert_throws(
			RuntimeException::class,
			static fn (): RepositoryDescriptor => $resolver->resolve_repository( 'bb', 'workspace/repository', null, "opaque\\id'42" ),
			'Expected a stale programmatic repository identity expectation to be refused.',
			'Repository identity no longer matches the provider resolution.'
		);

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'repository identity expectation' );
		$resolver->resolve(
			array(
				'provider'               => 'bb',
				'repository'             => 'workspace/repository',
				'provider_repository_id' => array( "opaqueid'42" ),
			)
		);
	}

	public function test_install_command_derives_its_slug_from_the_configured_subdirectory(): void {
		$operation = PackageOperation::from_input(
			'install-plugin',
			array(
				'provider'     => 'gh',
				'repository'   => 'owner/repository',
				'branch'       => 'main',
				'package_slug' => 'forged-repository-slug',
				'subdirectory' => 'packages/example-plugin',
			)
		);

		self::assertSame( 'packages/example-plugin', $operation->subdirectory );
		self::assertSame( 'example-plugin', $operation->package_slug );
	}

	public function test_mixed_case_repository_name_becomes_one_deployable_installation_slug(): void {
		[ $provider ] = $this->recording_provider(
			self::descriptor(
				provider: 'gh',
				locator: 'RocketsAreNostalgic/tnyGmaps',
				package_slug: 'tnyGmaps',
				provider_repository_id: '565105478',
				default_branch: 'master'
			)
		);
		$result       = $this->resolver( $provider )->resolve(
			array(
				'provider'   => 'gh',
				'repository' => 'RocketsAreNostalgic/tnyGmaps',
				'branch'     => '',
			)
		);
		$operation    = PackageOperation::from_input( 'install-plugin', $result );

		self::assertSame( 'RocketsAreNostalgic/tnyGmaps', $result['repository'] );
		self::assertSame( '565105478', $result['provider_repository_id'] );
		self::assertSame( 'tnyGmaps', $result['package_slug'] );
		self::assertSame( 'tnygmaps', $operation->package_slug );
	}

	#[TestWith( array( 'branch-fixture' ), 'without trailing slash' )]
	#[TestWith( array( 'branch-fixture/' ), 'with trailing slash' )]
	public function test_nested_fixture_install_uses_the_same_directory_with_or_without_atrailing_slash( string $subdirectory ): void {
		[ $provider ] = $this->recording_provider(
			self::descriptor(
				provider: 'gh',
				locator: 'RocketsAreNostalgic/booster-fixture-plugin',
				package_slug: 'booster-fixture-plugin',
				provider_repository_id: '1315521150'
			)
		);
		$request      = $this->resolver( $provider )->resolve(
			array(
				'provider'     => 'gh',
				'repository'   => 'RocketsAreNostalgic/booster-fixture-plugin',
				'branch'       => 'main',
				'subdirectory' => $subdirectory,
			)
		);
		$operation    = PackageOperation::from_input( 'install-plugin', $request );

		self::assertSame( 'branch-fixture', $operation->subdirectory );
		self::assertSame( 'branch-fixture', $operation->package_slug );
		self::assertSame( '1315521150', $operation->provider_repository_id );
	}

	public function test_explicit_branch_is_preserved_over_the_resolved_default_branch(): void {
		[ $provider ] = $this->recording_provider(
			self::descriptor( provider: 'gh', locator: 'owner/repository', provider_repository_id: '1001' )
		);
		$result       = $this->resolver( $provider )->resolve(
			array(
				'provider'   => 'gh',
				'repository' => 'owner/repository',
				'branch'     => 'release/candidate',
			)
		);

		self::assertSame( 'release/candidate', $result['branch'] );
	}

	public function test_every_provider_has_the_manual_deployment_capabilities(): void {
		self::assertContains( 'resolve_repository', get_class_methods( RepositoryProvider::class ) );
		self::assertContains( 'prepare_archive', get_class_methods( RepositoryProvider::class ) );
	}

	public function test_push_to_deploy_requires_webhook_capability_before_resolution(): void {
		$provider = $this->mocked_provider( 'gh' );
		$provider->expects( self::never() )->method( 'resolve_repository' );

		$this->expectException( UnsupportedProviderCapability::class );
		$this->resolver( $provider )->resolve(
			array(
				'provider'          => 'gh',
				'repository'        => 'owner/repository',
				'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
			)
		);
	}

	public function test_mismatched_provider_response_is_rejected(): void {
		[ $provider ] = $this->recording_provider(
			self::descriptor( provider: 'gh', locator: 'owner/repository', provider_repository_id: '1001' ),
			registered_code: 'bb'
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'mismatched repository identity' );
		$this->resolver( $provider )->resolve(
			array(
				'provider'   => 'bb',
				'repository' => 'owner/repository',
			)
		);
	}

	public function test_trusted_public_lookup_profile_verifies_exactly_then_is_not_persisted(): void {
		[ $provider, $recorded ] = $this->recording_provider(
			self::descriptor( provider: 'gh', locator: 'owner/repository', provider_repository_id: '1001', credential_id: 'public_lookup' ),
			array( RepositoryBrowser::class )
		);
		$resolver                = $this->resolver( $provider );
		$result                  = $resolver->resolve(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/repository',
				'credential_id'                       => '',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);

		self::assertNotNull( $recorded->request );
		self::assertSame( 'public_lookup', $recorded->request->credential_id );
		self::assertNull( $recorded->archive_request, 'Public metadata resolution does not verify a branch.' );

		$resolver->resolve_branch(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/repository',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);

		self::assertNotNull( $recorded->archive_request );
		self::assertSame( 'public_lookup', $recorded->archive_request->repository->credential_id );
		self::assertFalse( $recorded->archive_request->repository->private );
		self::assertTrue( $recorded->request->public_only );
		self::assertSame( '', $result['credential_id'] );
		self::assertSame( '0', $result['private'] );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result );
		self::assertNull( PackageOperation::from_input( 'install-plugin', $result )->credential_id );
	}

	public function test_chosen_credential_takes_precedence_over_trusted_public_lookup_and_ignores_submitted_lookup_field(): void {
		[ $provider, $recorded ] = $this->recording_provider(
			self::descriptor(
				provider: 'gh',
				locator: 'owner/repository',
				provider_repository_id: '1001',
				is_private: true,
				credential_id: 'package_access'
			),
			array( RepositoryBrowser::class )
		);

		$result = $this->resolver( $provider )->resolve(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/repository',
				'credential_id'                       => 'package_access',
				'public_lookup_profile_id'            => 'stale_submitted_lookup',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);

		self::assertNotNull( $recorded->request );
		self::assertSame( 'package_access', $recorded->request->credential_id );
		self::assertFalse( $recorded->request->public_only );
		self::assertSame( 'package_access', $result['credential_id'] );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result );
	}

	/** @return array<string, array{bool, string, array<string, mixed>}> */
	public static function private_public_lookup_cases(): array {
		$base = array(
			'provider'   => 'gh',
			'repository' => 'owner/private-repository',
		);

		return array(
			'picker exact verification' => array(
				false,
				'public_lookup',
				$base + array( 'provider_repository_identity_source' => 'picker' ),
			),
			'install or link'           => array( false, 'public-profile', $base ),
			'edit save'                 => array( true, 'public-profile', $base ),
		);
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'private_public_lookup_cases' )]
	public function test_trusted_public_lookup_rejects_a_private_repository( bool $verify_branch, string $profile_id, array $request ): void {
		[ $provider ] = $this->recording_provider(
			self::descriptor(
				provider: 'gh',
				locator: 'owner/private-repository',
				package_slug: 'private-repository',
				provider_repository_id: '1002',
				is_private: true,
				credential_id: $profile_id
			),
			array( RepositoryBrowser::class )
		);
		$resolver     = $this->resolver( $provider );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Repository provider returned mismatched repository identity.' );
		if ( $verify_branch ) {
			$resolver->resolve_branch( $request, array( 'profile_id' => $profile_id ) );
		} else {
			$resolver->resolve( $request, array( 'profile_id' => $profile_id ) );
		}
	}

	public function test_unchanged_repository_edit_completes_from_the_stored_package_without_a_provider_lookup(): void {
		[ $provider, $recorded ] = $this->recording_provider( self::descriptor( is_private: true, credential_id: 'bitbucket-deploy' ) );
		$result                  = $this->resolver( $provider )->resolve_unchanged(
			$this->edit_request( array( 'branch' => 'trunk' ) ),
			$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true )
		);

		self::assertNull( $recorded->request, 'An unchanged repository must not trigger a provider lookup.' );
		self::assertIsArray( $result );
		self::assertSame( 'bb', $result['provider'] );
		self::assertSame( 'workspace/repository', $result['repository'] );
		self::assertSame( 'provider-id-42', $result['provider_repository_id'] );
		self::assertSame( 'resolved', $result['provider_repository_identity_source'] );
		self::assertSame( '1', $result['private'] );
		self::assertSame( 'bitbucket-deploy', $result['credential_id'] );
		self::assertSame( 'trunk', $result['branch'], 'An unchanged branch keeps the stored branch.' );
		self::assertSame( DeploymentPolicy::MANUAL->value, $result['deployment_policy'] );
		self::assertSame( 'resolved-subdir', $result['subdirectory'] );
	}

	#[TestWith( array( false ), 'install or link' )]
	#[TestWith( array( true ), 'edit save' )]
	public function test_an_empty_branch_field_is_saved_as_the_repository_default_branch_by_name( bool $verify_branch ): void {
		[ $provider, $recorded ] = $this->recording_provider( self::descriptor( default_branch: 'develop' ) );
		$resolver                = $this->resolver( $provider );
		$request                 = array(
			'provider'   => 'bb',
			'repository' => 'workspace/repository',
			'branch'     => '',
		);

		$result = $verify_branch ? $resolver->resolve_branch( $request ) : $resolver->resolve( $request );

		self::assertSame( 'develop', $result['branch'] );
		if ( $verify_branch ) {
			self::assertSame( 'develop', $recorded->archive_request?->ref, 'The default branch is the one verified.' );
		}
		self::assertSame( 'develop', PackageOperation::from_input( 'edit-plugin', array_merge( $result, array( 'file' => 'fixture/fixture.php' ) ) )->branch );
	}

	public function test_unchanged_public_repository_with_a_credential_stays_public_through_the_stored_fallback(): void {
		[ $provider ] = $this->recording_provider( self::descriptor( credential_id: 'bitbucket-deploy' ) );
		$resolved     = $this->resolver( $provider )->resolve_unchanged(
			$this->edit_request( array( 'branch' => 'trunk' ) ),
			$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', false )
		);

		self::assertIsArray( $resolved );
		self::assertSame( '0', $resolved['private'] );
		$operation = PackageOperation::from_input( 'edit-plugin', array_merge( $resolved, array( 'file' => 'fixture/fixture.php' ) ) );
		self::assertFalse( $operation->is_private, 'A fresh lookup would not make a credentialed public repository private; neither may the fallback.' );
		self::assertSame( 'bitbucket-deploy', $operation->credential_id );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function provider_dependent_changes(): array {
		return array(
			'repository'           => array( array( 'repository' => 'workspace/other' ) ),
			'repository case'      => array( array( 'repository' => 'Workspace/Repository' ) ),
			'credential'           => array( array( 'credential_id' => 'another-credential' ) ),
			'credential removed'   => array( array( 'credential_id' => '' ) ),
			'subdirectory'         => array( array( 'subdirectory' => 'packages/other' ) ),
			'picker identity'      => array( array( 'provider_repository_identity_source' => 'picker' ) ),
			'expected id mismatch' => array( array( 'provider_repository_id' => 'another-id' ) ),
			'empty branch'         => array( array( 'branch' => '' ) ),
		);
	}

	/** @param array<string, mixed> $override */
	#[DataProvider( 'provider_dependent_changes' )]
	public function test_any_provider_dependent_change_still_needs_the_provider( array $override ): void {
		[ $provider, $recorded ] = $this->recording_provider(
			self::descriptor( is_private: true, default_branch: 'develop', credential_id: 'bitbucket-deploy' )
		);

		self::assertNull(
			$this->resolver( $provider )->resolve_unchanged(
				$this->edit_request( array_merge( array( 'branch' => 'trunk' ), $override ) ),
				$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true )
			)
		);
		self::assertNull( $recorded->request, 'Deciding that it needs the provider does not itself call the provider.' );
	}

	public function test_unchanged_repository_edit_still_requires_webhook_capability_for_push_to_deploy(): void {
		[ $provider ] = $this->recording_provider(
			self::descriptor( provider: 'gh', locator: 'owner/repository', provider_repository_id: 'provider-id-1' ),
			array( RepositoryBrowser::class )
		);

		$this->expectException( UnsupportedProviderCapability::class );
		$this->resolver( $provider )->resolve_unchanged(
			$this->edit_request(
				array(
					'provider'          => 'gh',
					'repository'        => 'owner/repository',
					'credential_id'     => '',
					'subdirectory'      => '',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			),
			$this->stored_plugin( 'owner/repository', null, false, 'gh', 'provider-id-1', '' )
		);
	}

	public function test_unchanged_disabled_edit_succeeds_without_a_registered_provider(): void {
		$result = $this->resolver()->resolve_unchanged(
			$this->edit_request(
				array(
					'branch'            => 'trunk',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			),
			$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true )
		);

		self::assertIsArray( $result );
		self::assertSame( 'bb', $result['provider'] );
		self::assertSame( DeploymentPolicy::DISABLED->value, $result['deployment_policy'] );
		self::assertSame( 'bitbucket-deploy', $result['credential_id'] );
		self::assertSame( '1', $result['private'] );
	}

	public function test_unchanged_manual_edit_still_requires_a_registered_provider(): void {
		$this->expectException( UnknownProvider::class );
		$this->resolver()->resolve_unchanged(
			$this->edit_request(
				array(
					'branch'            => 'trunk',
					'deployment_policy' => DeploymentPolicy::MANUAL->value,
				)
			),
			$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true )
		);
	}

	public function test_unchanged_release_edit_has_no_empty_stored_branch_to_keep(): void {
		$stored = new Plugin();
		$stored->set_repository( new ManagedRepository( 'bb', 'workspace/repository', 'provider-id-42', '', false, null ) );
		$stored->set_subdirectory( 'resolved-subdir' );
		$stored->set_source( PackageSource::RELEASE_ASSET, 1 );
		$request = $this->edit_request(
			array(
				'credential_id'     => '',
				'deployment_policy' => DeploymentPolicy::DISABLED->value,
			)
		);

		self::assertSame( 'main', $stored->get_branch() );
		self::assertNull( $this->resolver()->resolve_unchanged( $request, $stored ) );
	}

	public function test_browser_and_programmatic_callers_resolve_the_same_repository_identity_with_backslashes(): void {
		$locator                            = "owner\\team/repo'name";
		$provider_id                        = "opaque\\id'42";
		$descriptor                         = self::descriptor(
			locator: $locator,
			package_slug: 'repo-name',
			provider_repository_id: $provider_id,
			is_private: true,
			credential_id: 'deploy-profile'
		);
		[ $browser_provider, $browser_log ] = $this->recording_provider( $descriptor );
		[ $program_provider, $program_log ] = $this->recording_provider( $descriptor );

		// WordPress magic-slashes browser POST values; browser resolve() unslashes all fields once at entry.
		$browser_result = $this->resolver( $browser_provider )->resolve(
			array(
				'provider'               => 'bb',
				'repository'             => "owner\\\\team/repo\\'name",
				'provider_repository_id' => "opaque\\\\id\\'42",
				'credential_id'          => 'deploy-profile',
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			)
		);

		// Programmatic callers pass already-normalized values without triggering wp_unslash().
		$programmatic_result = $this->resolver( $program_provider )->resolve_repository(
			'bb',
			$locator,
			'deploy-profile',
			$provider_id,
			DeploymentPolicy::AUTOMATIC
		);

		self::assertNotNull( $browser_log->request );
		self::assertNotNull( $program_log->request );
		self::assertSame( $locator, $browser_log->request->locator );
		self::assertSame( $locator, $program_log->request->locator );
		self::assertSame( 'deploy-profile', $browser_log->request->credential_id );
		self::assertSame( 'deploy-profile', $program_log->request->credential_id );
		self::assertSame( $browser_result['provider'], $programmatic_result->provider->value );
		self::assertSame( $browser_result['repository'], $programmatic_result->locator );
		self::assertSame( $browser_result['provider_repository_id'], $programmatic_result->provider_repository_id );
		self::assertSame( '1' === $browser_result['private'], $programmatic_result->private );
		self::assertSame( $browser_result['credential_id'], $programmatic_result->credential_id );
		self::assertSame( $browser_result['repository_default_branch'], $programmatic_result->default_branch );
		self::assertSame(
			$programmatic_result->provider_repository_id,
			PackageOperation::from_input( 'install-plugin', $browser_result )->provider_repository_id
		);
	}

	public function test_prospective_candidate_reader_browser_and_programmatic_paths_resolve_the_same_identity_and_credential_scope(): void {
		$locator                 = "owner\\team/repo'name";
		$provider_id             = "opaque\\id'42";
		$seen_references         = array();
		[ $provider, $recorded ] = $this->recording_provider(
			self::descriptor(
				provider: 'gh',
				locator: $locator,
				package_slug: 'repo-name',
				provider_repository_id: $provider_id,
				is_private: true,
				credential_id: 'deploy-profile'
			),
			array( RepositoryBrowser::class, RepositoryReleaseSupport::class )
		);
		$provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/repo' );
		$provider->method( 'release_details_url' )->willReturn( 'https://github.com/owner/repo/releases/tag/v1.0.0' );
		$provider->method( 'list_releases' )->willReturnCallback(
			static function ( RepositoryReference $reference ) use ( &$seen_references ): array {
				$seen_references[] = $reference;
				return array(
					'candidates' => array(
						array(
							'release_identity'      => '42',
							'tag'                   => 'v1.0.0',
							'version'               => '1.0.0',
							'prerelease'            => false,
							'publication_immutable' => true,
							'published_at'          => '2026-08-17T12:00:00Z',
							'details_url'           => 'https://github.com/owner/repo/releases/tag/v1.0.0',
							'expected_asset_names'  => array( 'repo-name.zip' ),
						),
					),
				);
			}
		);
		$registry = new ProviderRegistry( array( $provider ) );
		$reader   = new ProspectiveReleaseCandidateReader(
			new PackageRepositoryRequestResolver( $registry ),
			$registry,
			( new FakeProtocol13ReleaseBridge() )->bridge()
		);

		$browser      = $reader->read(
			'plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => "owner\\\\team/repo\\'name",
				'provider_repository_id'              => "opaque\\\\id\\'42",
				'credential_id'                       => 'deploy-profile',
				'provider_repository_identity_source' => 'picker',
			),
			'stable'
		);
		$programmatic = $reader->read_repository(
			'plugin',
			'gh',
			$locator,
			'stable',
			'deploy-profile',
			$provider_id,
			true
		);

		self::assertTrue( $browser->successful() );
		self::assertTrue( $programmatic->successful() );
		self::assertCount( 2, $recorded->requests );
		foreach ( $recorded->requests as $lookup ) {
			self::assertSame( $locator, $lookup->locator );
			self::assertSame( 'deploy-profile', $lookup->credential_id );
			self::assertFalse( $lookup->public_only );
		}
		self::assertCount( 2, $seen_references );
		self::assertSame( $seen_references[0]->locator, $seen_references[1]->locator );
		self::assertSame( $seen_references[0]->provider_repository_id, $seen_references[1]->provider_repository_id );
		self::assertSame( 'deploy-profile', $seen_references[0]->credential_id );
		self::assertSame( 'deploy-profile', $seen_references[1]->credential_id );
	}

	public function test_list_branches_requires_optional_capability_and_enforces_expected_repository_id(): void {
		[ $without_lister, $recorded ] = $this->recording_provider(
			self::descriptor( locator: 'owner/repo', package_slug: 'repo', provider_repository_id: 'repo-1' )
		);
		$resolver_no                   = $this->resolver( $without_lister );

		self::assert_throws(
			UnsupportedProviderCapability::class,
			static fn (): array => $resolver_no->list_branches(
				array(
					'provider'   => 'bb',
					'repository' => 'owner/repo',
				)
			),
			'Expected UnsupportedProviderCapability when provider does not implement RepositoryBranchLister.'
		);
		self::assertNull( $recorded->request, 'Missing capability must fail before resolving the repository.' );

		$list_request = null;
		[ $lister ]   = $this->recording_provider(
			self::descriptor( provider: 'gh', locator: 'owner/repo', package_slug: 'repo', provider_repository_id: 'repo-42' ),
			array( RepositoryBranchLister::class )
		);
		$lister->expects( self::once() )->method( 'list_branches' )->willReturnCallback(
			static function ( RepositoryBranchListRequest $request ) use ( &$list_request ): RepositoryBranchListResult {
				$list_request = $request;
				return new RepositoryBranchListResult(
					array( 'main', 'develop', 'release/1.0' ),
					null,
					RepositoryBranchListResult::LIMIT
				);
			}
		);
		$resolver = $this->resolver( $lister );

		$listed = $resolver->list_branches(
			array(
				'provider'               => 'gh',
				'repository'             => 'owner/repo',
				'provider_repository_id' => 'repo-42',
			)
		);

		self::assertSame( 'gh', $listed['provider'] );
		self::assertSame( 'owner/repo', $listed['repository'] );
		self::assertSame( 'repo-42', $listed['provider_repository_id'] );
		self::assertSame( array( 'main', 'develop', 'release/1.0' ), $listed['branches'] );
		self::assertSame( 'main', $listed['default_branch'], 'Default branch falls back to verified descriptor default when result omits it.' );
		self::assertTrue( $listed['partial'] );
		self::assertSame( RepositoryBranchListResult::LIMIT, $listed['partial_reason'] );
		self::assertInstanceOf( RepositoryBranchListRequest::class, $list_request );
		self::assertSame( 'repo-42', $list_request->repository->provider_repository_id );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( PackageRepositoryRequestResolver::CODE_REPOSITORY_IDENTITY_MISMATCH );
		$resolver->list_branches(
			array(
				'provider'               => 'gh',
				'repository'             => 'owner/repo',
				'provider_repository_id' => 'different-repo-id',
			)
		);
	}

	private function resolver( RepositoryProvider ...$providers ): PackageRepositoryRequestResolver {
		return new PackageRepositoryRequestResolver( new ProviderRegistry( array_values( $providers ) ) );
	}

	private static function descriptor(
		string $provider = 'bb',
		string $locator = 'workspace/repository',
		string $package_slug = 'repository',
		string $provider_repository_id = 'provider-id-42',
		bool $is_private = false,
		string $default_branch = 'main',
		?string $credential_id = null
	): RepositoryDescriptor {
		return new RepositoryDescriptor(
			ProviderCode::parse( $provider ),
			$locator,
			$package_slug,
			$provider_repository_id,
			$is_private,
			$default_branch,
			$credential_id
		);
	}

	private static function provider_metadata( string $provider_code ): ProviderMetadata {
		if ( 'gh' === $provider_code ) {
			return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
		}

		return new ProviderMetadata( ProviderCode::parse( $provider_code ), 'Fixture', 'https://example.test/', 'Owner' );
	}

	private function mocked_provider( string $provider_code, ?RepositoryDescriptor $descriptor = null ): MockObject&RepositoryProvider {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( self::provider_metadata( $provider_code ) );
		if ( null !== $descriptor ) {
			$provider->method( 'resolve_repository' )->willReturn( $descriptor );
		}

		return $provider;
	}

	/**
	 * @param non-empty-list<class-string> $capabilities
	 * @return array{
	 *     0: MockObject&RepositoryProvider,
	 *     1: object{request: ?RepositoryLookupRequest, requests: list<RepositoryLookupRequest>, archive_request: ?ArchiveRequest}
	 * }
	 */
	private function recording_provider(
		RepositoryDescriptor $descriptor,
		array $capabilities = array( WebhookNormalizer::class ),
		?string $registered_code = null
	): array {
		$recorded = new class() {
			public ?RepositoryLookupRequest $request = null;
			/** @var list<RepositoryLookupRequest> */
			public array $requests                  = array();
			public ?ArchiveRequest $archive_request = null;
		};
		$code     = $registered_code ?? $descriptor->provider->value;
		$provider = $this->createMockForIntersectionOfInterfaces( array_merge( array( RepositoryProvider::class ), $capabilities ) );
		if ( ! $provider instanceof RepositoryProvider ) {
			throw new RuntimeException( 'Expected RepositoryProvider mock.' );
		}
		$provider->method( 'get_metadata' )->willReturn( self::provider_metadata( $code ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( RepositoryLookupRequest $request ) use ( $recorded, $descriptor ): RepositoryDescriptor {
				$recorded->request    = $request;
				$recorded->requests[] = $request;

				return $descriptor;
			}
		);
		$provider->method( 'prepare_archive' )->willReturnCallback(
			static function ( ArchiveRequest $request ) use ( $recorded ): PreparedArchive {
				$recorded->archive_request = $request;

				return new ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) );
			}
		);
		if ( in_array( WebhookNormalizer::class, $capabilities, true ) ) {
			$provider->method( 'get_webhook_policy' )->willReturn( new InertWebhookPolicy( ProviderCode::parse( $code ) ) );
		}
		if ( in_array( RepositoryBrowser::class, $capabilities, true ) ) {
			$provider->method( 'get_public_repository_browse_metadata' )->willReturn( new PublicRepositoryBrowseMetadata( true ) );
		}

		return array( $provider, $recorded );
	}

	private function verification_archive(): MockObject&PreparedArchive {
		$archive = $this->createMock( PreparedArchive::class );
		$archive->expects( self::never() )->method( 'get_url' );
		$archive->expects( self::once() )->method( 'cleanup' );

		return $archive;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function edit_request( array $overrides ): array {
		return array_merge(
			array(
				'provider'          => 'bb',
				'repository'        => 'workspace/repository',
				'credential_id'     => 'bitbucket-deploy',
				'subdirectory'      => 'resolved-subdir',
				'branch'            => '',
				'deployment_policy' => DeploymentPolicy::MANUAL->value,
			),
			$overrides
		);
	}

	private function stored_plugin(
		string $locator,
		?string $credential_id,
		bool $is_private,
		string $provider = 'bb',
		string $provider_repository_id = 'provider-id-42',
		string $subdirectory = 'resolved-subdir'
	): Plugin {
		$plugin = new Plugin();
		$plugin->set_repository( new ManagedRepository( $provider, $locator, $provider_repository_id, 'trunk', $is_private, $credential_id ) );
		$plugin->set_subdirectory( $subdirectory );

		return $plugin;
	}
}
