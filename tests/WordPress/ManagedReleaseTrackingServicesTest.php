<?php
/**
 * Headless tests for managed release tracking, refresh state, and credential cache invalidation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingMutationService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ReleaseSwitchWorkflowController;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Package;
use RAN\PackageOperationService;
use RAN\PackageSource;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\InMemoryWpdb;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

/**
 * Checks release tracking across service, facade, and admin operation boundaries.
 */
final class ManagedReleaseTrackingServicesTest extends ManagedReleaseRuntimeTestCase {
	use AssertsNoPhpWarnings;

	public function test_read_service_and_facade_reset_lookup_failure_state_across_successive_lookups(): void {
		$package    = $this->release_package( 4 );
		[ $reader ] = $this->tracking_services( $package, self::release_store(), $this->rate_limited_then_empty() );

		[ $first_candidates, $first_failure ] = $reader->list_candidates( 'plugin', $package, 4, 'stable' );
		self::assertSame( array( null, 'rate_limited', 'gh' ), array( $first_candidates, $first_failure['provider_failure'], $first_failure['anonymous_rate_limit_provider'] ) );
		self::assertIsArray( $first_failure['rate_limit'] );

		[ $second_candidates, $second_failure ] = $reader->list_candidates( 'plugin', $package, 4, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $second_candidates );
		self::assertSame( array( array(), null, null, null ), array( $second_candidates->candidates, $second_failure['provider_failure'], $second_failure['anonymous_rate_limit_provider'], $second_failure['rate_limit'] ) );

		[ $stale_candidates, $stale_failure ] = $reader->list_candidates( 'plugin', $package, 3, 'stable' );
		self::assertSame( array( null, null, null ), array( $stale_candidates, $stale_failure['provider_failure'], $stale_failure['rate_limit'] ) );

		$facade = $this->build_facade( $this->stub_plugins( single: $this->release_package( 4 ) ), store: self::release_store(), providers: $this->rate_limited_then_empty() );
		$facade->nonce_action( 'list_candidates', 'plugin', self::NATIVE_PLUGIN, 4, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 4, 'stable' ) );
		self::assertSame( array( 'rate_limited', 'gh' ), array( $facade->lookup_provider_failure(), $facade->anonymous_rate_limit_provider() ) );
		self::assertNotNull( $facade->lookup_rate_limit() );

