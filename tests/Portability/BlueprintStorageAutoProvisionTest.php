<?php
/**
 * Focused tests for Blueprint credential-import storage readiness and first-write auto-provisioning (#1846).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\LocalSecretStoreUnavailable;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Support/InMemoryPublicRepositoryLookupProfileStore.php';

/**
 * Verifies read-only Blueprint preview, first-write storage auto-provisioning, and fail-closed boundaries.
 */
final class BlueprintStorageAutoProvisionTest extends TestCase {
	// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Keep fixture token split so secret scanners do not treat it as a live PAT.
	private const CLASSIC_TOKEN = 'ghp_' . 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';

	/** @var array<int, array{action: BlueprintCredentialAction, target_id: ?string}> */
	private const IMPORT_DECISIONS = array(
		0 => array(
			'action'    => BlueprintCredentialAction::IMPORT,
			'target_id' => null,
		),
	);

	private string $root;
	private string $candidate_path;
	private mixed $previous_file_mods = null;
	private mixed $previous_env_type  = null;
	private mixed $previous_home_url  = null;
	/** @var list<string> */
	private array $reset_key_store_paths = array();

	#[Before]
	protected function set_up(): void {
		$this->root                  = sys_get_temp_dir() . '/ran-booster-bp-autoprovision-' . bin2hex( random_bytes( 8 ) );
		$this->candidate_path        = $this->root . '/auto-leaf/secrets.json';
		$this->reset_key_store_paths = array( $this->candidate_path );
		$this->make_dir( $this->root );
		InMemorySiteKeyStore::reset( $this->candidate_path );

		$this->previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$this->previous_env_type  = $GLOBALS['ran_booster_test_environment_type'] ?? null;
		$this->previous_home_url  = $GLOBALS['ran_booster_test_home_url'] ?? null;

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
	}

