<?php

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
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RuntimeException;
use ReflectionClass;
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
}
