<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageOperationWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;

final class PackageRepositoryRequestResolverTest extends TestCase {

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
			'anonymous'                   => array(
				array(
					'credential_id' => '  ',
				) + $own,
				'own-profile',
				false,
			),
			'no credential fields'        => array( array(), '', false ),
			'values that are not text'    => array(
				array(
					'credential_id' => array( 'other-profile' ),
				),
				'',
				false,
			),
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

	/** @return list<array{string,bool,?string}> */
	public static function save_branch_targets(): array {
		return array( array( '', false, null ), array( 'feature/é', false, null ), array( 'feature/private', true, 'deployment-profile' ) );
	}

	/** @return list<array{bool}> */
	public static function failed_branch_revisions(): array {
		return array( array( false ), array( true ) );
	}

	#[DataProvider( 'failed_branch_revisions' )]
	public function test_save_discards_preparation_when_revision_cannot_be_verified( bool $typed_failure ): void {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Fixture', 'https://example.test/', 'Owner' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( \RAN\RepositoryProvider\ProviderDiagnostics::class ) );
		$provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'owner/repository', 'repository', 'repo-42', false, 'main', null ) );
		$archive = $this->createMock( PreparedArchive::class );
		$archive->expects( self::never() )->method( 'get_url' );
		$archive->expects( self::once() )->method( 'cleanup' );
		if ( $typed_failure ) {
			$failure = new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'ref_not_found' ) );
			$archive->method( 'get_resolved_ref' )->willThrowException( $failure );
			$this->expectExceptionObject( $failure );
		} else {
			$archive->method( 'get_resolved_ref' )->willReturn( '' );
			$this->expectException( RuntimeException::class );
		}
		$provider->method( 'prepare_archive' )->willReturn( $archive );
		( new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) ) )->resolve_branch(
			array(
				'provider'   => 'bb',
				'repository' => 'owner/repository',
			)
		);
	}

	#[DataProvider( 'save_branch_targets' )]
	public function test_save_verifies_the_chosen_branch_with_the_resolved_access( string $branch, bool $is_private, ?string $credential ): void {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Fixture', 'https://example.test/', 'Owner' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( \RAN\RepositoryProvider\ProviderDiagnostics::class ) );
		$provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'owner/repository', 'repository', 'repo-42', $is_private, 'trunk', $credential ) );
		$archive = $this->createMock( PreparedArchive::class );
		$archive->expects( self::never() )->method( 'get_url' );
		$archive->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );
		$archive->expects( self::once() )->method( 'cleanup' );
		$expected_branch = '' === $branch ? 'trunk' : $branch;
		$provider->expects( self::once() )->method( 'prepare_archive' )->with( self::callback( static fn ( ArchiveRequest $request ): bool => $expected_branch === $request->ref && 'repo-42' === $request->repository->provider_repository_id && $is_private === $request->repository->private && $credential === $request->repository->credential_id ) )->willReturn( $archive );
		$result = ( new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) ) )->resolve_branch(
			array(
				'provider'      => 'bb',
				'repository'    => 'owner/repository',
				'branch'        => $branch,
				'credential_id' => $credential ?? '',
			)
		);
		self::assertSame( '' === $branch ? 'trunk' : $branch, $result['branch'] );
		self::assertSame( str_repeat( 'a', 40 ), $result['resolved_ref'] );
	}

	public function test_invalid_subdirectory_keeps_typed_admin_refusal_in_both_paths(): void {
		$provider = $this->resolving_provider( new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', 'provider-id-42', true, 'main', 'bitbucket-deploy' ) );
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );
		foreach ( array( false, true ) as $unchanged ) {
			try {
				$request = array_merge( $this->edit_request(), array( 'subdirectory' => '../invalid' ) );
				if ( $unchanged ) {
					$resolver->resolve_unchanged( $request, $this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true ) );
				} else {
					$resolver->resolve( $request );
				}
				self::fail( 'Invalid path accepted.' );
			} catch ( \RAN\InvalidPackageSubdirectory $failure ) {
				self::assertSame( 'The package subdirectory must be a normalized relative path.', $failure->getMessage() );
				self::assertNull( $provider->request );
			}
		}
	}

	/** @param array<string, mixed> $input */
	#[DataProvider( 'invalid_command_providers' )]
	public function test_install_commands_require_an_exact_provider_code( array $input ): void {
		$this->expectException( \InvalidArgumentException::class );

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

	/** @return list<array{array<string, mixed>}> */
	public static function invalid_command_providers(): array {
		return array(
			array( array() ),
			array( array( 'provider' => 'GitHub!' ) ),
		);
	}

	public function test_resolved_metadata_overrides_missing_client_identity_and_scopes_the_selected_credential(): void {
		$opaque_locator = 'workspace/%2Frepository<tag>';
		$provider       = $this->resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'bb' ),
				$opaque_locator,
				'resolved-repository',
				'provider-id-42',
				true,
				'trunk',
				'bitbucket-deploy'
			)
		);
		$resolver       = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$result = $resolver->resolve(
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
		self::assertNull( $provider->archive_request, 'Generic repository resolution remains metadata-only.' );
		self::assertInstanceOf( RepositoryLookupRequest::class, $provider->request );
		self::assertSame( $opaque_locator, $provider->request->locator );
		self::assertSame( 'resolved-package', $result['package_slug'] );
		self::assertSame( 'packages/resolved-package', $result['subdirectory'] );
		self::assertSame( 'bitbucket-deploy', $provider->request->credential_id );
		self::assertFalse( $provider->request->public_only );
	}

	public function test_matching_opaque_repository_identity_expectation_is_accepted(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', "opaque\\id'42", false, 'main', null )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );
		$result   = $resolver->resolve(
			array(
				'provider'               => 'bb',
				'repository'             => 'workspace/repository',
				'provider_repository_id' => "opaque\\\\id\\'42",
			)
		);
		$typed    = $resolver->resolve_repository( 'bb', 'workspace/repository', null, "opaque\\id'42" );

		self::assertSame( "opaque\\id'42", $result['provider_repository_id'] );
		self::assertSame( "opaque\\id'42", $typed->provider_repository_id );
	}

	public function test_mismatched_or_malformed_repository_identity_expectation_is_refused_after_resolution(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', "opaqueid'42", false, 'main', null )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		try {
			$resolver->resolve(
				array(
					'provider'               => 'bb',
					'repository'             => 'workspace/repository',
					'provider_repository_id' => "opaque\\\\id\\'42",
				)
			);
			self::fail( 'Expected a stale browser repository identity expectation to be refused.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Repository identity no longer matches the provider resolution.', $exception->getMessage() );
			self::assertNotNull( $provider->request );
		}

		try {
			$resolver->resolve_repository( 'bb', 'workspace/repository', null, "opaque\\id'42" );
			self::fail( 'Expected a stale programmatic repository identity expectation to be refused.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Repository identity no longer matches the provider resolution.', $exception->getMessage() );
		}

		$this->expectException( \InvalidArgumentException::class );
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
		$provider  = $this->resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'RocketsAreNostalgic/tnyGmaps',
				'tnyGmaps',
				'565105478',
				false,
				'master',
				null
			),
			ProviderCode::parse( 'gh' )
		);
		$resolver  = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );
		$result    = $resolver->resolve(
			array(
				'provider'   => 'gh',
				'repository' => 'RocketsAreNostalgic/tnyGmaps',
				'branch'     => '',
			)
		);
		$operation = PackageOperation::from_input( 'install-plugin', $result );

		self::assertSame( 'RocketsAreNostalgic/tnyGmaps', $result['repository'] );
		self::assertSame( '565105478', $result['provider_repository_id'] );
		self::assertSame( 'tnyGmaps', $result['package_slug'] );
		self::assertSame( 'tnygmaps', $operation->package_slug );
	}

	public function test_nested_fixture_install_uses_the_same_directory_with_or_without_atrailing_slash(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'RocketsAreNostalgic/booster-fixture-plugin', 'booster-fixture-plugin', '1315521150', false, 'main', null ),
			ProviderCode::parse( 'gh' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );
		foreach ( array( 'branch-fixture', 'branch-fixture/' ) as $subdirectory ) {
			$request   = $resolver->resolve(
				array(
					'provider'     => 'gh',
					'repository'   => 'RocketsAreNostalgic/booster-fixture-plugin',
					'branch'       => 'main',
					'subdirectory' => $subdirectory,
				)
			);
			$operation = PackageOperation::from_input( 'install-plugin', $request );

			self::assertSame( 'branch-fixture', $operation->subdirectory );
			self::assertSame( 'branch-fixture', $operation->package_slug );
			self::assertSame( '1315521150', $operation->provider_repository_id );
		}
	}

	public function test_explicit_branch_is_preserved_over_the_resolved_default_branch(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'owner/repository',
				'repository',
				'1001',
				false,
				'main',
				null
			),
			ProviderCode::parse( 'gh' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$result = $resolver->resolve(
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
		$provider = new class() implements RepositoryProvider {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public int $resolve_calls = 0;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of resolve_repository retains the production method contract; these inputs do not affect this controlled result.
			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				++$this->resolve_calls;

				throw new RuntimeException( 'Resolution must not be reached.' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of prepare_archive retains the production method contract; these inputs do not affect this controlled result.
			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				throw new RuntimeException( 'Archive preparation is not used by this test.' );
			}
		};
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		try {
			$resolver->resolve(
				array(
					'provider'          => 'gh',
					'repository'        => 'owner/repository',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			);
			self::fail( 'Expected Push-to-Deploy to require webhook normalization.' );
		} catch ( UnsupportedProviderCapability ) {
			self::assertSame( 0, $provider->resolve_calls );
		}
	}

	public function test_mismatched_provider_response_is_rejected(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'owner/repository',
				'repository',
				'1001',
				false,
				'main',
				null
			),
			ProviderCode::parse( 'bb' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'mismatched repository identity' );

		$resolver->resolve(
			array(
				'provider'   => 'bb',
				'repository' => 'owner/repository',
			)
		);
	}

	public function test_trusted_public_lookup_profile_verifies_exactly_then_is_not_persisted(): void {
		$provider = $this->credentialed_resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'owner/repository',
				'repository',
				'1001',
				false,
				'main',
				'public_lookup'
			)
		);
		$result   = ( new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) ) )->resolve(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/repository',
				'credential_id'                       => '',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);

		self::assertNotNull( $provider->request );
		self::assertSame( 'public_lookup', $provider->request->credential_id );
		self::assertNull( $provider->archive_request, 'Public metadata resolution does not verify a branch.' );
		( new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) ) )->resolve_branch(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/repository',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);
		self::assertNotNull( $provider->archive_request );
		self::assertSame( 'public_lookup', $provider->archive_request->repository->credential_id );
		self::assertFalse( $provider->archive_request->repository->private );
		self::assertTrue( $provider->request->public_only );
		self::assertSame( '', $result['credential_id'] );
		self::assertSame( '0', $result['private'] );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result );
		self::assertNull( PackageOperation::from_input( 'install-plugin', $result )->credential_id );
	}

	public function test_chosen_credential_takes_precedence_over_trusted_public_lookup_and_ignores_submitted_lookup_field(): void {
		$provider = $this->credentialed_resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'owner/repository',
				'repository',
				'1001',
				true,
				'main',
				'package_access'
			)
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$result = $resolver->resolve(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/repository',
				'credential_id'                       => 'package_access',
				'public_lookup_profile_id'            => 'stale_submitted_lookup',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);

		self::assertNotNull( $provider->request );
		self::assertSame( 'package_access', $provider->request->credential_id );
		self::assertFalse( $provider->request->public_only );
		self::assertSame( 'package_access', $result['credential_id'] );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result );
	}

	public function test_public_lookup_rejects_private_exact_verification(): void {
		$provider = $this->credentialed_resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'owner/private-repository',
				'private-repository',
				'1002',
				true,
				'main',
				'public_lookup'
			)
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'mismatched repository identity' );

		$resolver->resolve(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/private-repository',
				'provider_repository_identity_source' => 'picker',
			),
			array( 'profile_id' => 'public_lookup' )
		);
	}

	#[DataProvider( 'branch_resolutions' )]
	public function test_trusted_public_lookup_rejects_a_repository_that_turned_private( string $method ): void {
		$provider = $this->credentialed_resolving_provider(
			new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				'owner/private-repository',
				'private-repository',
				'1002',
				true,
				'main',
				'public-profile'
			)
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Repository provider returned mismatched repository identity.' );

		$resolver->$method(
			array(
				'provider'   => 'gh',
				'repository' => 'owner/private-repository',
			),
			array( 'profile_id' => 'public-profile' )
		);
	}

	public function test_unchanged_repository_edit_completes_from_the_stored_package_without_a_provider_lookup(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', 'provider-id-42', true, 'main', 'bitbucket-deploy' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$result = $resolver->resolve_unchanged(
			array_merge( $this->edit_request(), array( 'branch' => 'trunk' ) ),
			$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true )
		);

		self::assertNull( $provider->request, 'An unchanged repository must not trigger a provider lookup.' );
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

	public function test_an_empty_branch_field_needs_the_provider_to_learn_the_default_branch(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', 'provider-id-42', true, 'develop', 'bitbucket-deploy' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		// The edit form's branch field is empty; the stored branch is trunk, which is not the repository default.
		self::assertNull( $resolver->resolve_unchanged( $this->edit_request(), $this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true ) ) );
		self::assertNull( $provider->request, 'Deciding that it needs the provider does not itself call the provider.' );
	}

	/** @return array<string, array{string}> */
	public static function branch_resolutions(): array {
		return array(
			'install or link' => array( 'resolve' ),
			'edit save'       => array( 'resolve_branch' ),
		);
	}

	#[DataProvider( 'branch_resolutions' )]
	public function test_an_empty_branch_field_is_saved_as_the_repository_default_branch_by_name( string $method ): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', 'provider-id-42', false, 'develop', null )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$result = $resolver->$method(
			array(
				'provider'   => 'bb',
				'repository' => 'workspace/repository',
				'branch'     => '',
			)
		);

		self::assertSame( 'develop', $result['branch'] );
		if ( 'resolve_branch' === $method ) {
			self::assertSame( 'develop', $provider->archive_request?->ref, 'The default branch is the one verified.' );
		}
		self::assertSame( 'develop', PackageOperation::from_input( 'edit-plugin', array_merge( $result, array( 'file' => 'fixture/fixture.php' ) ) )->branch );
	}

	public function test_unchanged_public_repository_with_a_credential_stays_public_through_the_stored_fallback(): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', 'provider-id-42', false, 'main', 'bitbucket-deploy' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$resolved = $resolver->resolve_unchanged(
			array_merge( $this->edit_request(), array( 'branch' => 'trunk' ) ),
			$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', false )
		);

		self::assertIsArray( $resolved );
		self::assertSame( '0', $resolved['private'] );
		$operation = PackageOperation::from_input( 'edit-plugin', array_merge( $resolved, array( 'file' => 'fixture/fixture.php' ) ) );
		self::assertFalse( $operation->is_private, 'A fresh lookup would not make a credentialed public repository private; neither may the fallback.' );
		self::assertSame( 'bitbucket-deploy', $operation->credential_id );
	}

	/** @param array<string, mixed> $override */
	#[DataProvider( 'provider_dependent_changes' )]
	public function test_any_provider_dependent_change_still_needs_the_provider( array $override ): void {
		$provider = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/repository', 'repository', 'provider-id-42', true, 'main', 'bitbucket-deploy' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		self::assertNull(
			$resolver->resolve_unchanged(
				array_merge( $this->edit_request(), $override ),
				$this->stored_plugin( 'workspace/repository', 'bitbucket-deploy', true )
			)
		);
		self::assertNull( $provider->request );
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
		);
	}

	public function test_unchanged_repository_edit_still_requires_webhook_capability_for_push_to_deploy(): void {
		$provider = $this->credentialed_resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'repository', 'provider-id-1', false, 'main', null )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$this->expectException( UnsupportedProviderCapability::class );

		$resolver->resolve_unchanged(
			array_merge(
				$this->edit_request(),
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
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry() );
		$result   = $resolver->resolve_unchanged(
			array_merge(
				$this->edit_request(),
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
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry() );

		$this->expectException( UnknownProvider::class );

		$resolver->resolve_unchanged(
			array_merge(
				$this->edit_request(),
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
		$stored->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		$request = array_merge(
			$this->edit_request(),
			array(
				'credential_id'     => '',
				'deployment_policy' => DeploymentPolicy::DISABLED->value,
			)
		);

		self::assertSame( 'main', $stored->get_branch() );
		self::assertNull( ( new PackageRepositoryRequestResolver( new ProviderRegistry() ) )->resolve_unchanged( $request, $stored ) );
	}

	/** @return array<string, mixed> */
	private function edit_request(): array {
		return array(
			'provider'          => 'bb',
			'repository'        => 'workspace/repository',
			'credential_id'     => 'bitbucket-deploy',
			'subdirectory'      => 'resolved-subdir',
			'branch'            => '',
			'deployment_policy' => DeploymentPolicy::MANUAL->value,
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

	/** @return RepositoryProvider&WebhookNormalizer&object{request: ?RepositoryLookupRequest,archive_request:?ArchiveRequest} */
	private function resolving_provider(
		RepositoryDescriptor $descriptor,
		?ProviderCode $registered_code = null
	): RepositoryProvider&WebhookNormalizer {
		$registered_code ??= ProviderCode::parse( 'bb' );
		return new class( $descriptor, $registered_code ) implements RepositoryProvider, WebhookNormalizer {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public ?RepositoryLookupRequest $request;
			public ?ArchiveRequest $archive_request = null;

			public function __construct(
				private RepositoryDescriptor $descriptor,
				private ProviderCode $registered_code
			) {
				$this->request = null;
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->registered_code, 'Fixture', 'https://example.test/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				$this->request = $request;

				return $this->descriptor;
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				$this->archive_request = $request;
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of normalize_webhook retains the production method contract; these inputs do not affect this controlled result.
			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				throw new RuntimeException( 'Webhook normalization is not used by this test.' );
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new InertWebhookPolicy( $this->registered_code );
			}

			public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
				throw new RuntimeException( 'Webhook readiness is not used by this test.' );
			}
		};
	}

	public function test_browser_and_programmatic_callers_resolve_the_same_repository_identity_with_backslashes(): void {
		$locator               = "owner\\team/repo'name";
		$provider_id           = "opaque\\id'42";
		$descriptor            = new RepositoryDescriptor(
			ProviderCode::parse( 'bb' ),
			$locator,
			'repo-name',
			$provider_id,
			true,
			'main',
			'deploy-profile'
		);
		$browser_provider      = $this->resolving_provider( $descriptor );
		$programmatic_provider = $this->resolving_provider( $descriptor );
		$browser_resolver      = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $browser_provider ) ) );
		$programmatic_resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $programmatic_provider ) ) );

		// WordPress magic-slashes browser POST values; browser resolve() unslashes all fields once at entry.
		$browser_result = $browser_resolver->resolve(
			array(
				'provider'               => 'bb',
				'repository'             => "owner\\\\team/repo\\'name",
				'provider_repository_id' => "opaque\\\\id\\'42",
				'credential_id'          => 'deploy-profile',
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			)
		);

		// Programmatic callers pass already-normalized values without triggering wp_unslash().
		$programmatic_result = $programmatic_resolver->resolve_repository(
			'bb',
			$locator,
			'deploy-profile',
			$provider_id,
			DeploymentPolicy::AUTOMATIC
		);

		self::assertNotNull( $browser_provider->request );
		self::assertNotNull( $programmatic_provider->request );
		self::assertSame( $locator, $browser_provider->request->locator );
		self::assertSame( $locator, $programmatic_provider->request->locator );
		self::assertSame( 'deploy-profile', $browser_provider->request->credential_id );
		self::assertSame( 'deploy-profile', $programmatic_provider->request->credential_id );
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
		$locator         = "owner\\team/repo'name";
		$provider_id     = "opaque\\id'42";
		$descriptor      = new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$locator,
			'repo-name',
			$provider_id,
			true,
			'main',
			'deploy-profile'
		);
		$seen_lookups    = array();
		$seen_references = array();
		$provider        = $this->createMockForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				CredentialedPublicRepositoryBrowser::class,
				\RAN\RepositoryProvider\RepositoryReleaseCandidateListing::class,
				\RAN\RepositoryProvider\RepositoryReleaseInspector::class,
				\RAN\RepositoryProvider\RepositoryReleaseAcquirer::class,
				\RAN\RepositoryProvider\RepositoryReleaseMetadata::class,
				\RAN\RepositoryProvider\RepositoryReleaseNativeTargets::class,
			)
		);
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'get_public_repository_browse_metadata' )->willReturn( new PublicRepositoryBrowseMetadata( true ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( RepositoryLookupRequest $request ) use ( &$seen_lookups, $descriptor ): RepositoryDescriptor {
				$seen_lookups[] = $request;
				return $descriptor;
			}
		);
		$provider->method( 'list_release_candidates' )->willReturnCallback(
			static function ( string $type, \RAN\RepositoryProvider\RepositoryReference $reference, string $channel ) use ( &$seen_references ): \RAN\RepositoryProvider\RepositoryReleaseCandidateList {
				unset( $type, $channel );
				$seen_references[] = $reference;
				return new \RAN\RepositoryProvider\RepositoryReleaseCandidateList(
					array(
						new \RAN\RepositoryProvider\RepositoryReleaseCandidate( '42', 'v1.0.0', '1.0.0', false, '2026-08-17T12:00:00Z', array( 'repo-name.zip' ) ),
					)
				);
			}
		);
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$registry = new ProviderRegistry( array( $provider ) );
		$reader   = new \RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader(
			new PackageRepositoryRequestResolver( $registry ),
			$registry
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
		self::assertCount( 2, $seen_lookups );
		self::assertSame( $locator, $seen_lookups[0]->locator );
		self::assertSame( $locator, $seen_lookups[1]->locator );
		self::assertSame( 'deploy-profile', $seen_lookups[0]->credential_id );
		self::assertSame( 'deploy-profile', $seen_lookups[1]->credential_id );
		self::assertFalse( $seen_lookups[0]->public_only );
		self::assertFalse( $seen_lookups[1]->public_only );
		self::assertCount( 2, $seen_references );
		self::assertSame( $seen_references[0]->locator, $seen_references[1]->locator );
		self::assertSame( $seen_references[0]->provider_repository_id, $seen_references[1]->provider_repository_id );
		self::assertSame( 'deploy-profile', $seen_references[0]->credential_id );
		self::assertSame( 'deploy-profile', $seen_references[1]->credential_id );
	}

	/** @return RepositoryProvider&CredentialedPublicRepositoryBrowser&object{request: ?RepositoryLookupRequest,archive_request:?ArchiveRequest} */
	private function credentialed_resolving_provider(
		RepositoryDescriptor $descriptor
	): RepositoryProvider&CredentialedPublicRepositoryBrowser {
		return new class( $descriptor ) implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public ?RepositoryLookupRequest $request = null;
			public ?ArchiveRequest $archive_request  = null;

			public function __construct( private RepositoryDescriptor $descriptor ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract; these inputs do not affect this controlled result.
			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				throw new RuntimeException( 'Repository browsing is not used by this test.' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				$this->request = $request;

				return $this->descriptor;
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				$this->archive_request = $request;
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) );
			}
		};
	}

	public function test_list_branches_requires_optional_capability_and_enforces_expected_repository_id(): void {
		$without_lister = $this->resolving_provider(
			new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'owner/repo', 'repo', 'repo-1', false, 'main', null )
		);
		$resolver_no    = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $without_lister ) ) );

		try {
			$resolver_no->list_branches(
				array(
					'provider'   => 'bb',
					'repository' => 'owner/repo',
				)
			);
			self::fail( 'Expected UnsupportedProviderCapability when provider does not implement RepositoryBranchLister.' );
		} catch ( \RAN\RepositoryProvider\UnsupportedProviderCapability ) {
			self::assertNull( $without_lister->request, 'Missing capability must fail before resolving the repository.' );
		}

		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-42', false, 'main', null );
		$lister     = new class( $descriptor ) implements RepositoryProvider, \RAN\RepositoryProvider\RepositoryBranchLister {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public ?\RAN\RepositoryProvider\RepositoryBranchListRequest $list_request = null;

			public function __construct( private RepositoryDescriptor $descriptor ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				return $this->descriptor;
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) );
			}

			public function list_branches( \RAN\RepositoryProvider\RepositoryBranchListRequest $request ): \RAN\RepositoryProvider\RepositoryBranchListResult {
				$this->list_request = $request;
				return new \RAN\RepositoryProvider\RepositoryBranchListResult(
					array( 'main', 'develop', 'release/1.0' ),
					null,
					\RAN\RepositoryProvider\RepositoryBranchListResult::LIMIT
				);
			}
		};
		$resolver   = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $lister ) ) );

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
		self::assertSame( \RAN\RepositoryProvider\RepositoryBranchListResult::LIMIT, $listed['partial_reason'] );
		self::assertNotNull( $lister->list_request );
		self::assertSame( 'repo-42', $lister->list_request->repository->provider_repository_id );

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
}
