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

use Error;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\Deployment\DeploymentCoordinator;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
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
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;
use ZipArchive;

final class EncryptedStoreBlueprintIntegrationTest extends TestCase {
	// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep the fixture token split so credential scanners do not treat it as a live PAT.
	private const CLASSIC_TOKEN    = 'ghp_' . 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';
	private const ARCHIVE_PASSWORD = 'correct-horse-battery-staple';
	private const CONFLICT_MESSAGE = 'A portability credential conflicts with an existing target credential.';

	private EncryptedSecretsEnvelopeCodec $codec;
	private string $root;
	private string $source_path;
	private string $target_path;
	private string $archive_path;
	/** @var list<string> */
	private array $key_store_paths = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->codec           = new EncryptedSecretsEnvelopeCodec();
		$this->root            = sys_get_temp_dir() . '/ran-booster-two-site-' . bin2hex( random_bytes( 8 ) );
		$this->source_path     = $this->root . '/source/secrets.json';
		$this->target_path     = $this->root . '/target/secrets.json';
		$this->archive_path    = $this->root . '/blueprint.zip';
		$this->key_store_paths = array( $this->source_path, $this->target_path );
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
		foreach ( $this->key_store_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
		$this->key_store_paths = array();
	}

	public function test_blueprint_v1_reencrypts_imported_credential_and_retains_it_after_alater_package_failure(): void {
		$source_secrets = $this->gh_secrets( $this->source_path, $source_key_store );
		$target_secrets = $this->gh_secrets( $this->target_path, $target_key_store );
		self::save_gh_classic( $source_secrets, 'source-credential', self::CLASSIC_TOKEN );

		$blueprint = $this->exporter( $source_secrets )->export( array( 'gh' => array( 'source-credential' ) ) );
		$imported  = $this->roundtrip_archive( $blueprint );
		self::assertSame( $blueprint->canonical_json(), $imported->canonical_json() );

		$credential   = $imported->credentials[0];
		$orphaned_key = $target_key_store->load_or_create()['key'];
		$missing_file = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn () => $target_secrets->import_credentials_if_absent( $imported, $credential ),
			'Blueprint import must not overwrite a key whose encrypted sidecar is missing.'
		);
		self::assertSame( 'storage_file_missing', $missing_file->reason() );
		self::assertSame( $orphaned_key, $target_key_store->load( false ) );
		self::assertTrue( $target_secrets->can_reset_orphaned_key_at( $this->target_path ) );
		$target_secrets->reset_orphaned_key_at( $this->target_path );
		self::assertNull( $target_key_store->load( false ) );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertFileExists( $this->target_path . '.lock' );

		$target_secrets->assert_managed_storage_ready();
		$provider = new TemporaryCredentialProvider( $target_secrets->credentials_for( 'gh' ), 0, 'repository-id', false, 'gh', 'GitHub', self::CLASSIC_TOKEN );
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$verifier = new BlueprintRepositoryVerifier( $registry, $target_secrets );
		$preview  = $verifier->verify(
			new BlueprintPlanItem( $imported->packages[0], TargetPackageAction::INSTALL, TargetPackageReason::NONE ),
			$credential,
			BlueprintCredentialAction::IMPORT
		);

		self::assertSame( TargetPackageAction::INSTALL, $preview->action );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertNull( $target_key_store->load() );

		$first           = $imported->packages[0];
		$managed_package = Plugin::from_wp_array( $first->identifier, array( 'Name' => $first->display_name ) );
		$managed_package->set_repository(
			new ManagedRepository( $first->provider, $first->repository, $first->provider_repository_id, $first->branch, true, 'missing-source-profile' )
		);
		$managed_package->set_subdirectory( $first->subdirectory );

