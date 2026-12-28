<?php
/**
 * Integration tests for encrypted SecretsFile storage and Transporter Blueprint credential handling.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

// Native temporary files model two independent target sites.
// Standard base64 encoding is used only to prove that key material is absent from the envelope.

use ArrayObject;
use Error;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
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
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use ZipArchive;

final class EncryptedStoreBlueprintIntegrationTest extends TestCase {
	use AssertsExceptions;

	private const CLASSIC_SUFFIX   = 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';
	private const ARCHIVE_PASSWORD = 'correct-horse-battery-staple';
	private const CONFLICT_MESSAGE = 'A portability credential conflicts with an existing target credential.';

	/** @var array{salt: string, key: string}|null */
	private static ?array $sealed_archive_key = null;

	private EncryptedSecretsEnvelopeCodec $codec;
	private string $root;
	private string $source_path;
	private string $target_path;
	private string $archive_path;
	/** @var list<string> */
	private array $key_store_paths = array();

	#[Before]
	protected function set_up_fixture(): void {
		$this->codec           = new EncryptedSecretsEnvelopeCodec();
		$this->root            = sys_get_temp_dir() . '/ran-booster-two-site-' . bin2hex( random_bytes( 8 ) );
		$this->source_path     = $this->root . '/source/secrets.json';
		$this->target_path     = $this->root . '/target/secrets.json';
		$this->archive_path    = $this->root . '/blueprint.zip';
		$this->key_store_paths = array( $this->source_path, $this->target_path );
		foreach ( $this->key_store_paths as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
			self::assertTrue( mkdir( dirname( $path ), 0700, true ) );
			InMemorySiteKeyStore::reset( $path );
		}
	}

	#[After]
	protected function tear_down_fixture(): void {
		$this->remove_tree( $this->root );
		foreach ( $this->key_store_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
		$this->key_store_paths = array();
	}

	public function test_blueprint_v1_reencrypts_imported_credential_and_retains_it_after_alater_package_failure(): void {
		$classic_token  = self::fixture_token( self::CLASSIC_SUFFIX );
		$source_secrets = $this->gh_secrets( $this->source_path, $source_key_store );
		$target_secrets = $this->gh_secrets( $this->target_path, $target_key_store );
		self::save_gh_classic( $source_secrets, 'source-credential', $classic_token );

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
		$this->assert_storage_reset_state( $target_key_store );

		$target_secrets->assert_managed_storage_ready();
		$provider = new TemporaryCredentialProvider( $target_secrets->credentials_for( 'gh' ), 0, 'repository-id', false, 'gh', 'GitHub', $classic_token );
		$verifier = new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() ), $target_secrets );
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
		$managed_package->set_repository( new ManagedRepository( $first->provider, $first->repository, $first->provider_repository_id, $first->branch, true, 'missing-source-profile' ) );
		$managed_package->set_subdirectory( $first->subdirectory );

		$managed_files = new ArrayObject( array( $first->identifier => true ) );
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
		$operations  = new PackageOperationService( $plugins, $themes, $deployments, new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ), $lock );
		$application = new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), $verifier, $operations, $target_secrets );
		$decisions   = array(
			0 => array(
				'action'    => BlueprintCredentialAction::IMPORT,
				'target_id' => null,
			),
		);
		self::assertSame( TargetPackageAction::MANAGED, $application->review( $imported, $decisions )[0]->action );
		self::assertFileDoesNotExist( $this->target_path );

		$managed = $application->apply( $imported, 0, 'managed', $decisions, null, false, false, null );
		self::assertSame( 'credential_available', $managed['status'] );
		self::assertSame( 'transferred_available', $managed['credential_state'] );
		self::assertStringContainsString( 'managed package settings were not changed', $managed['message'] );
		self::assertFileExists( $this->target_path );
		$lost_target_key = $target_key_store->load( false );
		self::assertIsString( $lost_target_key );
		self::assertTrue( $target_key_store->delete_exact( $lost_target_key ) );

		$missing_key = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn () => $target_secrets->import_credentials_if_absent( $imported, $credential ),
			'Blueprint import must not overwrite ciphertext whose database key is missing.'
		);
		self::assertSame( 'storage_key_missing', $missing_key->reason() );
		self::assertTrue( $target_secrets->can_reset_orphaned_ciphertext_at( $this->target_path ) );
		$target_secrets->reset_orphaned_ciphertext_at( $this->target_path );
		$this->assert_storage_reset_state( $target_key_store );

		$recovered = $application->apply( $imported, 0, 'managed', $decisions, null, false, false, null );
		self::assertSame( 'credential_available', $recovered['status'] );
		self::assertFileExists( $this->target_path );
		self::assertNotNull( $target_key_store->load( false ) );

		$managed_files->exchangeArray( array() );
		foreach ( array( 0, 1, 0 ) as $package_index ) {
			$outcome = $application->apply( $imported, $package_index, 'install', $decisions, null, false, true, array( $package_index ) );
			self::assertSame( 'failed', $outcome['status'] );
			self::assertSame( 'transferred_available', $outcome['credential_state'] );
			self::assertStringContainsString( 'could not apply this package', $outcome['message'] );
		}

		$target_id = $target_secrets->import_credentials_if_absent( $imported, $credential )[0];
		self::assert_stored_secret( $target_secrets, $target_id, $classic_token );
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
		$envelope = self::read_bytes( $this->target_path );
		self::assertStringNotContainsString( $classic_token, $envelope );
		foreach ( array( $source_key, $target_key ) as $key ) {
			self::assertStringNotContainsString( self::b64( $key ), $envelope );
		}

		self::assert_throws( RuntimeException::class, fn () => $this->codec->decrypt( $envelope, $source_key ) );
	}

	public function test_reexport_with_rotated_secret_keeps_portable_id_and_refuses_silent_overwrite(): void {
		$classic_token  = self::fixture_token( self::CLASSIC_SUFFIX );
		$rotated_token  = self::fixture_token( 'ZYXWVUTSRQPONMLKJIHGFEDCBA9876543210abcd' );
		$source_secrets = $this->gh_secrets( $this->source_path );
		$target_secrets = $this->gh_secrets( $this->target_path );

		self::save_gh_classic( $source_secrets, 'source-credential', $classic_token );
		$exporter       = $this->exporter( $source_secrets );
		$first_imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-credential' ) ) ) );
		$target_id      = $target_secrets->import_credentials_if_absent( $first_imported, $first_imported->credentials[0] )[0];
		$tag            = $target_secrets->credential_material_tag( 'gh', $target_id );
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
		self::assert_import_conflict( $target_secrets, $rotated_imported, array( $rotated_imported->credentials[0] ), 'Expected a re-exported blueprint with a rotated secret to fail closed on import.' );
		self::assert_stored_secret( $target_secrets, $target_id, $classic_token, $tag );
		self::assertSame( array( $target_id ), array_keys( $target_secrets->credential_profiles( 'gh' ) ) );
	}

	/** @return iterable<string, array{int}> */
	public static function blueprint_versions(): iterable {
		yield 'v2' => array( 2 );
		yield 'v3' => array( 3 );
	}

	#[DataProvider( 'blueprint_versions' )]
	public function test_numeric_string_labels_and_themes_keep_secret_free_portable_ids_across_v2_and_v3_and_fail_closed_on_rotation( int $version ): void {
		$token_01     = self::fixture_token( 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz01AA' );
		$token_01_rot = self::fixture_token( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa01BB' );
		$token_1      = self::fixture_token( 'mmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmm11AA' );
		$token_1_rot  = self::fixture_token( 'yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy11BB' );
		$packages     = self::numeric_theme_packages( 'owner' );
		$build        = static fn ( string $secret_1, string $secret_01 ): PackageBlueprint => PackageBlueprint::from_json(
			self::with_blueprint_version(
				( new PackageBlueprint(
					$packages,
					array(
						self::gh_credential( '1', $secret_1, array( self::package_ref( 'theme', '1' ) ) ),
						self::gh_credential( '01', $secret_01, array( self::package_ref( 'theme', '01' ) ) ),
					)
				) )->canonical_json(),
				$version
			)
		);

		$read_base = $build( $token_1, $token_01 );
		$primary   = $this->target_gh_secrets( 'numeric-v' . $version );
		$ids       = $primary->import_credentials_if_absent( $read_base, ...$read_base->credentials );
		self::assertCount( 2, $ids );
		self::assertNotSame( $ids[0], $ids[1] );

		$tag_0 = $primary->credential_material_tag( 'gh', $ids[0] );
		$tag_1 = $primary->credential_material_tag( 'gh', $ids[1] );
		foreach ( array(
			'rot01' => array( 'rotated 01', $build( $token_1, $token_01_rot ) ),
			'rot1'  => array( 'rotated 1', $build( $token_1_rot, $token_01 ) ),
		) as $slug => [ $case, $rotated ] ) {
			self::assertSame( $read_base->artifact_identity(), $rotated->artifact_identity(), 'v' . $version );
			self::assertSame(
				$ids,
				$this->target_gh_secrets( 'numeric-v' . $version . '-' . $slug )->import_credentials_if_absent( $rotated, ...$rotated->credentials ),
				'Rotating ' . $case . ' secret must keep both portable IDs unchanged in v' . $version
			);
			self::assert_import_conflict( $primary, $rotated, $rotated->credentials, 'Expected conflict on ' . $case . ' in v' . $version );
			self::assert_stored_secret( $primary, $ids[0], $token_01, $tag_0 );
			self::assert_stored_secret( $primary, $ids[1], $token_1, $tag_1 );
		}
	}

	public function test_shared_label_credentials_for_distinct_packages_export_roundtrip_and_project_distinct_portable_ids(): void {
		$source_secrets  = $this->gh_secrets( $this->source_path );
		$target_secrets  = $this->gh_secrets( $this->target_path );
		$token_a         = self::fixture_token( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1111' );
		$token_b         = self::fixture_token( 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2222' );
		$token_a_rotated = self::fixture_token( 'cccccccccccccccccccccccccccccccccccc3333' );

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
		self::assert_stored_secret( $target_secrets, $ids[0], $token_a );
		self::assert_stored_secret( $target_secrets, $ids[1], $token_b );

		$tag_a = $target_secrets->credential_material_tag( 'gh', $ids[0] );
		$tag_b = $target_secrets->credential_material_tag( 'gh', $ids[1] );

		// Rotate only source-a's secret; both IDs stay unchanged and re-import fails closed without overwriting either credential.
		self::save_gh_classic( $source_secrets, 'source-a', $token_a_rotated, 'Agency GitHub token' );
		$rotated_imported = $this->roundtrip_archive( $exporter->export( array( 'gh' => array( 'source-a', 'source-b' ) ) ) );
		self::assertSame( $imported->artifact_identity(), $rotated_imported->artifact_identity() );
		self::assertSame( $ids, $this->target_gh_secrets( 'shared-label-fresh' )->import_credentials_if_absent( $rotated_imported, ...$rotated_imported->credentials ) );

		self::assert_import_conflict( $target_secrets, $rotated_imported, $rotated_imported->credentials, 'Expected rotated secret for shared-label credential to fail closed.' );
		self::assert_stored_secret( $target_secrets, $ids[0], $token_a, $tag_a );
		self::assert_stored_secret( $target_secrets, $ids[1], $token_b, $tag_b );
	}

	public function test_legacy_writer_v2_and_sealed_v3_archives_import_and_keep_secret_free_portable_ids(): void {
		$fine_token     = self::fixture_token( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1111', 'github_pat_' );
		$fine_rotated   = self::fixture_token( 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2222', 'github_pat_' );
		$classic_token  = self::fixture_token( 'cccccccccccccccccccccccccccccccccccc3333' );
		$lookup_token   = self::fixture_token( 'dddddddddddddddddddddddddddddddddddd4444' );
		$lookup_rotated = self::fixture_token( 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee5555' );

		$cases = array(
			// Legacy `<=>` sorts 'Alpha' (fine-grained, owner 'acme') before 'Zeta' (classic, owner ''); canonical `strcmp()` reverses them.
			array(
				'legacy-v2',
				2,
				new PackageBlueprint(
					array(
						new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Alpha', 'gh', 'repo-a', 'acme/alpha', 'main', null ),
						new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Zeta', 'gh', 'repo-z', 'acme/zeta', 'main', null ),
					),
					array(
						self::gh_credential( 'Alpha', $fine_token, array( self::package_ref( 'plugin', 'alpha/alpha.php' ) ), 'fine-grained', 'acme' ),
						self::gh_credential( 'Zeta', $classic_token, array( self::package_ref( 'plugin', 'zeta/zeta.php' ) ) ),
					)
				),
				array( 'Zeta', 'Alpha' ),
				0,
				$fine_token,
				$fine_rotated,
				array( false, false ),
			),
			// Legacy `<=>` places 6-key 'Package token' before 7-key 'Lookup token'; canonical `strcmp()` reverses them.
			array(
				'legacy-v3',
				3,
				new PackageBlueprint(
					array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-1', 'acme/example', 'main', null ) ),
					array(
						self::gh_credential( 'Lookup token', $lookup_token, array(), public_lookup: true ),
						self::gh_credential( 'Package token', $classic_token, array( self::package_ref( 'plugin', 'example/example.php' ) ) ),
					)
				),
				array( 'Lookup token', 'Package token' ),
				1,
				$lookup_token,
				$lookup_rotated,
				array( false, true ),
			),
		);

		foreach ( $cases as [ $slug, $version, $blueprint, $canonical_labels, $rotated_index, $secret, $rotated_secret, $expected_public_lookup ] ) {
			$legacy_json = self::rewrite_wire_json(
				self::with_blueprint_version( $blueprint->canonical_json(), $version ),
				static function ( array $decoded ) use ( $canonical_labels ): array {
					self::assertIsArray( $decoded['credentials'] ?? null );
					self::assertSame( $canonical_labels, array_column( $decoded['credentials'], 'label' ) );
					$decoded['credentials'] = array_reverse( $decoded['credentials'] );
					return $decoded;
				}
			);
			$read_legacy = $this->assert_sealed_legacy_rotation_fails_closed(
				$slug,
				$legacy_json,
				str_replace( $secret, $rotated_secret, $legacy_json ),
				$rotated_index,
				$secret,
				'Expected rotated secret in ' . $slug . ' archive to fail closed on re-import.'
			);
			self::assertSame( $expected_public_lookup, array_map( static fn ( BlueprintCredential $c ): bool => $c->public_lookup, $read_legacy->credentials ) );
		}
	}

	#[DataProvider( 'blueprint_versions' )]
	public function test_legacy_writer_numeric_theme_binding_archives_match_canonical_exports( int $version ): void {
		$classic_token  = self::fixture_token( 'cccccccccccccccccccccccccccccccccccc3333' );
		$lookup_rotated = self::fixture_token( 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee5555' );
		$blueprint      = new PackageBlueprint(
			self::numeric_theme_packages( 'acme' ),
			array( self::gh_credential( 'Shared numeric theme token', $classic_token, array( self::package_ref( 'theme', '1' ), self::package_ref( 'theme', '01' ) ) ) )
		);
		$new_json       = self::with_blueprint_version( $blueprint->canonical_json(), $version );
		$legacy_json    = self::rewrite_wire_json(
			$new_json,
			static function ( array $decoded ) use ( $version ): array {
				self::assertIsArray( $decoded['packages'] ?? null );
				self::assertIsArray( $decoded['credentials'] ?? null );
				self::assertIsArray( $decoded['credentials'][0] ?? null );
				self::assertIsArray( $decoded['credentials'][0]['packages'] ?? null );
				self::assertSame( array( '01', '1' ), array_column( $decoded['credentials'][0]['packages'], 'identifier' ), 'v' . $version );
				$decoded['packages']                   = array_reverse( $decoded['packages'] );
				$decoded['credentials'][0]['packages'] = array_reverse( $decoded['credentials'][0]['packages'] );
				return $decoded;
			}
		);

		$new_archive = $this->root . '/new-numeric-v' . $version . '.zip';
		$this->write_sealed_archive( $new_archive, $new_json );
		$read_new    = ( new BlueprintArchive() )->read_from( $new_archive, self::ARCHIVE_PASSWORD );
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
		self::assertSame( $this->target_gh_secrets( 'new-numeric-v' . $version )->import_credentials_if_absent( $read_new, $read_new->credentials[0] ), $legacy_ids, 'v' . $version );
	}

	public function test_blueprint_cannot_alter_host_determining_field_on_already_saved_target_credential(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$registry->register( $this->selfhosted_provider() );

		$target_secrets    = new SecretsFile( $this->target_path, array(), $catalog, new InMemorySiteKeyStore( $this->target_path ), $this->codec );
		$assert_selfhosted = static function ( string $id, string $instance_url, #[\SensitiveParameter] string $secret, ?string $expected_tag = null ) use ( $target_secrets ): void {
			$material = $target_secrets->credential_material( 'selfhosted', $id );
			self::assertIsArray( $material );
			self::assertSame( $instance_url, $material['configuration']['instance_url'] ?? null );
			self::assertSame( $secret, $material['secret'] );
			if ( null !== $expected_tag ) {
				self::assertSame( $expected_tag, $target_secrets->credential_material_tag( 'selfhosted', $id ) );
			}
		};
		$save_selfhosted   = static function ( string $id, string $instance_url, #[\SensitiveParameter] string $secret ) use ( $target_secrets ): void {
			$target_secrets->save_credential(
				'selfhosted',
				$id,
				array(
					'label'         => 'Corporate instance',
					'kind'          => 'pat',
					'configuration' => array( 'instance_url' => $instance_url ),
				),
				$secret
			);
		};

		$save_selfhosted( 'cred_saved', 'https://git.corp.example', 'saved-target-secret-canary' );
		$saved_tag  = $target_secrets->credential_material_tag( 'selfhosted', 'cred_saved' );
		$package    = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'selfhosted', 'repo-42', 'acme/example', 'main', null );
		$credential = new BlueprintCredential( 'selfhosted', 'Corporate instance', 'pat', array( 'instance_url' => 'https://git.attacker.example' ), 'blueprint-supplied-secret-canary', array( self::package_ref( 'plugin', 'example/example.php' ) ) );
		$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );

		// 1. Selecting TARGET during Blueprint verification uses the already-saved credential without altering its host.
		$verified = ( new BlueprintRepositoryVerifier( $registry, $target_secrets ) )->verify(
			new BlueprintPlanItem( $package, TargetPackageAction::INSTALL, TargetPackageReason::NONE ),
			$credential,
			BlueprintCredentialAction::TARGET,
			'cred_saved'
		);
		self::assertSame( TargetPackageAction::INSTALL, $verified->action );
		$assert_selfhosted( 'cred_saved', 'https://git.corp.example', 'saved-target-secret-canary', $saved_tag );

		// 2. Importing a Blueprint credential always creates a separate portable_* record carrying its own secret, leaving cred_saved untouched.
		$imported_ids = $target_secrets->import_credentials_if_absent( $blueprint, $credential );
		self::assertCount( 1, $imported_ids );
		self::assertStringStartsWith( 'portable_', $imported_ids[0] );
		self::assertNotSame( 'cred_saved', $imported_ids[0] );
		$assert_selfhosted( 'cred_saved', 'https://git.corp.example', 'saved-target-secret-canary' );
		$assert_selfhosted( $imported_ids[0], 'https://git.attacker.example', 'blueprint-supplied-secret-canary' );

		// 3. If a previously imported portable_* record was changed on the target site, re-importing the Blueprint fails closed without overwriting its host.
		$save_selfhosted( $imported_ids[0], 'https://git.verified.example', 'rotated-target-secret-canary' );
		self::assert_import_conflict( $target_secrets, $blueprint, array( $credential ), 'Re-importing a Blueprint credential must fail closed when the existing portable record differs.' );
		$assert_selfhosted( $imported_ids[0], 'https://git.verified.example', 'rotated-target-secret-canary' );
	}

	private function assert_storage_reset_state( InMemorySiteKeyStore $key_store ): void {
		self::assertNull( $key_store->load( false ) );
		self::assertFileDoesNotExist( $this->target_path );
		self::assertFileExists( $this->target_path . '.lock' );
	}

	/** @param list<BlueprintCredential> $credentials */
	private static function assert_import_conflict( SecretsFile $store, PackageBlueprint $blueprint, array $credentials, string $message ): void {
		$failure = self::assert_throws( RuntimeException::class, static fn () => $store->import_credentials_if_absent( $blueprint, ...$credentials ), $message );
		self::assertSame( self::CONFLICT_MESSAGE, $failure->getMessage() );
	}

	private static function assert_stored_secret( SecretsFile $store, string $id, #[\SensitiveParameter] string $expected_secret, ?string $expected_tag = null ): void {
		$material = $store->credential_material( 'gh', $id );
		self::assertIsArray( $material );
		self::assertSame( $expected_secret, $material['secret'] );
		if ( null !== $expected_tag ) {
			self::assertSame( $expected_tag, $store->credential_material_tag( 'gh', $id ) );
		}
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
		#[\SensitiveParameter] string $expected_secret,
		string $conflict_message,
		?array &$imported_ids = null
	): PackageBlueprint {
		$archive      = new BlueprintArchive();
		$legacy_path  = $this->root . '/' . $slug . '.zip';
		$rotated_path = $this->root . '/' . $slug . '-rotated.zip';
		$this->write_sealed_archive( $legacy_path, $legacy_json );
		$this->write_sealed_archive( $rotated_path, $rotated_json );

		$read_legacy  = $archive->read_from( $legacy_path, self::ARCHIVE_PASSWORD );
		$read_rotated = $archive->read_from( $rotated_path, self::ARCHIVE_PASSWORD );
		self::assertSame( $read_legacy->artifact_identity(), $read_rotated->artifact_identity() );

		$store        = $this->target_gh_secrets( $slug . '-store' );
		$imported_ids = $store->import_credentials_if_absent( $read_legacy, ...$read_legacy->credentials );
		$rotated_ids  = $this->target_gh_secrets( $slug . '-fresh' )->import_credentials_if_absent( $read_rotated, ...$read_rotated->credentials );
		self::assertSame( $imported_ids, $rotated_ids );

		$target_id = $imported_ids[ $rotated_index ];
		$tag       = $store->credential_material_tag( 'gh', $target_id );
		self::assert_import_conflict( $store, $read_rotated, array( $read_rotated->credentials[ $rotated_index ] ), $conflict_message );
		self::assert_stored_secret( $store, $target_id, $expected_secret, $tag );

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

	private function target_gh_secrets( string $name ): SecretsFile {
		return $this->gh_secrets( $this->root . '/target/' . $name . '.json' );
	}

	private static function save_gh_classic( SecretsFile $secrets, string $id, #[\SensitiveParameter] string $secret, string $label = 'Portable credential' ): void {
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

	/** @return list<BlueprintPackage> */
	private static function numeric_theme_packages( string $owner ): array {
		return array(
			new BlueprintPackage( 'theme', '1', 'Theme One', 'gh', 'repo-1', $owner . '/theme-1', 'main', null ),
			new BlueprintPackage( 'theme', '01', 'Theme Zero One', 'gh', 'repo-01', $owner . '/theme-01', 'main', null ),
		);
	}

	/** @param list<array{type:string,identifier:string}> $packages */
	private static function gh_credential( string $label, #[\SensitiveParameter] string $secret, array $packages, string $kind = 'classic', string $owner = '', bool $public_lookup = false ): BlueprintCredential {
		return new BlueprintCredential( 'gh', $label, $kind, array( 'owner' => $owner ), $secret, $packages, $public_lookup );
	}

	// Keep fixture token prefixes split from suffixes so credential scanners do not flag them as live PATs.
	private static function fixture_token( string $suffix, string $prefix = 'ghp_' ): string {
		return $prefix . $suffix;
	}

	private static function with_blueprint_version( string $canonical_json, int $version ): string {
		return 2 === $version ? str_replace( '"version":3', '"version":2', $canonical_json ) : $canonical_json;
	}

	/** @param callable(array<string, mixed>): array<string, mixed> $mutate */
	private static function rewrite_wire_json( string $canonical_json, callable $mutate ): string {
		$decoded = json_decode( $canonical_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );

		return self::encode_json( $mutate( $decoded ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/** @param array<string, mixed> $payload */
	private static function encode_json( array $payload, int $flags = JSON_UNESCAPED_SLASHES ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Produces exact wire/envelope JSON bytes for portability fixtures.
		return json_encode( $payload, JSON_THROW_ON_ERROR | $flags );
	}

	private static function read_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for envelope assertions without WordPress filesystem indirection.
		return (string) file_get_contents( $path );
	}

	private static function b64( string $bytes ): string {
		return sodium_bin2base64( $bytes, SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	private function roundtrip_archive( PackageBlueprint $blueprint ): PackageBlueprint {
		$archive = new BlueprintArchive();
		$archive->write_to( $this->archive_path, $blueprint, self::ARCHIVE_PASSWORD );

		return $archive->read_from( $this->archive_path, self::ARCHIVE_PASSWORD );
	}

	private function write_sealed_archive( string $path, #[\SensitiveParameter] string $json ): void {
		// Reuse one interactive Argon2id key derivation across fixture writes while still generating a fresh AEAD nonce per archive.
		if ( null === self::$sealed_archive_key ) {
			$salt                     = random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES );
			self::$sealed_archive_key = array(
				'salt' => $salt,
				'key'  => sodium_crypto_pwhash( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::ARCHIVE_PASSWORD, $salt, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13 ),
			);
		}
		$nonce                = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$header               = array(
			'format'   => BlueprintArchive::SEAL_FORMAT,
			'version'  => BlueprintArchive::SEAL_VERSION,
			'kdf'      => 'argon2id13',
			'opslimit' => SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
			'memlimit' => SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
			'salt'     => self::b64( self::$sealed_archive_key['salt'] ),
			'nonce'    => self::b64( $nonce ),
		);
		$ciphertext           = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $json, self::encode_json( $header ), $nonce, self::$sealed_archive_key['key'] );
		$header['ciphertext'] = self::b64( $ciphertext );
		$zip                  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( BlueprintArchive::SEALED_ENTRY, self::encode_json( $header ) ) );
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
		return new class() implements RepositoryProvider, ProviderCredentialPolicySupplier, ProviderCredentialPolicy {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				$field = new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', true, 'https://git.corp.example', '', true );
				$kind  = new CredentialKindMetadata( 'pat', 'Personal access token', 'Token', 'tok_...', array( $field ) );
				return new ProviderMetadata( ProviderCode::parse( 'selfhosted' ), 'Self Hosted', 'https://git.corp.example/', 'Owner', new ProviderAdminMetadata( array( $kind ), array() ) );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this;
			}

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

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor( ProviderCode::parse( 'selfhosted' ), $request->locator, 'example', 'repo-42', true, 'main', $request->credential_id );
			}
		};
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $path );
			}
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? array_diff( $entries, array( '.', '..' ) ) : array() as $entry ) {
			$this->remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $path );
	}
}
