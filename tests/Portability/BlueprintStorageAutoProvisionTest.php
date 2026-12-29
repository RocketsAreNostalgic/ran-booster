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
use RAN\PackageOperation;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\Plugin;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\LocalSecretStoreUnavailable;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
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
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;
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
	use AssertsExceptions;
	use TempDirectoryTrait;

	private string $root;
	private string $candidate_path;
	/** @var array{file_mods: mixed, env_type: mixed, home_url: mixed} */
	private array $previous_globals;
	/** @var list<string> */
	private array $reset_key_store_paths = array();

	#[Before]
	protected function set_up(): void {
		$this->root                  = $this->make_temp_dir( 'ran-booster-bp-autoprovision-' );
		$this->candidate_path        = $this->root . '/auto-leaf/secrets.json';
		$this->reset_key_store_paths = array( $this->candidate_path );
		InMemorySiteKeyStore::reset( $this->candidate_path );

		$this->previous_globals                                  = array(
			'file_mods' => $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null,
			'env_type'  => $GLOBALS['ran_booster_test_environment_type'] ?? null,
			'home_url'  => $GLOBALS['ran_booster_test_home_url'] ?? null,
		);
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
	}

	#[After]
	protected function tear_down(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $this->previous_globals['file_mods'];
		$GLOBALS['ran_booster_test_environment_type']            = $this->previous_globals['env_type'];
		$GLOBALS['ran_booster_test_home_url']                    = $this->previous_globals['home_url'];
		if ( null === $this->previous_globals['file_mods'] ) {
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		}
		if ( null === $this->previous_globals['env_type'] ) {
			unset( $GLOBALS['ran_booster_test_environment_type'] );
		}
		if ( null === $this->previous_globals['home_url'] ) {
			unset( $GLOBALS['ran_booster_test_home_url'] );
		}
		unset( $GLOBALS['ran_booster_activity_options'] );

		foreach ( $this->reset_key_store_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
	}

	public function test_fresh_site_review_is_read_only_and_allows_temporary_credential_verification(): void {
		$key_store   = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets     = $this->secrets_file( null, $key_store );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		// Even across multiple packages choosing IMPORT, review probes storage once and never provisions.
		$provisioner->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $this->candidate_path ) );
		$provisioner->expects( self::never() )->method( 'provision' );

		$plan = $this->uninstalled_service( $secrets, $provisioner )->review( $this->two_package_blueprint(), PortabilityTestFixtures::IMPORT_DECISIONS );

		self::assertCount( 2, $plan );
		foreach ( $plan as $item ) {
			self::assertSame( TargetPackageAction::INSTALL, $item->action );
			self::assertSame( TargetPackageReason::NONE, $item->reason );
		}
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

		$provider = $this->credential_provider( $secrets );
		$plan     = $this->uninstalled_service( $secrets, $provisioner, provider: $provider )
			->review( $this->package_blueprint(), PortabilityTestFixtures::IMPORT_DECISIONS );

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
		$key_store              = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets                = $this->secrets_file( null, $key_store );
		$candidate              = $this->candidate_path;
		$captured_credential_id = null;
		$installed_plugin       = null;
		$deployments            = $this->createMock( DeploymentCoordinator::class );
		$deployments->expects( self::once() )
			->method( 'execute_manual' )
			->willReturnCallback(
				static function ( PackageOperation $operation ) use ( $secrets, $candidate, &$captured_credential_id, &$installed_plugin ): array {
					self::assertSame( $candidate, $secrets->path() );
					self::assertFileExists( $candidate );
					self::assertIsString( $operation->credential_id );
					self::assertNotSame( '', $operation->credential_id );
					self::assertTrue( $operation->is_private );
					self::assertSame( DeploymentPolicy::DISABLED, $operation->deployment_policy );

					$captured_credential_id = $operation->credential_id;
					$installed_plugin       = PortabilityTestFixtures::managed_plugin( credential_id: $captured_credential_id );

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

		$result = self::apply_import(
			$this->service( $plugins, $themes, $this->credential_provider( $secrets ), $secrets, $this->auto_provisioning_mock( $candidate ), deployments: $deployments ),
			$this->package_blueprint(),
			'install'
		);

		self::assertSame( 'installed', $result['status'] );
		self::assertSame( 'transferred_available', $result['credential_state'] );
		self::assertSame( $candidate, $secrets->path() );
		self::assertFileExists( $candidate );
		self::assertIsString( $key_store->load( false ) );
		self::assertIsString( $captured_credential_id );
		self::assertSame( PortabilityTestFixtures::classic_token(), $secrets->credential_material( 'gh', $captured_credential_id )['secret'] ?? null );
	}

	public function test_apply_fails_closed_when_post_bind_storage_readiness_fails(): void {
		list( $connection, $activity ) = $this->activity_store();
		$candidate                     = $this->candidate_path;
		self::make_dir( dirname( $candidate ) );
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

		$service = $this->uninstalled_service( $secrets, $provisioner, activity: $activity, deployments: $deployments );
		self::assert_throws( LocalSecretStoreUnavailable::class, fn () => self::apply_import( $service, $this->package_blueprint(), 'install' ) );
		self::assertSame( $candidate, $secrets->path() );
		$this->assert_failed_credential_store_activity( $connection );

		$lookup_secrets     = $this->secrets_file( null, $key_store );
		$lookup_provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$lookup_provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $candidate ) );
		$lookup_provisioner->expects( self::once() )->method( 'provision' )->willReturn( SecretsStorageProvisioningResult::pending_verification( $candidate ) );
		list( $lookup_service, $lookups, $evidence ) = $this->managed_browser_service( $lookup_secrets, $lookup_provisioner );

		self::assert_throws( LocalSecretStoreUnavailable::class, fn () => $lookup_service->apply_public_lookup( $this->lookup_blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' ) );
		self::assertSame( $candidate, $lookup_secrets->path() );
		self::assertSame( array(), $lookups->profiles );
		self::assertSame( array(), $evidence->bumps );
	}

	public function test_fresh_site_package_and_lookup_apply_provision_once_and_persist_credentials(): void {
		$key_store                            = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets                              = $this->secrets_file( null, $key_store );
		$candidate                            = $this->candidate_path;
		list( $service, $lookups, $evidence ) = $this->managed_browser_service( $secrets, $this->auto_provisioning_mock( $candidate ) );
		$blueprint                            = $this->dual_use_blueprint();

		// 1. Preview remains strictly read-only.
		self::assertSame( TargetPackageAction::MANAGED, $service->review( $blueprint, PortabilityTestFixtures::IMPORT_DECISIONS )[0]->action );
		self::assertNull( $secrets->path() );
		self::assertFileDoesNotExist( $candidate );

		// 2. First import write (package credential-only) auto-provisions and persists the encrypted credential.
		$package_result = self::apply_import( $service, $blueprint );
		self::assertSame( 'credential_available', $package_result['status'] );
		self::assertSame( 'transferred_available', $package_result['credential_state'] );
		self::assertSame( $candidate, $secrets->path() );
		self::assertFileExists( $candidate );
		self::assertIsString( $key_store->load( false ) );

		// 3. Subsequent public-lookup import in the same request reuses the newly bound storage without reprovisioning.
		self::assertSame( 'lookup_set', $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		$imported_id = $lookups->get( 'gh' );
		self::assertIsString( $imported_id );
		self::assertSame( array( 'gh=' . $imported_id ), $evidence->bumps );
		self::assertSame( PortabilityTestFixtures::classic_token(), $secrets->credential_material( 'gh', $imported_id )['secret'] ?? null );
	}

	public function test_fresh_site_public_lookup_apply_provisions_on_first_import_and_skips_when_stale_or_non_import(): void {
		$key_store                 = new InMemorySiteKeyStore( $this->candidate_path );
		$secrets                   = $this->secrets_file( null, $key_store, array( 'RAN_BOOSTER_GH_TOKEN' => PortabilityTestFixtures::classic_token() ) );
		$candidate                 = $this->candidate_path;
		list( $service, $lookups ) = $this->managed_browser_service( $secrets, $this->auto_provisioning_mock( $candidate ) );
		$bp                        = $this->lookup_blueprint();

		// Stale expected_current_id refuses before provisioning.
		self::assertSame( 'changed', $service->apply_public_lookup( $bp, 0, BlueprintCredentialAction::IMPORT, null, 'stale-id' )['status'] );
		self::assertNull( $secrets->path() );

		// Selecting a constant target credential does not provision file storage.
		self::assertSame( 'lookup_set', $service->apply_public_lookup( $bp, 0, BlueprintCredentialAction::TARGET, SecretsFile::CONSTANT_PROFILE, '' )['status'] );
		self::assertNull( $secrets->path() );

		// Importing replaces the constant lookup after auto-provisioning storage once.
		self::assertSame( 'lookup_replaced', $service->apply_public_lookup( $bp, 0, BlueprintCredentialAction::IMPORT, null, SecretsFile::CONSTANT_PROFILE )['status'] );
		self::assertSame( $candidate, $secrets->path() );
		self::assertFileExists( $candidate );
		$saved_id = $lookups->get( 'gh' );
		self::assertIsString( $saved_id );
		self::assertNotSame( SecretsFile::CONSTANT_PROFILE, $saved_id );
		self::assertSame( PortabilityTestFixtures::classic_token(), $secrets->credential_material( 'gh', $saved_id )['secret'] ?? null );
	}

	public function test_package_apply_does_not_provision_when_verification_fails_or_branch_source_is_paused(): void {
		$secrets     = $this->secrets_file( null );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $this->candidate_path ) );
		$provisioner->expects( self::never() )->method( 'provision' );

		// 1. Verification fails because provider rejects token -> skipped without provisioning.
		$skipped = self::apply_import(
			$this->uninstalled_service( $secrets, $provisioner, provider: $this->credential_provider( $secrets, PortabilityTestFixtures::fixture_token( str_repeat( 'z', 36 ) ) ) ),
			$this->package_blueprint(),
			'install'
		);
		self::assertSame( 'skipped', $skipped['status'] );
		self::assertNull( $secrets->path() );

		// 2. Branch source paused on a non-development site -> skipped without provisioning.
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.org';
		$paused                                       = self::apply_import( $this->uninstalled_service( $secrets, $provisioner ), $this->package_blueprint(), 'install' );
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
		list( $connection, $activity )                           = $this->activity_store();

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

		list( $service, $lookups, $evidence ) = $this->managed_browser_service( $secrets, $provisioner, $activity );
		$blueprint                            = $this->dual_use_blueprint();

		self::assert_throws( LocalSecretStoreUnavailable::class, static fn () => self::apply_import( $service, $blueprint ) );
		self::assertNull( $secrets->path() );
		$this->assert_failed_credential_store_activity( $connection );

		self::assert_throws( LocalSecretStoreUnavailable::class, static fn () => $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' ) );
		self::assertSame( array(), $lookups->profiles );
		self::assertSame( array(), $evidence->bumps );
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
		list( $configured, $key_store ) = $this->configured_store( 'configured' );
		// Simulate STORAGE_NEEDS_ATTENTION: database key exists while ciphertext file is missing.
		$orphaned_key    = $key_store->load_or_create()['key'];
		$secrets         = $this->secrets_file( $configured, $key_store );
		list( $service ) = $this->managed_browser_service( $secrets, $this->never_called_provisioner() );
		$blueprint       = $this->dual_use_blueprint();

		$review = $service->review( $blueprint, PortabilityTestFixtures::IMPORT_DECISIONS );
		self::assertSame( TargetPackageAction::BLOCKED, $review[0]->action );
		self::assertSame( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, $review[0]->reason );

		self::assert_throws( LocalSecretStoreUnavailable::class, static fn () => self::apply_import( $service, $blueprint ) );
		self::assert_throws( LocalSecretStoreUnavailable::class, static fn () => $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' ) );
		self::assertSame( $orphaned_key, $key_store->load( false ) );
		self::assertFileDoesNotExist( $configured );
	}

	public function test_already_configured_healthy_storage_never_consults_provisioner(): void {
		list( $configured, $key_store ) = $this->configured_store( 'healthy' );
		$secrets                        = $this->secrets_file( $configured, $key_store );
		list( $service )                = $this->managed_browser_service( $secrets, $this->never_called_provisioner() );
		$blueprint                      = $this->dual_use_blueprint();

		self::assertSame( TargetPackageAction::MANAGED, $service->review( $blueprint, PortabilityTestFixtures::IMPORT_DECISIONS )[0]->action );
		self::assertSame( 'credential_available', self::apply_import( $service, $blueprint )['status'] );
		self::assertSame( 'lookup_set', $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		self::assertFileExists( $configured );
	}

	/** @return array<string, mixed> */
	private static function apply_import( PortabilityApplicationService $service, PackageBlueprint $blueprint, string $mode = 'managed' ): array {
		return $service->apply( $blueprint, 0, $mode, PortabilityTestFixtures::IMPORT_DECISIONS, null, false, 'install' === $mode, null );
	}

	/** @return array{ActivityConnection, ActivityStore} */
	private function activity_store(): array {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		return array( $connection, new ActivityStore( $connection ) );
	}

	/** @return array{string, InMemorySiteKeyStore} */
	private function configured_store( string $subdir ): array {
		$path                          = $this->root . '/' . $subdir . '/secrets.json';
		$this->reset_key_store_paths[] = $path;
		self::make_dir( dirname( $path ) );
		InMemorySiteKeyStore::reset( $path );

		return array( $path, new InMemorySiteKeyStore( $path ) );
	}

	private function never_called_provisioner(): SecretsStorageProvisioner {
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );

		return $provisioner;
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
				static function () use ( $candidate ): SecretsStorageProvisioningResult {
					self::make_dir( dirname( $candidate ) );
					return SecretsStorageProvisioningResult::pending_verification( $candidate );
				}
			);

		return $provisioner;
	}

	private function uninstalled_service(
		SecretsFile $secrets,
		SecretsStorageProvisioner $provisioner,
		?RepositoryProvider $provider = null,
		?ActivityStore $activity = null,
		?DeploymentCoordinator $deployments = null
	): PortabilityApplicationService {
		list( $plugins, $themes ) = $this->uninstalled_repositories();

		return $this->service( $plugins, $themes, $provider ?? $this->credential_provider( $secrets ), $secrets, $provisioner, activity: $activity, deployments: $deployments );
	}

	/** @return array{PortabilityApplicationService, InMemoryPublicRepositoryLookupProfileStore, RepositoryBranchCheckEvidenceStore&object{bumps: list<string>}} */
	private function managed_browser_service( SecretsFile $secrets, SecretsStorageProvisioner $provisioner, ?ActivityStore $activity = null ): array {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( true );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( PortabilityTestFixtures::managed_plugin( credential_id: 'missing-source-profile' ) );

		$lookups  = new InMemoryPublicRepositoryLookupProfileStore();
		$evidence = new class( $lookups ) extends RepositoryBranchCheckEvidenceStore {
			/** @var list<string> */
			public array $bumps = array();

			public function __construct( private InMemoryPublicRepositoryLookupProfileStore $lookups ) {
				parent::__construct();
			}

			public function bump_provider_generation( string $provider ): void {
				$this->bumps[] = $provider . '=' . ( $this->lookups->profiles[ $provider ] ?? '' );
			}
		};
		$service  = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $this->browser_provider( $secrets ), $secrets, $provisioner, lookups: $lookups, evidence: $evidence, activity: $activity );

		return array( $service, $lookups, $evidence );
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

	private function credential_provider( SecretsFile $secrets, ?string $token = null ): TemporaryCredentialProvider {
		return new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 404, 'repository-id', true, 'gh', 'GitHub', $token ?? PortabilityTestFixtures::classic_token() );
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
		$operations = PortabilityTestFixtures::operations_service(
			$plugins,
			$themes,
			$deployments ?? $this->createStub( DeploymentCoordinator::class ),
			$this->createStub( PackageRemovalGateway::class ),
			$this->createStub( WordPressUpdaterLock::class )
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

	private function browser_provider( SecretsFile $secrets ): RepositoryProvider {
		$delegate = $this->credential_provider( $secrets );

		return new class(
			$delegate->get_metadata(),
			resolve_repository: static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $delegate->resolve_repository( $request ),
		) extends StubRepositoryProvider implements RepositoryBrowser {
			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				return new RepositoryBrowseResult( array() );
			}
		};
	}

	/** @param list<array{type: string, identifier: string}> $package_bindings */
	private function single_package_blueprint( string $label, array $package_bindings, bool $public_lookup = false, bool $round_trip = false ): PackageBlueprint {
		$blueprint = new PackageBlueprint(
			array( PortabilityTestFixtures::package( display_name: 'Example', provider_repository_id: 'repository-id' ) ),
			array( PortabilityTestFixtures::credential( label: $label, secret: PortabilityTestFixtures::classic_token(), packages: $package_bindings, public_lookup: $public_lookup ) )
		);

		return $round_trip ? PackageBlueprint::from_json( $blueprint->canonical_json() ) : $blueprint;
	}

	private function package_blueprint(): PackageBlueprint {
		return $this->single_package_blueprint( 'Portable token', array( PortabilityTestFixtures::package_ref() ) );
	}

	private function two_package_blueprint(): PackageBlueprint {
		return new PackageBlueprint(
			array(
				PortabilityTestFixtures::package( provider_repository_id: 'repository-id', subdirectory: 'packages/example' ),
				PortabilityTestFixtures::package( 'theme', 'example', 'Example Theme', provider_repository_id: 'repository-id', subdirectory: 'themes/example' ),
			),
			array(
				PortabilityTestFixtures::credential(
					label: 'Shared portable token',
					secret: PortabilityTestFixtures::classic_token(),
					packages: array( PortabilityTestFixtures::package_ref(), PortabilityTestFixtures::package_ref( 'theme', 'example' ) )
				),
			)
		);
	}

	private function dual_use_blueprint(): PackageBlueprint {
		return $this->single_package_blueprint( 'Dual-use token', array( PortabilityTestFixtures::package_ref() ), true, true );
	}

	private function lookup_blueprint(): PackageBlueprint {
		return $this->single_package_blueprint( 'Lookup token', array(), true, true );
	}
}