		$empty = $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 4, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $empty );
		self::assertSame( array( array(), null, null, null ), array( $empty->candidates, $facade->lookup_provider_failure(), $facade->anonymous_rate_limit_provider(), $facade->lookup_rate_limit() ) );
	}

	public function test_read_and_mutation_services_evaluate_eligibility_channel_changes_and_return_guards_headlessly(): void {
		$package                = $this->release_package( 3 );
		$store                  = self::release_store();
		[ $reader, $mutations ] = $this->tracking_services( $package, $store );

		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, $reader->eligibility( 'plugin', self::NATIVE_PLUGIN, $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, subdirectory: 'packages/example' ) )->code() );
		$eligible = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		self::assertSame( array( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY, ReleaseTrackingEligibility::ELIGIBLE ), array( $reader->eligibility( 'plugin', 'other/other.php', $eligible )->code(), $reader->eligibility( 'plugin', self::NATIVE_PLUGIN, $eligible )->code() ) );

		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$noop = $mutations->change_channel( 'plugin', self::NATIVE_PLUGIN, 3, 'stable', $package, 42 );
		self::assertSame( array( true, 'release_channel_current' ), array( $noop->successful(), $noop->code() ) );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );

		$changed = $mutations->change_channel( 'plugin', self::NATIVE_PLUGIN, 3, 'prerelease', $package, 42 );
		self::assertSame( array( true, 'release_channel_changed', 1, 'prerelease', 42 ), array( $changed->successful(), $changed->code(), count( $store->channel_changes ), $store->channel_changes[0]['channel'], $store->channel_changes[0]['user_id'] ) );
		$this->assert_recheck_requested( 'plugin', self::NATIVE_PLUGIN );

		$rev5                       = $this->release_package( 5 );
		[ $rev5_reader, $rev5_mut ] = $this->tracking_services( $rev5 );
		$stale_preview              = $rev5_reader->preview_return( 'plugin', self::NATIVE_PLUGIN, 4, $rev5, 'main' );
		self::assertSame( array( false, 'source_changed' ), array( $stale_preview['successful'], $stale_preview['code'] ) );
		$bad_branch = $rev5_reader->lookup_return_branch( 'plugin', self::NATIVE_PLUGIN, 5, $rev5, 'ghp_' . str_repeat( 'a', 36 ) );
		self::assertSame( array( false, 'invalid_branch' ), array( $bad_branch['successful'], $bad_branch['code'] ) );
		self::assert_refused( $rev5_mut->execute_return( 'plugin', self::NATIVE_PLUGIN, 4, $rev5, null, 7 ), 'source_changed' );
		self::assert_refused( ReleaseTrackingMutationService::failure_result( 'source_paused' ), 'source_paused' );
		self::assert_refused( ReleaseTrackingMutationService::failure_result( 'management_state_uncertain' ), 'management_state_uncertain' );
	}

	public function test_facade_set_deployment_policy_manual_enforces_can_manage_defense_in_depth(): void {
		$denied_plugins = $this->createMock( PluginRepository::class );
		$denied_plugins->method( 'booster_plugin_from_file' )->willReturn( $this->release_package( 3, DeploymentPolicy::DISABLED ) );
		$denied_plugins->expects( self::never() )->method( 'set_plugin_deployment_policies' );
		$store       = self::release_store();
		$providers   = $this->release_metadata_registry( target_factory: self::fixed_target_factory( new RuntimeUpdaterFacade() ) );
		$denied_lock = new RuntimeUpdaterLock();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertSame( array( 'failed', 0 ), array( $this->build_facade( $denied_plugins, store: $store, providers: $providers, lock: $denied_lock )->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ), $denied_lock->acquires ) );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$allowed_package                          = $this->release_package( 3, DeploymentPolicy::DISABLED );
		$saved                                    = 0;
		$allowed_lock                             = new RuntimeUpdaterLock();
		$allowed_facade                           = $this->build_facade(
			$this->policy_updating_plugin_repo(
				$allowed_package,
				3,
				static function () use ( &$saved ): void {
					++$saved;
				}
			),
			store: $store,
			providers: $providers,
			lock: $allowed_lock
		);
		self::assertSame( array( 'changed', 1, 1, DeploymentPolicy::MANUAL ), array( $allowed_facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ), $saved, $allowed_lock->acquires, $allowed_package->get_deployment_policy() ) );
	}

	public function test_enable_without_confirmed_release_populates_exact_install_confirmation_from_preflight(): void {
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$artifact_sha256       = str_repeat( 'c', 64 );
		$captured_confirmation = null;
		$this->stub_exact_install(
			static function ( string $type, string $identifier, string $release_identity, string $tag, bool $allow_older, string $version, ?array $confirmation ) use ( &$captured_confirmation ): string {
				unset( $type, $identifier, $release_identity, $tag, $allow_older, $version );
				$captured_confirmation = $confirmation;
				return 'installed';
			}
		);
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$providers = $this->release_metadata_registry(
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $artifact_sha256 ): RepositoryReleaseInspection {
				unset( $type, $repository );
				return self::inspection( $release_id, $tag, artifact_identity: 'asset-101', artifact_sha256: $artifact_sha256 );
			}
		);
		$result    = $this->build_facade( $this->stub_plugins( array(), $package ), providers: $providers )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame(
			array(
				true,
				'release_enabled',
				array(
					'artifact_identity' => 'asset-101',
					'artifact_sha256'   => $artifact_sha256,
					'installed_version' => '1.0.0',
				),
			),
			array( $result->successful(), $result->code(), $captured_confirmation )
		);
	}

	public function test_manual_refresh_and_operations_handle_not_modified_across_established_and_unestablished_states(): void {
		$sequence = 0;
		foreach ( array(
			'cached update available' => array( array( 'succeeded', 'update_available', 'newer', '2.0.0', '2.0.0' ), '2.0.0', 'release_update_available', true, true, 'refresh_newer_while_off' ),
			'up to date'              => array( array( 'succeeded', 'no_newer_candidate', 'same', '1.0.0', null ), '', 'release_current', true, true, 'refresh_current_while_off' ),
			'prior no candidates'     => array( array( 'succeeded', 'no_candidates', null, null, null ), '', 'release_current', true, false, 'refresh_current_while_off' ),
			'no prior established'    => array( null, '', 'refresh_unchecked', false, false, 'refresh_unchecked' ),
		) as $label => [ $prior, $offered_version, $expected_code, $expected_success, $expected_ready, $expected_check_off ] ) {
			++$sequence;
			$package = $this->release_package( 4 );
			$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
			$target                    = new RuntimeUpdaterFacade(
				array(),
				'' !== $offered_version ? array(
					'offered_version'      => $offered_version,
					'version_relationship' => 'newer',
				) : array()
			);
			[ $registrar, , , $store ] = $this->native_plugin_registrar( $package, activity: $this->activity_store( new InMemoryActivityConnection() ), facade: $target );

			if ( is_array( $prior ) ) {
				self::emit_observed_check( $registrar, $prior[0], $prior[1], str_repeat( (string) $sequence, 32 ), $prior[2], $prior[3], overrides: array( 'offered_version' => $prior[4] ) );
			}
			$check_id = sprintf( '%032d', $sequence * 100 );
			$this->stub_filter(
				'ran_wp_release_updater_refresh_target_v1',
				static function () use ( $registrar, $check_id ): array {
					self::emit_observed_check( $registrar, 'skipped', 'not_modified', $check_id );
					return self::scoped_report( 'skipped', 'not_modified' );
				}
			);

			$facade     = $this->build_facade( $this->stub_plugins( single: $package ), store: $store, registrar: $registrar );
			$outcome    = ( new ReleaseTrackingOperations( $facade, $registrar->last_check( ... ) ) )->execute( 'refresh', 'plugin', self::NATIVE_PLUGIN, 4 );
			$last_check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
			$status     = $facade->status( 'plugin', self::NATIVE_PLUGIN );
			$readiness  = PackageStatusProjection::release_readiness( 'package_page', 'plugin', null, $status, $last_check, DeploymentPolicy::MANUAL );

			self::assertIsArray( $last_check, $label );
			self::assertSame( array( $expected_success, $expected_code, $expected_ready, $expected_check_off ), array( $outcome['successful'], $outcome['code'], $readiness['is_ready'], ReleaseTrackingOperations::check_code( $last_check, true, $status->update_available() ) ), $label );
		}
	}

	public function test_credential_mutations_and_portability_lookup_clear_conditional_etags(): void {
		$provider_code = ProviderCode::parse( 'fixture' );
		$policy        = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $provider_code );
		$provider = new class( $provider_code, new ProviderAdminMetadata( array( new CredentialKindMetadata( 'pat', 'Token', 'Token', '', array() ) ), array() ), $policy ) implements \RAN\RepositoryProvider\RepositoryProvider, ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
			public function __construct( private readonly ProviderCode $code, private readonly ProviderAdminMetadata $admin, private readonly ProviderCredentialPolicy $policy ) {}
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Fixture', 'https://fixture.example', 'Owner', $this->admin );
			}
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				unset( $request );
				throw new \LogicException( 'Unused.' );
			}
			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}
		};
		$registry = new ProviderRegistry( array( $provider ) );
		$profiles = array(
			'cred_one' => array(
				'label'         => 'Fixture token',
				'kind'          => 'pat',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => null,
			),
		);
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$profiles ): array {
				return $profiles;
			}
		);
		$secrets->method( 'has_available_credential' )->willReturn( true );
		$secrets->method( 'save_credential' )->willReturn( 'cred_one' );
		$secrets->method( 'delete_credential' )->willReturnCallback(
			static function () use ( &$profiles ): bool {
				unset( $profiles['cred_one'] );
				return true;
			}
		);
		$usage_db                 = new InMemoryWpdb();
		$usage_db->handle_get_var = static fn (): string => '0';
		$usage                    = new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );
		$lock                     = new RuntimeUpdaterLock();
		$service                  = new CredentialProfileService( $registry, $secrets, $lock, $usage, new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), $this->createStub( RepositoryBranchCheckEvidenceStore::class ) );
		$plugins                  = $this->stub_plugins();
		$themes                   = $this->stub_themes();
		$operations               = new PackageOperationService( $plugins, $themes, $this->createStub( \RAN\Deployment\DeploymentCoordinator::class ), new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ), null, $lock ), $lock );
		$portability              = new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $registry, $secrets ), $operations, $secrets, providers: $registry, public_lookup_profiles: new InMemoryPublicRepositoryLookupProfileStore(), branch_check_evidence: $this->createStub( RepositoryBranchCheckEvidenceStore::class ) );
		$blueprint                = new PackageBlueprint( array(), array( new BlueprintCredential( 'fixture', 'Fixture token', 'pat', array(), 'tok_' . str_repeat( 'b', 32 ), array(), true ) ) );

		foreach ( array(
			fn () => $service->save( $provider_code, 'cred_one', 'Fixture token', 'pat', array(), 'tok_' . str_repeat( 'a', 32 ) ),
			fn () => $service->save_public_lookup_profile( $provider_code, 'cred_one' ),
			fn () => self::assertSame( 'lookup_set', $portability->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::TARGET, 'cred_one', '' )['status'] ),
			fn () => $service->delete( $provider_code, 'cred_one' ),
		) as $mutation ) {
			$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
				'last_checked'                       => 1700000000,
				'response'                           => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '2.0.0' ) ),
				'ran_wp_release_updater_conditional' => array( self::NATIVE_PLUGIN => array( 'etag' => '"abc"' ) ),
			);
			$GLOBALS['ran_booster_recheck_transients']['update_themes']  = (object) array(
				'last_checked'                       => 1700000000,
				'ran_wp_release_updater_conditional' => array( 'example-theme' => array( 'etag' => '"def"' ) ),
			);

			$mutation();

			self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_plugins'] );
			self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_themes'] );
			self::assertArrayHasKey( self::NATIVE_PLUGIN, $GLOBALS['ran_booster_recheck_transients']['update_plugins']->response );
		}
	}

	public function test_requested_revision_and_settled_reconcile_canonical_revisions_without_php_warnings(): void {
		$eligible = new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE );
		$status   = static fn ( PackageSource $source, int $revision ): ReleaseTrackingStatus => new ReleaseTrackingStatus( 'plugin', self::NATIVE_PLUGIN, $source->value, $revision, '123456789', DeploymentPolicy::MANUAL->value, $eligible );

		self::assert_no_php_warnings(
			static function () use ( $status ): void {
				foreach ( array(
					'int one'            => array( 1, 1 ),
					'string one'         => array( '1', 1 ),
					'int forty-two'      => array( 42, 42 ),
					'string forty-two'   => array( '42', 42 ),
					'int PHP_INT_MAX'    => array( PHP_INT_MAX, PHP_INT_MAX ),
					'string PHP_INT_MAX' => array( (string) PHP_INT_MAX, PHP_INT_MAX ),
				) as $label => [ $raw, $expected ] ) {
					self::assertSame( $expected, ReleaseSwitchWorkflowController::requested_revision( array( 'expected_source_revision' => $raw ) ), $label );
				}
				self::assertSame( 0, ReleaseSwitchWorkflowController::requested_revision( array() ), 'missing' );
				foreach ( array( '', 0, '0', -1, '-1', '-0', '+5', ' 5 ', '00', '01', '007', true, false, 1.0, 1.5, '1.0', '1e2', 'abc', array( '1' ), '9223372036854775808', '9999999999999999999' ) as $invalid_raw ) {
					self::assertSame( 0, ReleaseSwitchWorkflowController::requested_revision( array( 'expected_source_revision' => $invalid_raw ) ) );
				}

				$release_rev_4   = $status( PackageSource::RELEASE_ASSET, 4 );
				$branch_rev_3    = $status( PackageSource::BRANCH, 3 );
				$release_rev_max = $status( PackageSource::RELEASE_ASSET, PHP_INT_MAX );
				$branch_rev_max  = $status( PackageSource::BRANCH, PHP_INT_MAX );

				self::assertSame( array( 'release_enabled', true ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_4, '3' ) );
				self::assertSame( array( 'switch_failed_unchanged', false ), ReleaseTrackingOperations::settled( 'switch_refused', false, $branch_rev_3, '3' ) );
				self::assertSame( array( 'release_enabled', true ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_max, (string) ( PHP_INT_MAX - 1 ) ) );
				self::assertSame( array( 'switch_failed_unchanged', false ), ReleaseTrackingOperations::settled( 'switch_refused', false, $branch_rev_max, (string) PHP_INT_MAX ) );
				self::assertSame( array( 'switch_not_confirmed', false ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_max, (string) PHP_INT_MAX ) );

				foreach ( array( '', '0', '00', '01', '007', ' 3 ', '+3', '-0', '-1', '3.0', '1e2', 'abc', '9223372036854775808', '9999999999999999999' ) as $attempt_revision ) {
					self::assertSame( array( 'switch_not_confirmed', false ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_4, $attempt_revision ), $attempt_revision );
					self::assertSame( array( 'switch_not_confirmed', false ), ReleaseTrackingOperations::settled( 'switch_refused', false, $branch_rev_3, $attempt_revision ), $attempt_revision );
				}
			}
		);
	}

	private function release_package( int $revision, DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): Package {
		return $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy, source: PackageSource::RELEASE_ASSET, source_revision: $revision );
	}

	private function rate_limited_then_empty(): ProviderRegistry {
		$calls = 0;

		return $this->release_metadata_registry(
			list_releases: static function () use ( &$calls ): RepositoryReleaseCandidateList {
				return 1 === ++$calls ? throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', http_status: 403, reset_at: time() + 180 ) ) : self::candidate_list();
			}
		);
	}

	/** @return array{ReleaseTrackingReadService, ReleaseTrackingMutationService} */
	private function tracking_services( ?Package $package = null, ?RuntimeReleaseStore $store = null, ?ProviderRegistry $providers = null ): array {
		$plugins     = $this->stub_plugins( single: $package );
		$themes      = $this->stub_themes();
		$store     ??= new RuntimeReleaseStore();
		$providers ??= $this->release_metadata_registry();
		$lock        = new RuntimeUpdaterLock();
		$deps        = array( $plugins, $themes, $store, $this->registrar( $plugins, $themes, $store, $lock, $providers ), $lock, $providers );
		$maintenance = sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance';
		$reader      = new ReleaseTrackingReadService( ...$deps, source_guard: new RepositorySourceGuard(), maintenance_path: $maintenance );

		return array( $reader, new ReleaseTrackingMutationService( ...$deps, branch_executor: new WordPressCorePackageExecutor(), reader: $reader, maintenance_path: $maintenance ) );
	}
}