		$managed_files = new \ArrayObject( array( $first->identifier => true ) );
		$plugins       = $this->createStub( PluginRepository::class );
		$themes        = $this->createStub( ThemeRepository::class );
		$is_managed    = static fn ( string $file ): bool => $managed_files->offsetExists( $file );
		$plugins->method( 'is_installed' )->willReturnCallback( $is_managed );
		$plugins->method( 'has_management_record' )->willReturnCallback( $is_managed );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $managed_package );

		$deployments = $this->createStub( DeploymentCoordinator::class );
		$deployments->method( 'execute_manual' )->willReturnOnConsecutiveCalls(
			self::throwException( new RuntimeException( 'Controlled deployment failure.' ) ),
			self::throwException( new RuntimeException( 'Controlled deployment failure.' ) ),
			self::throwException( new Error( 'Controlled deployment failure.' ) )
		);
		$lock        = new WordPressUpdaterLock();
		$operations  = new PackageOperationService(
			$plugins,
			$themes,
			$deployments,
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock
		);
		$application = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			$verifier,
			$operations,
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

		$managed = $application->apply( $imported, 0, 'managed', $decisions, null, false, false, null );
		self::assertSame( 'credential_available', $managed['status'] );
		self::assertSame( 'transferred_available', $managed['credential_state'] );
		self::assertStringContainsString( 'managed package settings were not changed', $managed['message'] );
		self::assertFileExists( $this->target_path );
		self::assertIsString( $target_key_store->load( false ) );

		$lost_target_key = $target_key_store->load( false );
		self::assertNotNull( $lost_target_key );
		self::assertTrue( $target_key_store->delete_exact( $lost_target_key ) );
		$missing_key = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn () => $target_secrets->import_credentials_if_absent( $imported, $credential ),
			'Blueprint import must not overwrite ciphertext whose database key is missing.'
		);
		self::assertSame( 'storage_key_missing', $missing_key->reason() );
		self::assertTrue( $target_secrets->can_reset_orphaned_ciphertext_at( $this->target_path ) );
		$target_secrets->reset_orphaned_ciphertext_at( $this->target_path );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertFileExists( $this->target_path . '.lock' );
		self::assertNull( $target_key_store->load( false ) );

		$recovered = $application->apply( $imported, 0, 'managed', $decisions, null, false, false, null );
		self::assertSame( 'credential_available', $recovered['status'] );
		self::assertFileExists( $this->target_path );
		self::assertNotNull( $target_key_store->load( false ) );

		$managed_files->exchangeArray( array() );
		$result = $application->apply( $imported, 0, 'install', $decisions, null, false, true, array( 0 ) );
		$second = $application->apply( $imported, 1, 'install', $decisions, null, false, true, array( 1 ) );
		$retry  = $application->apply( $imported, 0, 'install', $decisions, null, false, true, array( 0 ) );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'transferred_available', $result['credential_state'] );
		self::assertStringContainsString( 'could not apply this package', $result['message'] );
		self::assertSame( 'failed', $second['status'] );
		self::assertSame( 'transferred_available', $second['credential_state'] );
		self::assertSame( 'failed', $retry['status'] );
		self::assertSame( 'transferred_available', $retry['credential_state'] );
		self::assertStringContainsString( 'could not apply this package', $retry['message'] );

		$target_id = $target_secrets->import_credentials_if_absent( $imported, $credential )[0];
		$material  = $target_secrets->credential_material( 'gh', $target_id );
		self::assertNotNull( $material );
		self::assertSame( self::CLASSIC_TOKEN, $material['secret'] );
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
		$this->codec->decrypt( $envelope, $source_key );
	}

	public function test_reexport_with_rotated_secret_keeps_portable_id_and_refuses_silent_overwrite(): void {
		$source_secrets = $this->gh_secrets( $this->source_path );
		$target_secrets = $this->gh_secrets( $this->target_path );
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep the fixture token split so credential scanners do not treat it as a live PAT.
		$rotated_token = 'ghp_' . 'ZYXWVUTSRQPONMLKJIHGFEDCBA9876543210abcd';

		self::save_gh_classic( $source_secrets, 'source-credential', self::CLASSIC_TOKEN );
		$exporter       = $this->exporter( $source_secrets );
		$first_imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-credential' ) ) ) );

		$target_id = $target_secrets->import_credentials_if_absent( $first_imported, $first_imported->credentials[0] )[0];
		$tag       = $target_secrets->credential_material_tag( 'gh', $target_id );
		self::assertMatchesRegularExpression( '/\Aportable_[0-9a-f]{55}\z/', $target_id );

		// Re-exporting the exact same credential re-imports idempotently under the same portable ID.
		$repeat_imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-credential' ) ) ) );
		self::assertSame( $first_imported->artifact_identity(), $repeat_imported->artifact_identity() );
		self::assertSame( $target_id, $target_secrets->import_credentials_if_absent( $repeat_imported, $repeat_imported->credentials[0] )[0] );
		self::assertSame( $tag, $target_secrets->credential_material_tag( 'gh', $target_id ) );

		// Rotating only the source secret keeps the exact artifact identity and refuses silent overwrite on the target.
		self::save_gh_classic( $source_secrets, 'source-credential', $rotated_token );
		$rotated_imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-credential' ) ) ) );

		self::assertSame( $first_imported->artifact_identity(), $rotated_imported->artifact_identity() );
		self::assert_import_conflict(
			$target_secrets,
			$rotated_imported,
			array( $rotated_imported->credentials[0] ),
			'Expected a re-exported blueprint with a rotated secret to fail closed on import.'
		);

		$material = $target_secrets->credential_material( 'gh', $target_id );
		self::assertNotNull( $material );
		self::assertSame( self::CLASSIC_TOKEN, $material['secret'] );
		self::assertSame( $tag, $target_secrets->credential_material_tag( 'gh', $target_id ) );
		self::assertSame( array( $target_id ), array_keys( $target_secrets->credential_profiles( 'gh' ) ) );
	}

	/** @return iterable<string, array{int}> */
	public static function blueprint_versions(): iterable {
		yield 'v2' => array( 2 );
		yield 'v3' => array( 3 );
	}

	#[DataProvider( 'blueprint_versions' )]
	public function test_numeric_string_labels_and_themes_keep_secret_free_portable_ids_across_v2_and_v3_and_fail_closed_on_rotation( int $version ): void {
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
		$build    = static fn ( string $secret_1, string $secret_01 ): PackageBlueprint => new PackageBlueprint(
			$packages,
			array(
				self::gh_credential( '1', $secret_1, array( self::package_ref( 'theme', '1' ) ) ),
				self::gh_credential( '01', $secret_01, array( self::package_ref( 'theme', '01' ) ) ),
			)
		);
		$encode   = static fn ( PackageBlueprint $blueprint ): string => 2 === $version
			? str_replace( '"version":3', '"version":2', $blueprint->canonical_json() )
			: $blueprint->canonical_json();

		$read_base   = PackageBlueprint::from_json( $encode( $build( $token_1, $token_01 ) ) );
		$read_rot_01 = PackageBlueprint::from_json( $encode( $build( $token_1, $token_01_rot ) ) );
		$read_rot_1  = PackageBlueprint::from_json( $encode( $build( $token_1_rot, $token_01 ) ) );

		self::assertSame( $read_base->artifact_identity(), $read_rot_01->artifact_identity(), 'v' . $version );
		self::assertSame( $read_base->artifact_identity(), $read_rot_1->artifact_identity(), 'v' . $version );

		$primary  = $this->gh_secrets( $this->root . '/target/numeric-v' . $version . '.json' );
		$store_01 = $this->gh_secrets( $this->root . '/target/numeric-v' . $version . '-rot01.json' );
		$store_1  = $this->gh_secrets( $this->root . '/target/numeric-v' . $version . '-rot1.json' );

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
			self::assert_import_conflict( $primary, $rotated, $rotated->credentials, 'Expected conflict on ' . $case . ' in v' . $version );
			self::assertSame( $token_01, $primary->credential_material( 'gh', $ids[0] )['secret'] ?? null );
			self::assertSame( $token_1, $primary->credential_material( 'gh', $ids[1] )['secret'] ?? null );
			self::assertSame( $tag_0, $primary->credential_material_tag( 'gh', $ids[0] ) );
			self::assertSame( $tag_1, $primary->credential_material_tag( 'gh', $ids[1] ) );
		}
	}

	public function test_shared_label_credentials_for_distinct_packages_export_roundtrip_and_project_distinct_portable_ids(): void {
		$source_secrets = $this->gh_secrets( $this->source_path );
		$target_secrets = $this->gh_secrets( $this->target_path );

		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_a = 'ghp_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1111';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_b = 'ghp_' . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2222';
		// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture tokens split so credential scanners do not treat them as live PATs.
		$token_a_rotated = 'ghp_' . 'cccccccccccccccccccccccccccccccccccc3333';

		self::save_gh_classic( $source_secrets, 'source-a', $token_a, 'Agency GitHub token' );
		self::save_gh_classic( $source_secrets, 'source-b', $token_b, 'Agency GitHub token' );

		$exporter = $this->exporter(
			$source_secrets,
			array(
				'first/first.php'   => array( 'First', 'owner/source-a', 'repo-source-a', 'source-a' ),
				'second/second.php' => array( 'Second', 'owner/source-b', 'repo-source-b', 'source-b' ),
			)
		);
		$imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-a', 'source-b' ) ) ) );

		self::assertCount( 2, $imported->credentials );
		$ids = $target_secrets->import_credentials_if_absent( $imported, ...$imported->credentials );
		self::assertCount( 2, $ids );
		self::assertNotSame( $ids[0], $ids[1] );
		self::assertSame( $token_a, $target_secrets->credential_material( 'gh', $ids[0] )['secret'] ?? null );
		self::assertSame( $token_b, $target_secrets->credential_material( 'gh', $ids[1] )['secret'] ?? null );

		$tag_a = $target_secrets->credential_material_tag( 'gh', $ids[0] );
		$tag_b = $target_secrets->credential_material_tag( 'gh', $ids[1] );

		// Rotate only source-a's secret; both IDs stay unchanged and re-import fails closed without overwriting either credential.
		self::save_gh_classic( $source_secrets, 'source-a', $token_a_rotated, 'Agency GitHub token' );
		$rotated_imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-a', 'source-b' ) ) ) );

		self::assertSame( $imported->artifact_identity(), $rotated_imported->artifact_identity() );
		$fresh = $this->gh_secrets( $this->root . '/target/shared-label-fresh.json' );
		self::assertSame( $ids, $fresh->import_credentials_if_absent( $rotated_imported, ...$rotated_imported->credentials ) );

		self::assert_import_conflict(
			$target_secrets,
			$rotated_imported,
			$rotated_imported->credentials,
			'Expected rotated secret for shared-label credential to fail closed.'
		);
		self::assertSame( $token_a, $target_secrets->credential_material( 'gh', $ids[0] )['secret'] ?? null );
		self::assertSame( $token_b, $target_secrets->credential_material( 'gh', $ids[1] )['secret'] ?? null );
		self::assertSame( $tag_a, $target_secrets->credential_material_tag( 'gh', $ids[0] ) );
		self::assertSame( $tag_b, $target_secrets->credential_material_tag( 'gh', $ids[1] ) );
	}

	public function test_legacy_writer_v2_and_sealed_v3_archives_import_and_keep_secret_free_portable_ids(): void {
		$archive = new BlueprintArchive();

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
		$v2_new_json = str_replace(
			'"version":3',
			'"version":2',
			( new PackageBlueprint(
				$v2_packages,
				array(
					self::gh_credential( 'Alpha', $fine_token, array( self::package_ref( 'plugin', 'alpha/alpha.php' ) ), 'fine-grained', 'acme' ),
					self::gh_credential( 'Zeta', $classic_token, array( self::package_ref( 'plugin', 'zeta/zeta.php' ) ) ),
				)
			) )->canonical_json()
		);
		$v2_decoded  = json_decode( $v2_new_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( array( 'Zeta', 'Alpha' ), array_column( $v2_decoded['credentials'], 'label' ) );
		$v2_decoded['credentials'] = array_reverse( $v2_decoded['credentials'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces legacy writer V2 wire bytes.
		$v2_legacy_json = json_encode( $v2_decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$this->assert_sealed_legacy_rotation_fails_closed(
			'legacy-v2',
			$v2_legacy_json,
			str_replace( $fine_token, $fine_rotated, $v2_legacy_json ),
			0,
			$fine_token,
			'Expected rotated secret in legacy V2 archive to fail closed on re-import.'
		);

		// 2. Old-writer sealed V3 archive with one package credential and one public-lookup credential:
		// Legacy `<=>` places 6-key 'Package token' before 7-key 'Lookup token', whereas new canonical JSON `strcmp()` reverses them.
		$v3_package  = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-1', 'acme/example', 'main', null );
		$v3_new_json = ( new PackageBlueprint(
			array( $v3_package ),
			array(
				self::gh_credential( 'Lookup token', $lookup_token, array(), public_lookup: true ),
				self::gh_credential( 'Package token', $classic_token, array( self::package_ref( 'plugin', 'example/example.php' ) ) ),
			)
		) )->canonical_json();
		$v3_decoded  = json_decode( $v3_new_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( array( 'Lookup token', 'Package token' ), array_column( $v3_decoded['credentials'], 'label' ) );
		$v3_decoded['credentials'] = array_reverse( $v3_decoded['credentials'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces legacy writer V3 wire bytes.
		$v3_legacy_json = json_encode( $v3_decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$v3_read        = $this->assert_sealed_legacy_rotation_fails_closed(
			'legacy-v3',
			$v3_legacy_json,
			str_replace( $lookup_token, $lookup_rotated, $v3_legacy_json ),
			1,
			$lookup_token,
			'Expected rotated lookup secret in legacy sealed V3 archive to fail closed on re-import.'
		);
		self::assertSame( array( false, true ), array_map( static fn ( BlueprintCredential $credential ): bool => $credential->public_lookup, $v3_read->credentials ) );

		// 3. Old-writer V2 and sealed V3 archives with one credential bound to themes '1' and '01' in legacy `<=>` order (`['1', '01']`):
		// Both must read cleanly and derive the exact same secret-free `artifact_identity()` and `portable_...` ID as new `strcmp()` exports.
		$num_packages = array(
			new BlueprintPackage( 'theme', '1', 'Theme One', 'gh', 'repo-1', 'acme/theme-1', 'main', null ),
			new BlueprintPackage( 'theme', '01', 'Theme Zero One', 'gh', 'repo-01', 'acme/theme-01', 'main', null ),
		);
		$num_v3_new   = ( new PackageBlueprint(
			$num_packages,
			array(
				self::gh_credential(
					'Shared numeric theme token',
					$classic_token,
					array( self::package_ref( 'theme', '1' ), self::package_ref( 'theme', '01' ) )
				),
			)
		) )->canonical_json();
		foreach ( array( 2, 3 ) as $version ) {
			$new_json = 2 === $version ? str_replace( '"version":3', '"version":2', $num_v3_new ) : $num_v3_new;
			$decoded  = json_decode( $new_json, true, flags: JSON_THROW_ON_ERROR );
			self::assertSame( array( '01', '1' ), array_column( $decoded['credentials'][0]['packages'], 'identifier' ), 'v' . $version );
			$decoded['packages']                   = array_reverse( $decoded['packages'] );
			$decoded['credentials'][0]['packages'] = array_reverse( $decoded['credentials'][0]['packages'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reproduces legacy `<=>` theme-binding wire bytes.
			$legacy_json = json_encode( $decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$new_archive = $this->root . '/new-numeric-v' . $version . '.zip';
			$this->write_sealed_archive( $new_archive, $new_json, self::ARCHIVE_PASSWORD );
			$read_new = $archive->read_from( $new_archive, self::ARCHIVE_PASSWORD );

			$read_legacy = $this->assert_sealed_legacy_rotation_fails_closed(
				'legacy-numeric-v' . $version,
				$legacy_json,
				str_replace( $classic_token, $lookup_rotated, $legacy_json ),
				0,
				$classic_token,
				'Expected rotated secret in legacy numeric-theme archive to fail closed in v' . $version,
				$legacy_ids
			);
			self::assertSame( array( '1', '01' ), array_column( $read_legacy->credentials[0]->packages, 'identifier' ), 'v' . $version );
			self::assertSame( $read_new->artifact_identity(), $read_legacy->artifact_identity(), 'v' . $version );

			$new_store = $this->gh_secrets( $this->root . '/target/new-numeric-v' . $version . '.json' );
			self::assertSame( $new_store->import_credentials_if_absent( $read_new, $read_new->credentials[0] ), $legacy_ids, 'v' . $version );
		}
	}

	public function test_blueprint_cannot_alter_host_determining_field_on_already_saved_target_credential(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$provider = $this->selfhosted_provider();
		$registry = new ProviderRegistry( array(), $catalog );
		$registry->register( $provider );

		$target_secrets = new SecretsFile(
			$this->target_path,
			array(),
			$catalog,
			new InMemorySiteKeyStore( $this->target_path ),
			$this->codec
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
			array( self::package_ref( 'plugin', 'example/example.php' ) )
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
		self::assert_import_conflict(
			$target_secrets,
			$blueprint,
			array( $credential ),
			'Re-importing a Blueprint credential must fail closed when the existing portable record differs.'
		);
		self::assertSame( 'https://git.verified.example', $target_secrets->credential_material( 'selfhosted', $imported_ids[0] )['configuration']['instance_url'] ?? null );
		self::assertSame( 'rotated-target-secret-canary', $target_secrets->credential_material( 'selfhosted', $imported_ids[0] )['secret'] ?? null );
	}

	/**
	 * @template TException of Throwable
	 * @param class-string<TException> $expected
	 * @param callable(): mixed        $action
	 * @return TException
	 */
	private static function assert_throws( string $expected, callable $action, string $message ): Throwable {
		$caught = null;
		try {
			$action();
		} catch ( AssertionFailedError $failure ) {
			throw $failure;
		} catch ( Throwable $exception ) {
			$caught = $exception;
		}

		self::assertInstanceOf( $expected, $caught, $message );

		return $caught;
	}

	/** @param list<BlueprintCredential> $credentials */
	private static function assert_import_conflict( SecretsFile $store, PackageBlueprint $blueprint, array $credentials, string $message ): void {
		$failure = self::assert_throws(
			RuntimeException::class,
			static fn () => $store->import_credentials_if_absent( $blueprint, ...$credentials ),
			$message
		);
		self::assertSame( self::CONFLICT_MESSAGE, $failure->getMessage() );
	}

	/**
	 * @param list<string>|null $imported_ids
	 * @param-out list<string>  $imported_ids
	 */
	private function assert_sealed_legacy_rotation_fails_closed(
		string $slug,
		string $legacy_json,
		string $rotated_json,
		int $rotated_index,
		string $expected_secret,
		string $conflict_message,
		?array &$imported_ids = null
	): PackageBlueprint {
		$archive      = new BlueprintArchive();
		$legacy_path  = $this->root . '/' . $slug . '.zip';
		$rotated_path = $this->root . '/' . $slug . '-rotated.zip';
		$this->write_sealed_archive( $legacy_path, $legacy_json, self::ARCHIVE_PASSWORD );
		$this->write_sealed_archive( $rotated_path, $rotated_json, self::ARCHIVE_PASSWORD );

		$read_legacy  = $archive->read_from( $legacy_path, self::ARCHIVE_PASSWORD );
		$read_rotated = $archive->read_from( $rotated_path, self::ARCHIVE_PASSWORD );
		self::assertSame( $read_legacy->artifact_identity(), $read_rotated->artifact_identity() );

		$store        = $this->gh_secrets( $this->root . '/target/' . $slug . '-store.json' );
		$fresh        = $this->gh_secrets( $this->root . '/target/' . $slug . '-fresh.json' );
		$imported_ids = $store->import_credentials_if_absent( $read_legacy, ...$read_legacy->credentials );
		$rotated_ids  = $fresh->import_credentials_if_absent( $read_rotated, ...$read_rotated->credentials );
		self::assertSame( $imported_ids, $rotated_ids );

		$target_id = $imported_ids[ $rotated_index ];
		$tag       = $store->credential_material_tag( 'gh', $target_id );
		self::assert_import_conflict( $store, $read_rotated, array( $read_rotated->credentials[ $rotated_index ] ), $conflict_message );
		self::assertSame( $expected_secret, $store->credential_material( 'gh', $target_id )['secret'] ?? null );
		self::assertSame( $tag, $store->credential_material_tag( 'gh', $target_id ) );

		return $read_legacy;
	}

	/** @param-out InMemorySiteKeyStore $key_store */
	private function gh_secrets( string $path, ?InMemorySiteKeyStore &$key_store = null ): SecretsFile {
		$this->key_store_paths[] = $path;
		$policies                = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'gh' ), new GitHubCredentialPolicy(), null );
		$key_store = new InMemorySiteKeyStore( $path );

		return new SecretsFile( $path, array(), $policies, $key_store, $this->codec );
	}

	private static function save_gh_classic( SecretsFile $secrets, string $id, string $secret, string $label = 'Portable credential' ): void {
		$secrets->save_credential(
			'gh',
			$id,
			array(
				'label'         => $label,
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$secret
		);
	}

	/** @return array{type:string,identifier:string} */
	private static function package_ref( string $type, string $identifier ): array {
		return array(
			'type'       => $type,
			'identifier' => $identifier,
		);
	}

	/** @param list<array{type:string,identifier:string}> $packages */
	private static function gh_credential(
		string $label,
		string $secret,
		array $packages,
		string $kind = 'classic',
		string $owner = '',
		bool $public_lookup = false
	): BlueprintCredential {
		return new BlueprintCredential( 'gh', $label, $kind, array( 'owner' => $owner ), $secret, $packages, $public_lookup );
	}

	private function roundtrip_archive( PackageBlueprint $blueprint ): PackageBlueprint {
		$archive = new BlueprintArchive();
		$archive->write_to( $this->archive_path, $blueprint, self::ARCHIVE_PASSWORD );

		return $archive->read_from( $this->archive_path, self::ARCHIVE_PASSWORD );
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

	/** @param array<string, array{string, string, string, string}>|null $specs */
	private function exporter( SecretsFile $secrets, ?array $specs = null ): ManagedPackageBlueprintExporter {
		$specs  ??= array(
			'example/example.php' => array( 'Example', 'owner/repository', 'repository-id', 'source-credential' ),
			'second/second.php'   => array( 'Second', 'owner/repository', 'repository-id', 'source-credential' ),
		);
		$packages = array();
		foreach ( $specs as $identifier => [ $display_name, $repository, $repository_id, $credential_id ] ) {
			$package = Plugin::from_wp_array( $identifier, array( 'Name' => $display_name ) );
			$package->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main', true, $credential_id ) );
			$packages[ $identifier ] = $package;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		return new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets, public_lookup_profiles: new InMemoryPublicRepositoryLookupProfileStore() );
	}

	private function selfhosted_provider(): RepositoryProvider {
		return new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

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
								array( new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', true, 'https://git.corp.example', '', true ) )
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