	#[After]
	protected function tear_down(): void {
		if ( null === $this->previous_file_mods ) {
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		} else {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $this->previous_file_mods;
		}
		if ( null === $this->previous_env_type ) {
			unset( $GLOBALS['ran_booster_test_environment_type'] );
		} else {
			$GLOBALS['ran_booster_test_environment_type'] = $this->previous_env_type;
		}
		if ( null === $this->previous_home_url ) {
			unset( $GLOBALS['ran_booster_test_home_url'] );
		} else {
			$GLOBALS['ran_booster_test_home_url'] = $this->previous_home_url;
		}
		unset( $GLOBALS['ran_booster_activity_options'] );

		foreach ( $this->reset_key_store_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
		$this->remove_tree( $this->root );
	}

	public function test_fresh_site_review_is_read_only_and_allows_temporary_credential_verification(): void {
		$key_store   = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets     = $this->secrets_file( null, $key_store );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		// Even across multiple packages choosing IMPORT, review probes storage once and never provisions.
		$provisioner->expects( self::once() )
			->method( 'status' )
			->willReturn( SecretsStorageProvisioningResult::setup_available( $this->candidate_path ) );
		$provisioner->expects( self::never() )->method( 'provision' );

		list( $plugins, $themes ) = $this->uninstalled_repositories();
		$service                  = $this->service( $plugins, $themes, $this->credential_provider( $secrets ), $secrets, $provisioner );

		$plan = $service->review( $this->two_package_blueprint(), self::IMPORT_DECISIONS );

		self::assertCount( 2, $plan );
		self::assertSame( TargetPackageAction::INSTALL, $plan[0]->action );
		self::assertSame( TargetPackageReason::NONE, $plan[0]->reason );
		self::assertSame( TargetPackageAction::INSTALL, $plan[1]->action );
		self::assertSame( TargetPackageReason::NONE, $plan[1]->reason );
		self::assertNull( $secrets->path() );
		self::assertFileDoesNotExist( $this->candidate_path );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate_path ) );
		self::assertNull( $key_store->load( false ) );
	}

	#[DataProvider( 'non_provisionable_review_cases' )]
	public function test_review_blocks_import_when_storage_cannot_be_auto_provisioned(
		bool $file_mods_allowed,
		?SecretsStorageProvisioningResult $status_result,
		bool $status_throws
	): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;

		$secrets     = $this->secrets_file( null );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		if ( ! $file_mods_allowed ) {
			$provisioner->expects( self::never() )->method( 'status' );
		} elseif ( $status_throws ) {
			$provisioner->expects( self::once() )->method( 'status' )->willThrowException( new RuntimeException( 'Probe failure.' ) );
		} else {
			self::assertInstanceOf( SecretsStorageProvisioningResult::class, $status_result );
			$provisioner->expects( self::once() )->method( 'status' )->willReturn( $status_result );
		}
		$provisioner->expects( self::never() )->method( 'provision' );

		list( $plugins, $themes ) = $this->uninstalled_repositories();
		$provider                 = $this->credential_provider( $secrets );
		$service                  = $this->service( $plugins, $themes, $provider, $secrets, $provisioner );

		$plan = $service->review( $this->package_blueprint(), self::IMPORT_DECISIONS );

		self::assertCount( 1, $plan );
		self::assertSame( TargetPackageAction::BLOCKED, $plan[0]->action );
		self::assertSame( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, $plan[0]->reason );
		self::assertSame( array(), $provider->credential_ids );
	}

	/** @return iterable<string, array{bool, ?SecretsStorageProvisioningResult, bool}> */
	public static function non_provisionable_review_cases(): iterable {
		yield 'file mods disabled' => array( false, null, false );
		yield 'configured path invalid' => array( true, SecretsStorageProvisioningResult::manual_required( 'configured_path_invalid', 'Invalid path.' ), false );
		yield 'unwritable parent / location unavailable' => array( true, SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'No writable parent.' ), false );
		yield 'wp-config not writable' => array( true, SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'Config not writable.' ), false );
		yield 'storage needs attention' => array( true, SecretsStorageProvisioningResult::storage_needs_attention( '/tmp/existing/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_key_missing' ), false );
		yield 'unsupported platform' => array( true, SecretsStorageProvisioningResult::unsupported( 'local_posix_unavailable', 'Unsupported.' ), false );
		yield 'status check throws' => array( true, null, true );
	}

	public function test_fresh_site_install_apply_provisions_once_and_persists_credential(): void {
		$key_store   = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets     = $this->secrets_file( null, $key_store );
		$candidate   = $this->candidate_path;
		$provisioner = $this->auto_provisioning_mock( $candidate );

		$captured_credential_id = null;
		$installed_plugin       = null;
		$deployments            = $this->createMock( DeploymentCoordinator::class );
		$deployments->expects( self::once() )
			->method( 'execute_manual' )
			->willReturnCallback(
				function ( PackageOperation $operation ) use ( $secrets, $candidate, &$captured_credential_id, &$installed_plugin ): array {
					self::assertSame( $candidate, $secrets->path() );
					self::assertFileExists( $candidate );
					self::assertIsString( $operation->credential_id );
					self::assertNotSame( '', $operation->credential_id );
					self::assertTrue( $operation->is_private );
					self::assertSame( DeploymentPolicy::DISABLED, $operation->deployment_policy );

					$captured_credential_id = $operation->credential_id;
					$installed_plugin       = $this->installed_plugin_stub( $captured_credential_id );

					return array(
						'status'         => 'succeeded',
						'correlation_id' => str_repeat( 'a', 32 ),
						'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
					);
				}
			);

		list( $plugins, $themes ) = $this->uninstalled_repositories();
		$resolve_installed        = static function () use ( &$installed_plugin ): Plugin {
			self::assertInstanceOf( Plugin::class, $installed_plugin );
			return $installed_plugin;
		};
		$plugins->method( 'from_slug' )->willReturnCallback( $resolve_installed );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $resolve_installed );

		$service = $this->service( $plugins, $themes, $this->credential_provider( $secrets ), $secrets, $provisioner, deployments: $deployments );
		$result  = $service->apply( $this->package_blueprint(), 0, 'install', self::IMPORT_DECISIONS, null, false, true, null );

		self::assertSame( 'installed', $result['status'] );
		self::assertSame( 'transferred_available', $result['credential_state'] );
		self::assertSame( $candidate, $secrets->path() );
		self::assertFileExists( $candidate );
		self::assertIsString( $key_store->load( false ) );
		self::assertIsString( $captured_credential_id );
		$material = $secrets->credential_material( 'gh', $captured_credential_id );
		self::assertIsArray( $material );
		self::assertSame( self::CLASSIC_TOKEN, $material['secret'] );
	}

	public function test_apply_fails_closed_when_post_bind_storage_readiness_fails(): void {
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		$candidate = $this->candidate_path;
		$this->make_dir( dirname( $candidate ) );
		$key_store = new InMemorySiteKeyStore( $candidate );
		$secrets   = $this->secrets_file( null, $key_store );

		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $candidate ) );
		// Seed an orphaned key for the provisioned path so bind_provisioned_path() succeeds and post-bind assert_managed_storage_ready() fails closed.
		$provisioner->expects( self::once() )
			->method( 'provision' )
			->willReturnCallback(
				static function () use ( $candidate, $key_store ): SecretsStorageProvisioningResult {
					$key_store->load_or_create();
					return SecretsStorageProvisioningResult::pending_verification( $candidate );
				}
			);

		$deployments = $this->createMock( DeploymentCoordinator::class );
		$deployments->expects( self::never() )->method( 'execute_manual' );

		list( $plugins, $themes ) = $this->uninstalled_repositories();
		$service                  = $this->service( $plugins, $themes, $this->credential_provider( $secrets ), $secrets, $provisioner, activity: $activity, deployments: $deployments );

		$this->assert_local_secret_store_unavailable(
			fn () => $service->apply( $this->package_blueprint(), 0, 'install', self::IMPORT_DECISIONS, null, false, true, null )
		);
		self::assertSame( $candidate, $secrets->path() );
		$this->assert_failed_credential_store_activity( $connection );

		$lookup_secrets     = $this->secrets_file( null, $key_store );
		$lookup_provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$lookup_provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $candidate ) );
		$lookup_provisioner->expects( self::once() )
			->method( 'provision' )
			->willReturn( SecretsStorageProvisioningResult::pending_verification( $candidate ) );
		$lookups        = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps          = array();
		$lookup_service = $this->service(
			$plugins,
			$themes,
			$this->browser_provider( $lookup_secrets ),
			$lookup_secrets,
			$lookup_provisioner,
			lookups: $lookups,
			evidence: $this->recording_evidence( $lookups, $bumps )
		);

		$this->assert_local_secret_store_unavailable(
			fn () => $lookup_service->apply_public_lookup( $this->lookup_blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )
		);
		self::assertSame( $candidate, $lookup_secrets->path() );
		self::assertSame( array(), $lookups->profiles );
		self::assertSame( array(), $bumps );
	}

	public function test_fresh_site_package_and_lookup_apply_provision_once_and_persist_credentials(): void {
		$key_store   = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets     = $this->secrets_file( null, $key_store );
		$candidate   = $this->candidate_path;
		$provisioner = $this->auto_provisioning_mock( $candidate );

		list( $plugins, $themes ) = $this->managed_repositories();
		$lookups                  = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps                    = array();
		$service                  = $this->service( $plugins, $themes, $this->browser_provider( $secrets ), $secrets, $provisioner, lookups: $lookups, evidence: $this->recording_evidence( $lookups, $bumps ) );
		$blueprint                = $this->dual_use_blueprint();

		// 1. Preview remains strictly read-only.
		$review = $service->review( $blueprint, self::IMPORT_DECISIONS );
		self::assertSame( TargetPackageAction::MANAGED, $review[0]->action );
		self::assertNull( $secrets->path() );
		self::assertFileDoesNotExist( $candidate );

		// 2. First import write (package credential-only) auto-provisions and persists the encrypted credential.
		$package_result = $service->apply( $blueprint, 0, 'managed', self::IMPORT_DECISIONS, null, false, false, null );
		self::assertSame( 'credential_available', $package_result['status'] );
		self::assertSame( 'transferred_available', $package_result['credential_state'] );
		self::assertSame( $candidate, $secrets->path() );
		self::assertFileExists( $candidate );
		self::assertIsString( $key_store->load( false ) );

		// 3. Subsequent public-lookup import in the same request reuses the newly bound storage without reprovisioning.
		$lookup_result = $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' );
		self::assertSame( 'lookup_set', $lookup_result['status'] );
		$imported_id = $lookups->get( 'gh' );
		self::assertIsString( $imported_id );
		self::assertSame( array( 'gh=' . $imported_id ), $bumps );
		$material = $secrets->credential_material( 'gh', $imported_id );
		self::assertIsArray( $material );
		self::assertSame( self::CLASSIC_TOKEN, $material['secret'] );
	}

	public function test_fresh_site_public_lookup_apply_provisions_on_first_import_and_skips_when_stale_or_non_import(): void {
		$key_store   = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets     = $this->secrets_file( null, $key_store, array( 'RAN_BOOSTER_GH_TOKEN' => self::CLASSIC_TOKEN ) );
		$candidate   = $this->candidate_path;
		$provisioner = $this->auto_provisioning_mock( $candidate );

		$lookups = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps   = array();
		$service = $this->service(
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$this->browser_provider( $secrets ),
			$secrets,
			$provisioner,
			lookups: $lookups,
			evidence: $this->recording_evidence( $lookups, $bumps )
		);
		$bp      = $this->lookup_blueprint();

		// Stale expected_current_id refuses before provisioning.
		self::assertSame( 'changed', $service->apply_public_lookup( $bp, 0, BlueprintCredentialAction::IMPORT, null, 'stale-id' )['status'] );
		self::assertNull( $secrets->path() );

		// Selecting a constant target credential does not provision file storage.
		self::assertSame( 'lookup_set', $service->apply_public_lookup( $bp, 0, BlueprintCredentialAction::TARGET, SecretsFile::CONSTANT_PROFILE, '' )['status'] );
		self::assertNull( $secrets->path() );

		// Importing replaces the constant lookup after auto-provisioning storage once.
		$result = $service->apply_public_lookup( $bp, 0, BlueprintCredentialAction::IMPORT, null, SecretsFile::CONSTANT_PROFILE );
		self::assertSame( 'lookup_replaced', $result['status'] );
		self::assertSame( $candidate, $secrets->path() );
		self::assertFileExists( $candidate );
		$saved_id = $lookups->get( 'gh' );
		self::assertIsString( $saved_id );
		self::assertNotSame( SecretsFile::CONSTANT_PROFILE, $saved_id );
		self::assertSame( self::CLASSIC_TOKEN, $secrets->credential_material( 'gh', $saved_id )['secret'] ?? null );
	}

	public function test_package_apply_does_not_provision_when_verification_fails_or_branch_source_is_paused(): void {
		$secrets     = $this->secrets_file( null );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $this->candidate_path ) );
		$provisioner->expects( self::never() )->method( 'provision' );

		list( $plugins, $themes ) = $this->uninstalled_repositories();

		// 1. Verification fails because provider rejects token -> skipped without provisioning.
		$failing_service = $this->service( $plugins, $themes, $this->credential_provider( $secrets, 'ghp_' . str_repeat( 'z', 36 ) ), $secrets, $provisioner );
		$skipped         = $failing_service->apply( $this->package_blueprint(), 0, 'install', self::IMPORT_DECISIONS, null, false, true, null );
		self::assertSame( 'skipped', $skipped['status'] );
		self::assertNull( $secrets->path() );

		// 2. Branch source paused on a non-development site -> skipped without provisioning.
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.org';
		$paused_service                               = $this->service( $plugins, $themes, $this->credential_provider( $secrets ), $secrets, $provisioner );
		$paused                                       = $paused_service->apply( $this->package_blueprint(), 0, 'install', self::IMPORT_DECISIONS, null, false, true, null );
		self::assertSame( 'skipped', $paused['status'] );
		self::assertStringContainsString( 'paused', $paused['message'] );
		self::assertNull( $secrets->path() );
	}

	#[DataProvider( 'provisioning_failure_modes' )]
	public function test_apply_fails_closed_when_provisioning_fails_or_is_refused(
		bool $file_mods_allowed,
		SecretsStorageProvisioningResult $status_result,
		?SecretsStorageProvisioningResult $provision_result,
		bool $provision_throws
	): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;

		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		$secrets     = $this->secrets_file( null );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( $status_result );
		if ( ! $file_mods_allowed || ! $status_result->can_provision_automatically() ) {
			$provisioner->expects( self::never() )->method( 'provision' );
		} elseif ( $provision_throws ) {
			$provisioner->expects( self::exactly( 2 ) )->method( 'provision' )->willThrowException( new RuntimeException( 'Disk write failed.' ) );
		} else {
			self::assertInstanceOf( SecretsStorageProvisioningResult::class, $provision_result );
			$provisioner->expects( self::exactly( 2 ) )->method( 'provision' )->willReturn( $provision_result );
		}

		list( $plugins, $themes ) = $this->managed_repositories();
		$lookups                  = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps                    = array();
		$service                  = $this->service( $plugins, $themes, $this->browser_provider( $secrets ), $secrets, $provisioner, lookups: $lookups, evidence: $this->recording_evidence( $lookups, $bumps ), activity: $activity );
		$blueprint                = $this->dual_use_blueprint();

		$this->assert_local_secret_store_unavailable(
			static fn () => $service->apply( $blueprint, 0, 'managed', self::IMPORT_DECISIONS, null, false, false, null )
		);
		self::assertNull( $secrets->path() );
		$this->assert_failed_credential_store_activity( $connection );

		$this->assert_local_secret_store_unavailable(
			static fn () => $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' )
		);
		self::assertSame( array(), $lookups->profiles );
		self::assertSame( array(), $bumps );
		self::assertNull( $secrets->path() );
	}

	/** @return iterable<string, array{bool, SecretsStorageProvisioningResult, ?SecretsStorageProvisioningResult, bool}> */
	public static function provisioning_failure_modes(): iterable {
		$setup = SecretsStorageProvisioningResult::setup_available( '/tmp/auto/secrets.json' );

		yield 'file mods disabled' => array( false, $setup, null, false );
		yield 'storage needs attention refuses provisioning' => array(
			true,
			SecretsStorageProvisioningResult::storage_needs_attention( '/tmp/existing/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, 'storage_key_missing' ),
			null,
			false,
		);
		yield 'configured path invalid refuses provisioning' => array(
			true,
			SecretsStorageProvisioningResult::manual_required( 'configured_path_invalid', 'Invalid configured path.' ),
			null,
			false,
		);
		yield 'filesystem probe fails during provision' => array(
			true,
			$setup,
			SecretsStorageProvisioningResult::manual_required( 'filesystem_probe_failed', 'Probe failed.' ),
			false,
		);
		yield 'wp-config write fails during provision' => array(
			true,
			$setup,
			SecretsStorageProvisioningResult::manual_required( 'wp_config_write_failed', 'Write failed.' ),
			false,
		);
		yield 'provision throws exception' => array( true, $setup, null, true );
	}

	public function test_existing_broken_storage_never_auto_provisions_or_overwrites_orphaned_key(): void {
		$configured                    = $this->root . '/configured/secrets.json';
		$this->reset_key_store_paths[] = $configured;
		$this->make_dir( dirname( $configured ) );
		InMemorySiteKeyStore::reset( $configured );
		$key_store = new InMemorySiteKeyStore( $configured );
		// Simulate STORAGE_NEEDS_ATTENTION: database key exists while ciphertext file is missing.
		$orphaned_key = $key_store->load_or_create()['key'];
		$secrets      = $this->secrets_file( $configured, $key_store );

		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );

		list( $plugins, $themes ) = $this->managed_repositories();
		$lookups                  = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps                    = array();
		$service                  = $this->service( $plugins, $themes, $this->browser_provider( $secrets ), $secrets, $provisioner, lookups: $lookups, evidence: $this->recording_evidence( $lookups, $bumps ) );
		$blueprint                = $this->dual_use_blueprint();

		$review = $service->review( $blueprint, self::IMPORT_DECISIONS );
		self::assertSame( TargetPackageAction::BLOCKED, $review[0]->action );
		self::assertSame( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, $review[0]->reason );

		$this->assert_local_secret_store_unavailable(
			static fn () => $service->apply( $blueprint, 0, 'managed', self::IMPORT_DECISIONS, null, false, false, null )
		);
		$this->assert_local_secret_store_unavailable(
			static fn () => $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' )
		);
		self::assertSame( $orphaned_key, $key_store->load( false ) );
		self::assertFileDoesNotExist( $configured );
	}

	public function test_already_configured_healthy_storage_never_consults_provisioner(): void {
		$configured                    = $this->root . '/healthy/secrets.json';
		$this->reset_key_store_paths[] = $configured;
		$this->make_dir( dirname( $configured ) );
		InMemorySiteKeyStore::reset( $configured );
		$secrets = $this->secrets_file( $configured, new InMemorySiteKeyStore( $configured ) );

		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );

		list( $plugins, $themes ) = $this->managed_repositories();
		$lookups                  = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps                    = array();
		$service                  = $this->service( $plugins, $themes, $this->browser_provider( $secrets ), $secrets, $provisioner, lookups: $lookups, evidence: $this->recording_evidence( $lookups, $bumps ) );
		$blueprint                = $this->dual_use_blueprint();

		$review = $service->review( $blueprint, self::IMPORT_DECISIONS );
		self::assertSame( TargetPackageAction::MANAGED, $review[0]->action );
		self::assertSame( 'credential_available', $service->apply( $blueprint, 0, 'managed', self::IMPORT_DECISIONS, null, false, false, null )['status'] );
		self::assertSame( 'lookup_set', $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		self::assertFileExists( $configured );
	}

	/** @param array<string, string> $constants */
	private function secrets_file( ?string $path, ?InMemorySiteKeyStore $key_store = null, array $constants = array() ): SecretsFile {
		return new SecretsFile(
			$path,
			$constants,
			ShippedSecretPolicyCatalog::create(),
			$key_store ?? new InMemorySiteKeyStore( $path ?? $this->candidate_path ),
			new EncryptedSecretsEnvelopeCodec()
		);
	}

	private function auto_provisioning_mock( string $candidate ): SecretsStorageProvisioner {
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $candidate ) );
		$provisioner->expects( self::once() )
			->method( 'provision' )
			->willReturnCallback(
				function () use ( $candidate ): SecretsStorageProvisioningResult {
					$this->make_dir( dirname( $candidate ) );
					return SecretsStorageProvisioningResult::pending_verification( $candidate );
				}
			);

		return $provisioner;
	}

	/** @return array{PluginRepository&Stub, ThemeRepository&Stub} */
	private function uninstalled_repositories(): array {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( false );
		$themes->method( 'has_management_record' )->willReturn( false );

		return array( $plugins, $themes );
	}

	/** @return array{PluginRepository&Stub, ThemeRepository&Stub} */
	private function managed_repositories(): array {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( true );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->managed_package_stub() );

		return array( $plugins, $this->createStub( ThemeRepository::class ) );
	}

	private function credential_provider( SecretsFile $secrets, string $token = self::CLASSIC_TOKEN ): TemporaryCredentialProvider {
		return new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 404, 'repository-id', true, 'gh', 'GitHub', $token );
	}

	private function assert_local_secret_store_unavailable( \Closure $callback ): void {
		try {
			$callback();
		} catch ( LocalSecretStoreUnavailable ) {
			$this->addToAssertionCount( 1 );
			return;
		}

		self::fail( 'Expected LocalSecretStoreUnavailable to be thrown.' );
	}

	private function assert_failed_credential_store_activity( ActivityConnection $connection ): void {
		$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'failed', 'credential_store_unavailable' ), array( $completions[0]['args'][0], $completions[0]['args'][1] ) );
	}

	private function service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		RepositoryProvider $provider,
		SecretsFile $secrets,
		SecretsStorageProvisioner $provisioner,
		?InMemoryPublicRepositoryLookupProfileStore $lookups = null,
		?RepositoryBranchCheckEvidenceStore $evidence = null,
		?ActivityStore $activity = null,
		?DeploymentCoordinator $deployments = null
	): PortabilityApplicationService {
		$registry   = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$lock       = $this->createStub( WordPressUpdaterLock::class );
		$operations = new PackageOperationService(
			$plugins,
			$themes,
			$deployments ?? $this->createStub( DeploymentCoordinator::class ),
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock
		);

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			$operations,
			$secrets,
			providers: $registry,
			public_lookup_profiles: $lookups ?? new InMemoryPublicRepositoryLookupProfileStore(),
			branch_check_evidence: $evidence ?? new RepositoryBranchCheckEvidenceStore(),
			activity: $activity,
			secrets_storage: $provisioner
		);
	}

	/** @param list<string> $bumps */
	private function recording_evidence( InMemoryPublicRepositoryLookupProfileStore $lookups, array &$bumps ): RepositoryBranchCheckEvidenceStore {
		return new class(
			static function ( string $provider ) use ( $lookups, &$bumps ): void {
				$bumps[] = $provider . '=' . ( $lookups->profiles[ $provider ] ?? '' );
			}
		) extends RepositoryBranchCheckEvidenceStore {
			public function __construct( private \Closure $record ) {
				parent::__construct();
			}

			public function bump_provider_generation( string $provider ): void {
				( $this->record )( $provider );
			}
		};
	}

	private function browser_provider( SecretsFile $secrets ): RepositoryProvider {
		$delegate = $this->credential_provider( $secrets );

		return new class( $delegate ) implements RepositoryProvider, RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private TemporaryCredentialProvider $delegate ) {
			}

			public function get_metadata(): ProviderMetadata {
				return $this->delegate->get_metadata();
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return $this->delegate->resolve_repository( $request );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				return $this->delegate->prepare_archive( $request );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				return new RepositoryBrowseResult( array() );
			}
		};
	}

	private function configure_package_stub( Package&Stub $package, string $credential_id ): void {
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_identifier' )->willReturn( 'example/example.php' );
		$package->method( 'get_display_name' )->willReturn( 'Example' );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( 'repository-id' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', true, $credential_id )
		);
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_subdirectory' )->willReturn( null );
	}

	private function installed_plugin_stub( string $credential_id ): Plugin {
		$plugin = $this->createStub( Plugin::class );
		$this->configure_package_stub( $plugin, $credential_id );
		$plugin->method( 'get_credential_id' )->willReturn( $credential_id );
		$plugin->method( 'is_private' )->willReturn( true );
		$plugin->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::DISABLED );

		return $plugin;
	}

	private function managed_package_stub(): Package {
		$package = $this->createStub( Package::class );
		$this->configure_package_stub( $package, 'missing-source-profile' );

		return $package;
	}

	/** @param list<array{type: string, identifier: string}> $package_bindings */
	private function single_package_blueprint( string $label, array $package_bindings, bool $public_lookup = false, bool $round_trip = false ): PackageBlueprint {
		$blueprint = new PackageBlueprint(
			array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null ) ),
			array( new BlueprintCredential( 'gh', $label, 'classic', array(), self::CLASSIC_TOKEN, $package_bindings, $public_lookup ) )
		);

		return $round_trip ? PackageBlueprint::from_json( $blueprint->canonical_json() ) : $blueprint;
	}

	private function package_blueprint(): PackageBlueprint {
		return $this->single_package_blueprint(
			'Portable token',
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			)
		);
	}

	private function two_package_blueprint(): PackageBlueprint {
		return new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'example/example.php', 'Example Plugin', 'gh', 'repository-id', 'owner/repository', 'main', 'packages/example' ),
				new BlueprintPackage( 'theme', 'example', 'Example Theme', 'gh', 'repository-id', 'owner/repository', 'main', 'themes/example' ),
			),
			array(
				new BlueprintCredential(
					'gh',
					'Shared portable token',
					'classic',
					array(),
					self::CLASSIC_TOKEN,
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'example/example.php',
						),
						array(
							'type'       => 'theme',
							'identifier' => 'example',
						),
					)
				),
			)
		);
	}

	private function dual_use_blueprint(): PackageBlueprint {
		return $this->single_package_blueprint(
			'Dual-use token',
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			),
			true,
			true
		);
	}

	private function lookup_blueprint(): PackageBlueprint {
		return $this->single_package_blueprint( 'Lookup token', array(), true, true );
	}

	private function make_dir( string $directory ): void {
		if ( is_dir( $directory ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable test fixture directory.
		if ( ! mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) {
			throw new RuntimeException( 'Unable to create test fixture directory: ' . $directory );
		}
	}

	private function remove_tree( string $directory ): void {
		$files = array();
		$dirs  = array();
		if ( is_link( $directory ) ) {
			$files[] = $directory;
		} elseif ( is_dir( $directory ) ) {
			$entries = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $entries as $entry ) {
				if ( $entry->isLink() || ! $entry->isDir() ) {
					$files[] = $entry->getPathname();
				} else {
					$dirs[] = $entry->getPathname();
				}
			}
			$dirs[] = $directory;
		}

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup removes only its disposable files and symlinks.
			unlink( $file );
		}
		foreach ( $dirs as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup removes only its disposable directories.
			rmdir( $dir );
		}
	}
}
