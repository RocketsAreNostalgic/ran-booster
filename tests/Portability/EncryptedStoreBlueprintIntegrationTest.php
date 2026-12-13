<?php
/**
 * Integration tests for encrypted SecretsFile storage and Transporter Blueprint credential handling.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

// Native temporary files model two independent target sites.
// Base64 is used only to prove that key material is absent from the envelope.

use PHPUnit\Framework\TestCase;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperationService;
use RAN\PackageSource;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RuntimeException;
use ReflectionClass;
use ZipArchive;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;


final class EncryptedStoreBlueprintIntegrationTest extends TestCase {
	// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep the fixture token split so credential scanners do not treat it as a live PAT.
	private const CLASSIC_TOKEN = 'ghp_' . 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';

	private string $root;
	private string $source_path;
	private string $target_path;
	private string $archive_path;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->root         = sys_get_temp_dir() . '/ran-booster-two-site-' . bin2hex( random_bytes( 8 ) );
		$this->source_path  = $this->root . '/source/secrets.json';
		$this->target_path  = $this->root . '/target/secrets.json';
		$this->archive_path = $this->root . '/blueprint.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->source_path ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->target_path ), 0700, true ) );
		InMemorySiteKeyStore::reset( $this->source_path );
		InMemorySiteKeyStore::reset( $this->target_path );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->remove_tree( $this->root );
		InMemorySiteKeyStore::reset( $this->source_path );
		InMemorySiteKeyStore::reset( $this->target_path );
	}

	public function test_blueprint_v1_reencrypts_imported_credential_and_retains_it_after_alater_package_failure(): void {
		$codec            = new EncryptedSecretsEnvelopeCodec();
		$source_key_store = new InMemorySiteKeyStore( $this->source_path );
		$target_key_store = new InMemorySiteKeyStore( $this->target_path );
		$source_policies  = new ProviderSecretPolicyCatalog();
		$source_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$target_policies = new ProviderSecretPolicyCatalog();
		$target_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$source_secrets = new SecretsFile(
			$this->source_path,
			array(),
			$source_policies,
			$source_key_store,
			$codec
		);
		$target_secrets = new SecretsFile(
			$this->target_path,
			array(),
			$target_policies,
			$target_key_store,
			$codec
		);
		$source_secrets->save_credential(
			'gh',
			'source-credential',
			array(
				'label'         => 'Portable credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			self::CLASSIC_TOKEN
		);

		$blueprint = $this->exporter( $source_secrets )->export( array( 'gh' => array( 'source-credential' ) ) );
		$password  = 'correct-horse-battery-staple';
		( new BlueprintArchive() )->write_to( $this->archive_path, $blueprint, $password );
		$imported = ( new BlueprintArchive() )->read_from( $this->archive_path, $password );
		self::assertSame( $blueprint->canonical_json(), $imported->canonical_json() );

		$credential   = $imported->credentials[0];
		$orphaned_key = $target_key_store->load_or_create()['key'];
		try {
			$target_secrets->import_credentials_if_absent( $imported, $credential );
			self::fail( 'Blueprint import must not overwrite a key whose encrypted sidecar is missing.' );
		} catch ( \RAN\Secrets\SecretsStorageUnavailable $failure ) {
			self::assertSame( 'storage_file_missing', $failure->reason() );
		}
		self::assertSame( $orphaned_key, $target_key_store->load( false ) );
		self::assertTrue( $target_secrets->can_reset_orphaned_key_at( $this->target_path ) );
		$target_secrets->reset_orphaned_key_at( $this->target_path );
		self::assertNull( $target_key_store->load( false ) );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertFileExists( $this->target_path . '.lock' );

		$target_secrets->assert_managed_storage_ready();
		$provider = new TemporaryCredentialProvider( $target_secrets->credentials_for( 'gh' ), 0, 'repository-id', false, 'gh', 'GitHub', self::CLASSIC_TOKEN );
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$verifier = new BlueprintRepositoryVerifier( $registry, $target_secrets );
		$preview  = $verifier->verify(
			new BlueprintPlanItem( $imported->packages[0], TargetPackageAction::INSTALL, TargetPackageReason::NONE ),
			$credential,
			BlueprintCredentialAction::IMPORT
		);

		self::assertSame( TargetPackageAction::INSTALL, $preview->action );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertNull( $target_key_store->load() );

		$managed_package = $this->createStub( Package::class );
		$managed_package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$managed_package->method( 'get_identifier' )->willReturn( $imported->packages[0]->identifier );
		$managed_package->method( 'get_display_name' )->willReturn( $imported->packages[0]->display_name );
		$managed_package->method( 'get_provider_code' )->willReturn( $imported->packages[0]->provider );
		$managed_package->method( 'get_provider_repository_id' )->willReturn( $imported->packages[0]->provider_repository_id );
		$managed_package->method( 'get_repository' )->willReturn(
			new ManagedRepository(
				$imported->packages[0]->provider,
				$imported->packages[0]->repository,
				$imported->packages[0]->provider_repository_id,
				$imported->packages[0]->branch,
				true,
				'missing-source-profile'
			)
		);
		$managed_package->method( 'get_branch' )->willReturn( $imported->packages[0]->branch );
		$managed_package->method( 'get_subdirectory' )->willReturn( $imported->packages[0]->subdirectory );
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( true );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $managed_package );

		$application = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			$verifier,
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$target_secrets
		);
		$decisions   = array(
			0 => array(
				'action'    => BlueprintCredentialAction::IMPORT,
				'target_id' => null,
			),
		);
		$review      = $application->review( $imported, $decisions );
		self::assertSame( TargetPackageAction::MANAGED, $review[0]->action );
		self::assertFileDoesNotExist( $this->target_path );
		$apply_item = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'apply_item' );
		$managed    = $application->apply(
			$imported,
			0,
			'managed',
			$decisions,
			null,
			false,
			false,
			null
		);
		self::assertSame( 'credential_available', $managed['status'] );
		self::assertSame( 'transferred_available', $managed['credential_state'] );
		self::assertStringContainsString( 'managed package settings were not changed', $managed['message'] );
		self::assertFileExists( $this->target_path );
		self::assertIsString( $target_key_store->load( false ) );

		$lost_target_key = $target_key_store->load( false );
		self::assertNotNull( $lost_target_key );
		self::assertTrue( $target_key_store->delete_exact( $lost_target_key ) );
		try {
			$target_secrets->import_credentials_if_absent( $imported, $credential );
			self::fail( 'Blueprint import must not overwrite ciphertext whose database key is missing.' );
		} catch ( \RAN\Secrets\SecretsStorageUnavailable $failure ) {
			self::assertSame( 'storage_key_missing', $failure->reason() );
		}
		self::assertTrue( $target_secrets->can_reset_orphaned_ciphertext_at( $this->target_path ) );
		$target_secrets->reset_orphaned_ciphertext_at( $this->target_path );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertFileExists( $this->target_path . '.lock' );
		self::assertNull( $target_key_store->load( false ) );

		$recovered = $application->apply(
			$imported,
			0,
			'managed',
			$decisions,
			null,
			false,
			false,
			null
		);
		self::assertSame( 'credential_available', $recovered['status'] );
		self::assertFileExists( $this->target_path );
		self::assertNotNull( $target_key_store->load( false ) );

		$result      = $apply_item->invoke( $application, $imported, $preview, $credential, 'import', null, false );
		$second_item = new BlueprintPlanItem( $imported->packages[1], TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		$second      = $apply_item->invoke( $application, $imported, $second_item, $credential, 'import', null, false );
		$retry       = $apply_item->invoke( $application, $imported, $preview, $credential, 'import', null, false );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'transferred_available', $result['credential_state'] );
		self::assertStringContainsString( 'could not apply this package', $result['message'] );
		self::assertSame( 'failed', $second['status'] );
		self::assertSame( 'transferred_available', $second['credential_state'] );
		self::assertSame( 'failed', $retry['status'] );
		self::assertSame( 'transferred_available', $retry['credential_state'] );
		$target_id = $target_secrets->import_credentials_if_absent( $imported, $credential )[0];
		$material  = $target_secrets->credential_material( 'gh', $target_id );
		self::assertNotNull( $material );
		self::assertSame(
			self::CLASSIC_TOKEN,
			$material['secret']
		);
		$tag = $target_secrets->credential_material_tag( 'gh', $target_id );
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{32}\z/', (string) $tag );
		self::assertSame( $target_id, $target_secrets->import_credentials_if_absent( $imported, $credential )[0] );
		self::assertSame( $tag, $target_secrets->credential_material_tag( 'gh', $target_id ), 'A re-import reuses the record and its material tag.' );
		self::assertSame( array( $target_id ), array_keys( $target_secrets->credential_profiles( 'gh' ) ) );

		$source_key = $source_key_store->load();
		$target_key = $target_key_store->load();
		self::assertIsString( $source_key );
		self::assertIsString( $target_key );
		self::assertNotSame( $source_key, $target_key );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$envelope = (string) file_get_contents( $this->target_path );
		self::assertStringNotContainsString( self::CLASSIC_TOKEN, $envelope );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
		self::assertStringNotContainsString( base64_encode( $source_key ), $envelope );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
		self::assertStringNotContainsString( base64_encode( $target_key ), $envelope );

		$this->expectException( RuntimeException::class );
		$codec->decrypt( $envelope, $source_key );
	}

	public function test_reexport_with_rotated_secret_keeps_portable_id_and_refuses_silent_overwrite(): void {
		$codec            = new EncryptedSecretsEnvelopeCodec();
		$source_key_store = new InMemorySiteKeyStore( $this->source_path );
		$target_key_store = new InMemorySiteKeyStore( $this->target_path );
		$source_policies  = new ProviderSecretPolicyCatalog();
		$source_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$target_policies = new ProviderSecretPolicyCatalog();
		$target_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$source_secrets = new SecretsFile( $this->source_path, array(), $source_policies, $source_key_store, $codec );
		$target_secrets = new SecretsFile( $this->target_path, array(), $target_policies, $target_key_store, $codec );
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep the fixture token split so credential scanners do not treat it as a live PAT.
		$rotated_token = 'ghp_' . 'ZYXWVUTSRQPONMLKJIHGFEDCBA9876543210abcd';

		$source_secrets->save_credential(
			'gh',
			'source-credential',
			array(
				'label'         => 'Portable credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			self::CLASSIC_TOKEN
		);

		$password        = 'correct-horse-battery-staple';
		$archive         = new BlueprintArchive();
		$first_blueprint = $this->exporter( $source_secrets )->export( array( 'gh' => array( 'source-credential' ) ) );
		$archive->write_to( $this->archive_path, $first_blueprint, $password );
		$first_imported = $archive->read_from( $this->archive_path, $password );

		$target_id = $target_secrets->import_credentials_if_absent( $first_imported, $first_imported->credentials[0] )[0];
		$tag       = $target_secrets->credential_material_tag( 'gh', $target_id );
		self::assertMatchesRegularExpression( '/\Aportable_[0-9a-f]{55}\z/', $target_id );

		// Re-exporting the exact same credential re-imports idempotently under the same portable ID.
		$repeat_blueprint = $this->exporter( $source_secrets )->export( array( 'gh' => array( 'source-credential' ) ) );
		$archive->write_to( $this->archive_path, $repeat_blueprint, $password );
		$repeat_imported = $archive->read_from( $this->archive_path, $password );
		self::assertSame( $first_imported->artifact_identity(), $repeat_imported->artifact_identity() );
		self::assertSame( $target_id, $target_secrets->import_credentials_if_absent( $repeat_imported, $repeat_imported->credentials[0] )[0] );
		self::assertSame( $tag, $target_secrets->credential_material_tag( 'gh', $target_id ) );

		// Rotating only the source secret keeps the exact artifact identity and refuses silent overwrite on the target.
		$source_secrets->save_credential(
			'gh',
			'source-credential',
			array(
				'label'         => 'Portable credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$rotated_token
		);
		$rotated_blueprint = $this->exporter( $source_secrets )->export( array( 'gh' => array( 'source-credential' ) ) );
		$archive->write_to( $this->archive_path, $rotated_blueprint, $password );
		$rotated_imported = $archive->read_from( $this->archive_path, $password );

		self::assertSame( $first_imported->artifact_identity(), $rotated_imported->artifact_identity() );
		try {
			$target_secrets->import_credentials_if_absent( $rotated_imported, $rotated_imported->credentials[0] );
			self::fail( 'Expected a re-exported blueprint with a rotated secret to fail closed on import.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'A portability credential conflicts with an existing target credential.', $exception->getMessage() );
		}

		$material = $target_secrets->credential_material( 'gh', $target_id );
		self::assertNotNull( $material );
		self::assertSame( self::CLASSIC_TOKEN, $material['secret'] );
		self::assertSame( $tag, $target_secrets->credential_material_tag( 'gh', $target_id ) );
		self::assertSame( array( $target_id ), array_keys( $target_secrets->credential_profiles( 'gh' ) ) );
	}

	public function test_numeric_string_labels_and_themes_keep_secret_free_portable_ids_across_v2_and_v3_and_fail_closed_on_rotation(): void {
		$codec           = new EncryptedSecretsEnvelopeCodec();
		$target_policies = new ProviderSecretPolicyCatalog();
		$target_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );

		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_01 = 'ghp_' . 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz01AA';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_01_rot = 'ghp_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa01BB';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_1 = 'ghp_' . 'mmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmm11AA';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_1_rot = 'ghp_' . 'yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy11BB';

		$packages = array(
			new BlueprintPackage( 'theme', '1', 'Theme One', 'gh', 'repo-1', 'owner/theme-1', 'main', null ),
			new BlueprintPackage( 'theme', '01', 'Theme Zero One', 'gh', 'repo-01', 'owner/theme-01', 'main', null ),
		);
		$base     = new PackageBlueprint(
			$packages,
			array(
				new BlueprintCredential(
					'gh',
					'1',
					'classic',
					array( 'owner' => '' ),
					$token_1,
					array(
						array(
							'type'       => 'theme',
							'identifier' => '1',
						),
					)
				),
				new BlueprintCredential(
					'gh',
					'01',
					'classic',
					array( 'owner' => '' ),
					$token_01,
					array(
						array(
							'type'       => 'theme',
							'identifier' => '01',
						),
					)
				),
			)
		);
		$rot_01   = new PackageBlueprint(
			$packages,
			array(
				new BlueprintCredential(
					'gh',
					'1',
					'classic',
					array( 'owner' => '' ),
					$token_1,
					array(
						array(
							'type'       => 'theme',
							'identifier' => '1',
						),
					)
				),
				new BlueprintCredential(
					'gh',
					'01',
					'classic',
					array( 'owner' => '' ),
					$token_01_rot,
					array(
						array(
							'type'       => 'theme',
							'identifier' => '01',
						),
					)
				),
			)
		);
		$rot_1    = new PackageBlueprint(
			$packages,
			array(
				new BlueprintCredential(
					'gh',
					'1',
					'classic',
					array( 'owner' => '' ),
					$token_1_rot,
					array(
						array(
							'type'       => 'theme',
							'identifier' => '1',
						),
					)
				),
				new BlueprintCredential(
					'gh',
					'01',
					'classic',
					array( 'owner' => '' ),
					$token_01,
					array(
						array(
							'type'       => 'theme',
							'identifier' => '01',
						),
					)
				),
			)
		);

		foreach ( array( 2, 3 ) as $version ) {
			$encode = static fn ( PackageBlueprint $blueprint ): string => 2 === $version
				? str_replace( '"version":3', '"version":2', $blueprint->canonical_json() )
				: $blueprint->canonical_json();

			$read_base   = PackageBlueprint::from_json( $encode( $base ) );
			$read_rot_01 = PackageBlueprint::from_json( $encode( $rot_01 ) );
			$read_rot_1  = PackageBlueprint::from_json( $encode( $rot_1 ) );

			self::assertSame( $read_base->artifact_identity(), $read_rot_01->artifact_identity(), 'v' . $version );
			self::assertSame( $read_base->artifact_identity(), $read_rot_1->artifact_identity(), 'v' . $version );

			$primary_path = $this->root . '/target/numeric-v' . $version . '.json';
			$fresh_01     = $this->root . '/target/numeric-v' . $version . '-rot01.json';
			$fresh_1      = $this->root . '/target/numeric-v' . $version . '-rot1.json';
			$primary      = new SecretsFile( $primary_path, array(), $target_policies, new InMemorySiteKeyStore( $primary_path ), $codec );
			$store_01     = new SecretsFile( $fresh_01, array(), $target_policies, new InMemorySiteKeyStore( $fresh_01 ), $codec );
			$store_1      = new SecretsFile( $fresh_1, array(), $target_policies, new InMemorySiteKeyStore( $fresh_1 ), $codec );

			try {
				$ids        = $primary->import_credentials_if_absent( $read_base, ...$read_base->credentials );
				$ids_rot_01 = $store_01->import_credentials_if_absent( $read_rot_01, ...$read_rot_01->credentials );
				$ids_rot_1  = $store_1->import_credentials_if_absent( $read_rot_1, ...$read_rot_1->credentials );

				self::assertCount( 2, $ids );
				self::assertNotSame( $ids[0], $ids[1] );
				self::assertSame( $ids, $ids_rot_01, 'Rotating label 01 secret must keep both portable IDs unchanged in v' . $version );
				self::assertSame( $ids, $ids_rot_1, 'Rotating label 1 secret must keep both portable IDs unchanged in v' . $version );

				$tag_0 = $primary->credential_material_tag( 'gh', $ids[0] );
				$tag_1 = $primary->credential_material_tag( 'gh', $ids[1] );

				foreach ( array(
					'rotated 01' => $read_rot_01,
					'rotated 1'  => $read_rot_1,
				) as $case => $rotated ) {
					try {
						$primary->import_credentials_if_absent( $rotated, ...$rotated->credentials );
						self::fail( 'Expected conflict on ' . $case . ' in v' . $version );
					} catch ( RuntimeException $exception ) {
						self::assertSame( 'A portability credential conflicts with an existing target credential.', $exception->getMessage() );
					}
					self::assertSame( $token_01, $primary->credential_material( 'gh', $ids[0] )['secret'] ?? null );
					self::assertSame( $token_1, $primary->credential_material( 'gh', $ids[1] )['secret'] ?? null );
					self::assertSame( $tag_0, $primary->credential_material_tag( 'gh', $ids[0] ) );
					self::assertSame( $tag_1, $primary->credential_material_tag( 'gh', $ids[1] ) );
				}
			} finally {
				InMemorySiteKeyStore::reset( $primary_path );
				InMemorySiteKeyStore::reset( $fresh_01 );
				InMemorySiteKeyStore::reset( $fresh_1 );
			}
		}
	}

	public function test_shared_label_credentials_for_distinct_packages_export_roundtrip_and_project_distinct_portable_ids(): void {
		$codec            = new EncryptedSecretsEnvelopeCodec();
		$source_key_store = new InMemorySiteKeyStore( $this->source_path );
		$target_key_store = new InMemorySiteKeyStore( $this->target_path );
		$source_policies  = new ProviderSecretPolicyCatalog();
		$source_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$target_policies = new ProviderSecretPolicyCatalog();
		$target_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$source_secrets = new SecretsFile( $this->source_path, array(), $source_policies, $source_key_store, $codec );
		$target_secrets = new SecretsFile( $this->target_path, array(), $target_policies, $target_key_store, $codec );

		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_a = 'ghp_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1111';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_b = 'ghp_' . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2222';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_a_rotated = 'ghp_' . 'cccccccccccccccccccccccccccccccccccc3333';

		$source_secrets->save_credential(
			'gh',
			'source-a',
			array(
				'label'         => 'Agency GitHub token',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$token_a
		);
		$source_secrets->save_credential(
			'gh',
			'source-b',
			array(
				'label'         => 'Agency GitHub token',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$token_b
		);

		$packages = array();
		foreach ( array(
			'first/first.php'   => array( 'First', 'source-a' ),
			'second/second.php' => array( 'Second', 'source-b' ),
		) as $identifier => [$display_name, $credential_id] ) {
			$package = $this->createStub( Package::class );
			$package->method( 'get_identifier' )->willReturn( $identifier );
			$package->method( 'get_display_name' )->willReturn( $display_name );
			$package->method( 'get_slug' )->willReturn( explode( '/', $identifier, 2 )[0] );
			$package->method( 'get_provider_code' )->willReturn( 'gh' );
			$package->method( 'get_provider_repository_id' )->willReturn( 'repo-' . $credential_id );
			$package->method( 'get_repository' )->willReturn(
				new ManagedRepository( 'gh', 'owner/' . $credential_id, 'repo-' . $credential_id, 'main', true, $credential_id )
			);
			$package->method( 'get_branch' )->willReturn( 'main' );
			$package->method( 'is_private' )->willReturn( true );
			$package->method( 'get_subdirectory' )->willReturn( null );
			$package->method( 'get_credential_id' )->willReturn( $credential_id );
			$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
			$package->method( 'get_source_revision' )->willReturn( 1 );
			$packages[ $identifier ] = $package;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$exporter = new ManagedPackageBlueprintExporter( $plugins, $themes, $source_secrets, public_lookup_profiles: new InMemoryPublicRepositoryLookupProfileStore() );

		$password  = 'correct-horse-battery-staple';
		$archive   = new BlueprintArchive();
		$blueprint = $exporter->export( array( 'gh' => array( 'source-a', 'source-b' ) ) );
		$archive->write_to( $this->archive_path, $blueprint, $password );
		$imported = $archive->read_from( $this->archive_path, $password );

		self::assertCount( 2, $imported->credentials );
		$ids = $target_secrets->import_credentials_if_absent( $imported, ...$imported->credentials );
		self::assertCount( 2, $ids );
		self::assertNotSame( $ids[0], $ids[1] );
		self::assertSame( $token_a, $target_secrets->credential_material( 'gh', $ids[0] )['secret'] ?? null );
		self::assertSame( $token_b, $target_secrets->credential_material( 'gh', $ids[1] )['secret'] ?? null );

		$tag_a = $target_secrets->credential_material_tag( 'gh', $ids[0] );
		$tag_b = $target_secrets->credential_material_tag( 'gh', $ids[1] );

		// Rotate only source-a's secret; both IDs stay unchanged and re-import fails closed without overwriting either credential.
		$source_secrets->save_credential(
			'gh',
			'source-a',
			array(
				'label'         => 'Agency GitHub token',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$token_a_rotated
		);
		$rotated_blueprint = $exporter->export( array( 'gh' => array( 'source-a', 'source-b' ) ) );
		$archive->write_to( $this->archive_path, $rotated_blueprint, $password );
		$rotated_imported = $archive->read_from( $this->archive_path, $password );

		self::assertSame( $imported->artifact_identity(), $rotated_imported->artifact_identity() );
		$fresh_path = $this->root . '/target/shared-label-fresh.json';
		$fresh      = new SecretsFile( $fresh_path, array(), $target_policies, new InMemorySiteKeyStore( $fresh_path ), $codec );
		try {
			self::assertSame( $ids, $fresh->import_credentials_if_absent( $rotated_imported, ...$rotated_imported->credentials ) );
		} finally {
			InMemorySiteKeyStore::reset( $fresh_path );
		}

		try {
			$target_secrets->import_credentials_if_absent( $rotated_imported, ...$rotated_imported->credentials );
			self::fail( 'Expected rotated secret for shared-label credential to fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'A portability credential conflicts with an existing target credential.', $exception->getMessage() );
		}
		self::assertSame( $token_a, $target_secrets->credential_material( 'gh', $ids[0] )['secret'] ?? null );
		self::assertSame( $token_b, $target_secrets->credential_material( 'gh', $ids[1] )['secret'] ?? null );
		self::assertSame( $tag_a, $target_secrets->credential_material_tag( 'gh', $ids[0] ) );
		self::assertSame( $tag_b, $target_secrets->credential_material_tag( 'gh', $ids[1] ) );
	}

	public function test_legacy_writer_v2_and_sealed_v3_archives_import_and_keep_secret_free_portable_ids(): void {
		$codec           = new EncryptedSecretsEnvelopeCodec();
		$target_policies = new ProviderSecretPolicyCatalog();
		$target_policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$password = 'correct-horse-battery-staple';
		$archive  = new BlueprintArchive();

		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$fine_token = 'github_pat_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1111';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$fine_rotated = 'github_pat_' . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2222';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$classic_token = 'ghp_' . 'cccccccccccccccccccccccccccccccccccc3333';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$lookup_token = 'ghp_' . 'dddddddddddddddddddddddddddddddddddd4444';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$lookup_rotated = 'ghp_' . 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee5555';

		// 1. Old-writer V2 archive with two different GitHub credential profiles:
		// Legacy `<=>` sorts label 'Alpha' (fine-grained, owner 'acme') before 'Zeta' (classic, owner ''),
		// whereas new canonical JSON `strcmp()` sorts `{"owner":""}` before `{"owner":"acme"}`.
		$v2_packages = array(
			new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Alpha', 'gh', 'repo-a', 'acme/alpha', 'main', null ),
			new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Zeta', 'gh', 'repo-z', 'acme/zeta', 'main', null ),
		);
		$alpha_cred  = new BlueprintCredential(
			'gh',
			'Alpha',
			'fine-grained',
			array( 'owner' => 'acme' ),
			$fine_token,
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'alpha/alpha.php',
				),
			)
		);
		$zeta_cred   = new BlueprintCredential(
			'gh',
			'Zeta',
			'classic',
			array( 'owner' => '' ),
			$classic_token,
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'zeta/zeta.php',
				),
			)
		);
		$v2_new_json = str_replace( '"version":3', '"version":2', ( new PackageBlueprint( $v2_packages, array( $alpha_cred, $zeta_cred ) ) )->canonical_json() );
		$v2_decoded  = json_decode( $v2_new_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( array( 'Zeta', 'Alpha' ), array_column( $v2_decoded['credentials'], 'label' ) );
		$v2_decoded['credentials'] = array_reverse( $v2_decoded['credentials'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces legacy writer V2 wire bytes.
		$v2_legacy_json  = json_encode( $v2_decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$v2_rotated_json = str_replace( $fine_token, $fine_rotated, $v2_legacy_json );

		$v2_legacy_path  = $this->root . '/legacy-v2.zip';
		$v2_rotated_path = $this->root . '/legacy-v2-rotated.zip';
		$this->write_sealed_archive( $v2_legacy_path, $v2_legacy_json, $password );
		$this->write_sealed_archive( $v2_rotated_path, $v2_rotated_json, $password );

		$v2_read         = $archive->read_from( $v2_legacy_path, $password );
		$v2_read_rotated = $archive->read_from( $v2_rotated_path, $password );
		self::assertSame( $v2_read->artifact_identity(), $v2_read_rotated->artifact_identity() );

		$v2_store_path = $this->root . '/target/legacy-v2-store.json';
		$v2_fresh_path = $this->root . '/target/legacy-v2-fresh.json';
		$v2_store      = new SecretsFile( $v2_store_path, array(), $target_policies, new InMemorySiteKeyStore( $v2_store_path ), $codec );
		$v2_fresh      = new SecretsFile( $v2_fresh_path, array(), $target_policies, new InMemorySiteKeyStore( $v2_fresh_path ), $codec );
		try {
			$v2_ids         = $v2_store->import_credentials_if_absent( $v2_read, ...$v2_read->credentials );
			$v2_rotated_ids = $v2_fresh->import_credentials_if_absent( $v2_read_rotated, ...$v2_read_rotated->credentials );
			self::assertSame( $v2_ids, $v2_rotated_ids );

			$tag_alpha = $v2_store->credential_material_tag( 'gh', $v2_ids[0] );
			try {
				$v2_store->import_credentials_if_absent( $v2_read_rotated, $v2_read_rotated->credentials[0] );
				self::fail( 'Expected rotated secret in legacy V2 archive to fail closed on re-import.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'A portability credential conflicts with an existing target credential.', $exception->getMessage() );
			}
			self::assertSame( $fine_token, $v2_store->credential_material( 'gh', $v2_ids[0] )['secret'] ?? null );
			self::assertSame( $tag_alpha, $v2_store->credential_material_tag( 'gh', $v2_ids[0] ) );
		} finally {
			InMemorySiteKeyStore::reset( $v2_store_path );
			InMemorySiteKeyStore::reset( $v2_fresh_path );
		}

		// 2. Old-writer sealed V3 archive with one package credential and one public-lookup credential:
		// Legacy `<=>` places 6-key 'Package token' before 7-key 'Lookup token', whereas new canonical JSON `strcmp()` reverses them.
		$v3_package  = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-1', 'acme/example', 'main', null );
		$v3_plain    = new BlueprintCredential(
			'gh',
			'Package token',
			'classic',
			array( 'owner' => '' ),
			$classic_token,
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			)
		);
		$v3_lookup   = new BlueprintCredential( 'gh', 'Lookup token', 'classic', array( 'owner' => '' ), $lookup_token, array(), true );
		$v3_new_json = ( new PackageBlueprint( array( $v3_package ), array( $v3_lookup, $v3_plain ) ) )->canonical_json();
		$v3_decoded  = json_decode( $v3_new_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( array( 'Lookup token', 'Package token' ), array_column( $v3_decoded['credentials'], 'label' ) );
		$v3_decoded['credentials'] = array_reverse( $v3_decoded['credentials'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces legacy writer V3 wire bytes.
		$v3_legacy_json  = json_encode( $v3_decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$v3_rotated_json = str_replace( $lookup_token, $lookup_rotated, $v3_legacy_json );

		$v3_legacy_path  = $this->root . '/legacy-v3.zip';
		$v3_rotated_path = $this->root . '/legacy-v3-rotated.zip';
		$this->write_sealed_archive( $v3_legacy_path, $v3_legacy_json, $password );
		$this->write_sealed_archive( $v3_rotated_path, $v3_rotated_json, $password );

		$v3_read         = $archive->read_from( $v3_legacy_path, $password );
		$v3_read_rotated = $archive->read_from( $v3_rotated_path, $password );
		self::assertSame( array( false, true ), array_map( static fn ( BlueprintCredential $credential ): bool => $credential->public_lookup, $v3_read->credentials ) );
		self::assertSame( $v3_read->artifact_identity(), $v3_read_rotated->artifact_identity() );

		$v3_store_path = $this->root . '/target/legacy-v3-store.json';
		$v3_fresh_path = $this->root . '/target/legacy-v3-fresh.json';
		$v3_store      = new SecretsFile( $v3_store_path, array(), $target_policies, new InMemorySiteKeyStore( $v3_store_path ), $codec );
		$v3_fresh      = new SecretsFile( $v3_fresh_path, array(), $target_policies, new InMemorySiteKeyStore( $v3_fresh_path ), $codec );
		try {
			$v3_ids         = $v3_store->import_credentials_if_absent( $v3_read, ...$v3_read->credentials );
			$v3_rotated_ids = $v3_fresh->import_credentials_if_absent( $v3_read_rotated, ...$v3_read_rotated->credentials );
			self::assertSame( $v3_ids, $v3_rotated_ids );

			$tag_lookup = $v3_store->credential_material_tag( 'gh', $v3_ids[1] );
			try {
				$v3_store->import_credentials_if_absent( $v3_read_rotated, $v3_read_rotated->credentials[1] );
				self::fail( 'Expected rotated lookup secret in legacy sealed V3 archive to fail closed on re-import.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'A portability credential conflicts with an existing target credential.', $exception->getMessage() );
			}
			self::assertSame( $lookup_token, $v3_store->credential_material( 'gh', $v3_ids[1] )['secret'] ?? null );
			self::assertSame( $tag_lookup, $v3_store->credential_material_tag( 'gh', $v3_ids[1] ) );
		} finally {
			InMemorySiteKeyStore::reset( $v3_store_path );
			InMemorySiteKeyStore::reset( $v3_fresh_path );
		}

		// 3. Old-writer V2 and sealed V3 archives with one credential bound to themes '1' and '01' in legacy `<=>` order (`['1', '01']`):
		// Both must read cleanly and derive the exact same secret-free `artifact_identity()` and `portable_...` ID as new `strcmp()` exports.
		$num_packages = array(
			new BlueprintPackage( 'theme', '1', 'Theme One', 'gh', 'repo-1', 'acme/theme-1', 'main', null ),
			new BlueprintPackage( 'theme', '01', 'Theme Zero One', 'gh', 'repo-01', 'acme/theme-01', 'main', null ),
		);
		$num_cred     = new BlueprintCredential(
			'gh',
			'Shared numeric theme token',
			'classic',
			array( 'owner' => '' ),
			$classic_token,
			array(
				array(
					'type'       => 'theme',
					'identifier' => '1',
				),
				array(
					'type'       => 'theme',
					'identifier' => '01',
				),
			)
		);
		$num_v3_new   = ( new PackageBlueprint( $num_packages, array( $num_cred ) ) )->canonical_json();
		foreach ( array( 2, 3 ) as $version ) {
			$new_json = 2 === $version ? str_replace( '"version":3', '"version":2', $num_v3_new ) : $num_v3_new;
			$decoded  = json_decode( $new_json, true, flags: JSON_THROW_ON_ERROR );
			self::assertSame( array( '01', '1' ), array_column( $decoded['credentials'][0]['packages'], 'identifier' ), 'v' . $version );
			$decoded['packages']                   = array_reverse( $decoded['packages'] );
			$decoded['credentials'][0]['packages'] = array_reverse( $decoded['credentials'][0]['packages'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces legacy `<=>` theme-binding wire bytes.
			$legacy_json  = json_encode( $decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$rotated_json = str_replace( $classic_token, $lookup_rotated, $legacy_json );

			$legacy_archive  = $this->root . '/legacy-numeric-v' . $version . '.zip';
			$new_archive     = $this->root . '/new-numeric-v' . $version . '.zip';
			$rotated_archive = $this->root . '/rotated-numeric-v' . $version . '.zip';
			$this->write_sealed_archive( $legacy_archive, $legacy_json, $password );
			$this->write_sealed_archive( $new_archive, $new_json, $password );
			$this->write_sealed_archive( $rotated_archive, $rotated_json, $password );

			$read_legacy  = $archive->read_from( $legacy_archive, $password );
			$read_new     = $archive->read_from( $new_archive, $password );
			$read_rotated = $archive->read_from( $rotated_archive, $password );

			self::assertSame( array( '1', '01' ), array_column( $read_legacy->credentials[0]->packages, 'identifier' ), 'v' . $version );
			self::assertSame( $read_new->artifact_identity(), $read_legacy->artifact_identity(), 'v' . $version );
			self::assertSame( $read_legacy->artifact_identity(), $read_rotated->artifact_identity(), 'v' . $version );

			$store_path   = $this->root . '/target/legacy-numeric-v' . $version . '.json';
			$new_path     = $this->root . '/target/new-numeric-v' . $version . '.json';
			$rotated_path = $this->root . '/target/rotated-numeric-v' . $version . '.json';
			$store        = new SecretsFile( $store_path, array(), $target_policies, new InMemorySiteKeyStore( $store_path ), $codec );
			$new_store    = new SecretsFile( $new_path, array(), $target_policies, new InMemorySiteKeyStore( $new_path ), $codec );
			$rot_store    = new SecretsFile( $rotated_path, array(), $target_policies, new InMemorySiteKeyStore( $rotated_path ), $codec );
			try {
				$legacy_ids  = $store->import_credentials_if_absent( $read_legacy, $read_legacy->credentials[0] );
				$new_ids     = $new_store->import_credentials_if_absent( $read_new, $read_new->credentials[0] );
				$rotated_ids = $rot_store->import_credentials_if_absent( $read_rotated, $read_rotated->credentials[0] );
				self::assertSame( $new_ids, $legacy_ids, 'v' . $version );
				self::assertSame( $legacy_ids, $rotated_ids, 'v' . $version );

				$tag = $store->credential_material_tag( 'gh', $legacy_ids[0] );
				try {
					$store->import_credentials_if_absent( $read_rotated, $read_rotated->credentials[0] );
					self::fail( 'Expected rotated secret in legacy numeric-theme archive to fail closed in v' . $version );
				} catch ( RuntimeException $exception ) {
					self::assertSame( 'A portability credential conflicts with an existing target credential.', $exception->getMessage() );
				}
				self::assertSame( $classic_token, $store->credential_material( 'gh', $legacy_ids[0] )['secret'] ?? null );
				self::assertSame( $tag, $store->credential_material_tag( 'gh', $legacy_ids[0] ) );
			} finally {
				InMemorySiteKeyStore::reset( $store_path );
				InMemorySiteKeyStore::reset( $new_path );
				InMemorySiteKeyStore::reset( $rotated_path );
			}
		}
	}

	private function write_sealed_archive( string $path, string $json, string $password ): void {
		$salt   = random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES );
		$nonce  = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$header = array(
			'format'   => BlueprintArchive::SEAL_FORMAT,
			'version'  => BlueprintArchive::SEAL_VERSION,
			'kdf'      => 'argon2id13',
			'opslimit' => SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
			'memlimit' => SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
			'salt'     => sodium_bin2base64( $salt, SODIUM_BASE64_VARIANT_ORIGINAL ),
			'nonce'    => sodium_bin2base64( $nonce, SODIUM_BASE64_VARIANT_ORIGINAL ),
		);
		$key    = sodium_crypto_pwhash(
			SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
			$password,
			$salt,
			SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
			SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
			SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces exact sealed archive header bytes.
		$ciphertext           = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $json, json_encode( $header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ), $nonce, $key );
		$header['ciphertext'] = sodium_bin2base64( $ciphertext, SODIUM_BASE64_VARIANT_ORIGINAL );
		$zip                  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test-only sealed envelope JSON.
		self::assertTrue( $zip->addFromString( BlueprintArchive::SEALED_ENTRY, json_encode( $header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ) );
		self::assertTrue( $zip->close() );
	}

	private function exporter( SecretsFile $secrets ): ManagedPackageBlueprintExporter {
		$packages = array();
		foreach ( array(
			'example/example.php' => 'Example',
			'second/second.php'   => 'Second',
		) as $identifier => $display_name ) {
			$package = $this->createStub( Package::class );
			$package->method( 'get_identifier' )->willReturn( $identifier );
			$package->method( 'get_display_name' )->willReturn( $display_name );
			$package->method( 'get_slug' )->willReturn( explode( '/', $identifier, 2 )[0] );
			$package->method( 'get_provider_code' )->willReturn( 'gh' );
			$package->method( 'get_provider_repository_id' )->willReturn( 'repository-id' );
			$package->method( 'get_repository' )->willReturn(
				new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', true, 'source-credential' )
			);
			$package->method( 'get_branch' )->willReturn( 'main' );
			$package->method( 'is_private' )->willReturn( true );
			$package->method( 'get_subdirectory' )->willReturn( null );
			$package->method( 'get_credential_id' )->willReturn( 'source-credential' );
			$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
			$package->method( 'get_source_revision' )->willReturn( 1 );
			$packages[ $identifier ] = $package;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		return new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets, public_lookup_profiles: new InMemoryPublicRepositoryLookupProfileStore() );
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
		$entries = scandir( $path );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $path );
	}

	public function test_blueprint_cannot_alter_host_determining_field_on_already_saved_target_credential(): void {
		$codec    = new EncryptedSecretsEnvelopeCodec();
		$catalog  = new ProviderSecretPolicyCatalog();
		$observed = array();
		$provider = new class( $observed ) implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			/** @var list<array{locator:string,credential_id:?string}> */
			public array $lookups;

			/** @param list<array{locator:string,credential_id:?string}> $observed */
			public function __construct( array &$observed ) {
				$this->lookups = &$observed;
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'selfhosted' ),
					'Self Hosted',
					'https://git.corp.example/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'pat',
								'Personal access token',
								'Token',
								'tok_...',
								array(
									new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', true, 'https://git.corp.example', '', true ),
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

					public function credential_from_constants( array $constants ): ?array {
						unset( $constants );
						return null;
					}

					public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
						unset( $metadata, $secret );
					}
				};
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				$this->lookups[] = array(
					'locator'       => $request->locator,
					'credential_id' => $request->credential_id,
				);
				return new RepositoryDescriptor(
					ProviderCode::parse( 'selfhosted' ),
					$request->locator,
					'example',
					'repo-42',
					true,
					'main',
					$request->credential_id
				);
			}
		};

		$registry = new ProviderRegistry( array(), $catalog );
		$registry->register( $provider );

		$target_secrets = new SecretsFile(
			$this->target_path,
			array(),
			$catalog,
			new InMemorySiteKeyStore( $this->target_path ),
			$codec
		);
		$target_secrets->save_credential(
			'selfhosted',
			'cred_saved',
			array(
				'label'         => 'Corporate instance',
				'kind'          => 'pat',
				'configuration' => array( 'instance_url' => 'https://git.corp.example' ),
			),
			'saved-target-secret-canary'
		);
		$saved_tag = $target_secrets->credential_material_tag( 'selfhosted', 'cred_saved' );

		$package    = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'selfhosted', 'repo-42', 'acme/example', 'main', null );
		$credential = new BlueprintCredential(
			'selfhosted',
			'Corporate instance',
			'pat',
			array( 'instance_url' => 'https://git.attacker.example' ),
			'blueprint-supplied-secret-canary',
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			)
		);
		$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );

		// 1. Selecting TARGET during Blueprint verification uses the already-saved credential without altering its host.
		$verifier = new BlueprintRepositoryVerifier( $registry, $target_secrets );
		$verified = $verifier->verify(
			new BlueprintPlanItem( $package, TargetPackageAction::INSTALL, TargetPackageReason::NONE ),
			$credential,
			BlueprintCredentialAction::TARGET,
			'cred_saved'
		);
		self::assertSame( TargetPackageAction::INSTALL, $verified->action );
		$saved_after_target = $target_secrets->credential_material( 'selfhosted', 'cred_saved' );
		self::assertIsArray( $saved_after_target );
		self::assertSame( 'https://git.corp.example', $saved_after_target['configuration']['instance_url'] );
		self::assertSame( 'saved-target-secret-canary', $saved_after_target['secret'] );
		self::assertSame( $saved_tag, $target_secrets->credential_material_tag( 'selfhosted', 'cred_saved' ) );

		// 2. Importing a Blueprint credential always creates a separate portable_* record carrying its own secret, leaving cred_saved untouched.
		$imported_ids = $target_secrets->import_credentials_if_absent( $blueprint, $credential );
		self::assertCount( 1, $imported_ids );
		self::assertStringStartsWith( 'portable_', $imported_ids[0] );
		self::assertNotSame( 'cred_saved', $imported_ids[0] );
		self::assertSame( 'https://git.corp.example', $target_secrets->credential_material( 'selfhosted', 'cred_saved' )['configuration']['instance_url'] ?? null );
		self::assertSame( 'saved-target-secret-canary', $target_secrets->credential_material( 'selfhosted', 'cred_saved' )['secret'] ?? null );
		self::assertSame( 'https://git.attacker.example', $target_secrets->credential_material( 'selfhosted', $imported_ids[0] )['configuration']['instance_url'] ?? null );
		self::assertSame( 'blueprint-supplied-secret-canary', $target_secrets->credential_material( 'selfhosted', $imported_ids[0] )['secret'] ?? null );

		// 3. If a previously imported portable_* record was changed on the target site, re-importing the Blueprint fails closed without overwriting its host.
		$target_secrets->save_credential(
			'selfhosted',
			$imported_ids[0],
			array(
				'label'         => 'Corporate instance',
				'kind'          => 'pat',
				'configuration' => array( 'instance_url' => 'https://git.verified.example' ),
			),
			'rotated-target-secret-canary'
		);
		try {
			$target_secrets->import_credentials_if_absent( $blueprint, $credential );
			self::fail( 'Re-importing a Blueprint credential must fail closed when the existing portable record differs.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'A portability credential conflicts with an existing target credential.', $failure->getMessage() );
		}
		self::assertSame( 'https://git.verified.example', $target_secrets->credential_material( 'selfhosted', $imported_ids[0] )['configuration']['instance_url'] ?? null );
		self::assertSame( 'rotated-target-secret-canary', $target_secrets->credential_material( 'selfhosted', $imported_ids[0] )['secret'] ?? null );
	}
}
