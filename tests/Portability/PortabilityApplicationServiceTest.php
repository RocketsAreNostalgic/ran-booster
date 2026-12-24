<?php
/**
 * Behavioral tests for PortabilityApplicationService review, apply, release, credential, and activity flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\LocalSecretStoreUnavailable;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use stdClass;
use Throwable;

require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Runtime/RuntimeSupportWordPressFunctions.php';
require_once __DIR__ . '/WpPusherCoexistenceWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositorySourceGuardDatabase.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
// Load the elected ReleaseVersion contract so ReleaseTrackingReadService::release_adoption_ready() matches runtime behavior when this file runs standalone.
require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';

/**
 * Verifies Transporter blueprint review, apply, credential transfer, release tracking, and activity recording.
 */
final class PortabilityApplicationServiceTest extends TestCase {
	private const FAKE_ARCHIVE_BYTES = 'fake-protocol-13-archive';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins']         = array();
		$GLOBALS['ran_booster_wp_pusher_network_plugins']        = array();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
	}

	public function test_each_service_preview_owns_one_observation_lifetime(): void {
		$plugins  = $this->stub_plugins( false );
		$provider = $this->provider();
		$provider->expects( self::exactly( 2 ) )->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$service  = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider );
		$packages = array();
		for ( $row = 0; $row < 128; ++$row ) {
			$packages[] = $this->package( 'example-' . $row . '/example.php' );
		}
		$blueprint = new PackageBlueprint( $packages );

		foreach ( array( $service->review( $blueprint ), $service->review( $blueprint ) ) as $review ) {
			self::assertCount( 128, $review );
			foreach ( $review as $item ) {
				self::assertSame( TargetPackageAction::INSTALL, $item->action );
			}
		}
	}

	public function test_new_format_fields_cannot_be_ignored_by_branch_application(): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$themes   = $this->createMock( ThemeRepository::class );
		$provider = $this->provider();
		$plugins->expects( self::exactly( 4 ) )->method( 'is_installed' )->willReturn( true );
		$plugins->expects( self::exactly( 4 ) )->method( 'has_management_record' )->willReturn( false );
		$themes->expects( self::never() )->method( 'is_installed' );
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$service   = $this->service( $plugins, $themes, $provider );
		$blueprint = new PackageBlueprint( array( $this->release_package() ) );

		self::assertSame( 'none', $service->review( $blueprint )[0]->reason->value );
		foreach ( array( 'install', 'managed', 'blocked' ) as $forged_action ) {
			self::assertSame( 'skipped', $service->apply( $blueprint, 0, $forged_action, array(), null, true, true, null )['status'] );
		}
	}

	public function test_selected_initial_target_appearing_after_review_never_becomes_adoption(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::exactly( 2 ) )->method( 'is_installed' )->willReturn( false, true );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$provider = $this->provider();
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider );
		$package   = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null, null, array( 'commit' => str_repeat( 'a', 40 ) ) );
		$blueprint = new PackageBlueprint( array( $package ) );

		$service->review( $blueprint );
		self::assertSame( 'skipped', $service->apply( $blueprint, 0, 'install', array(), null, true, true, null )['status'] );
	}

	#[DataProvider( 'unsupported_initial_identifiers' )]
	public function test_selected_initial_identity_refuses_before_provider_work( string $identifier ): void {
		$provider = $this->provider();
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$service   = $this->service( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), $provider );
		$package   = new BlueprintPackage( 'plugin', $identifier, 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null, null, array( 'commit' => str_repeat( 'a', 40 ) ) );
		$blueprint = new PackageBlueprint( array( $package ) );
		// Single-file/nested identifiers block on layout; capitalised root folders block on folder mismatch.
		$expected = match ( $identifier ) {
			'example.php', 'example/includes/main.php' => 'unsupported_package_layout',
			'Example/main.php'                         => 'package_folder_mismatch',
			default                                    => 'unsupported_blueprint_operation',
		};

		self::assertSame( $expected, $service->review( $blueprint )[0]->reason->value );
		self::assertSame( 'skipped', $service->apply( $blueprint, 0, 'install', array(), null, false, true, null )['status'] );
	}

	/** @return iterable<string, array{string}> */
	public static function unsupported_initial_identifiers(): iterable {
		yield 'single file' => array( 'example.php' );
		yield 'nested main file' => array( 'example/includes/main.php' );
		yield 'unsupported root' => array( 'Example/main.php' );
		yield 'too long for producer' => array( 'example/' . str_repeat( 'a', 180 ) . '.php' );
	}

	#[DataProvider( 'selected_initial_packages' )]
	public function test_selected_initial_install_uses_exact_domain_intent_or_refuses_unsupported_runtime( string $type, string $provider_code, int $commit_length ): void {
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( $provider_code ), 'Provider', 'https://provider.example.test/', 'Owner', archive_api_version: 2 ) );
		self::assertSame( 4, BranchUpdater::ADMITTED_API_VERSION );
		$capable = defined( BranchUpdater::class . '::ADMITTED_API_VERSION' )
			&& in_array( constant( BranchUpdater::class . '::ADMITTED_API_VERSION' ), array( 3, 4 ), true )
			&& ( 'gh' !== $provider_code || 40 === $commit_length );
		$provider->expects( $capable ? self::exactly( 2 ) : self::never() )->method( 'resolve_repository' )->willReturn(
			new RepositoryDescriptor( ProviderCode::parse( $provider_code ), 'owner/repository', 'example', 'repository-id', false, 'main', null )
		);
		$identifier  = 'plugin' === $type ? 'example/example.php' : 'example';
		$commit      = str_repeat( 'a', $commit_length );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( $capable ? self::once() : self::never() )->method( 'execute_manual' )->willReturnCallback(
			static function ( PackageOperation $operation ) use ( $identifier, $commit ): array {
				self::assertSame( $commit, $operation->selected_commit );
				self::assertSame( $identifier, $operation->expected_identifier );
				self::assertSame( 'main', $operation->branch );
				self::assertSame( 'packages/example', $operation->subdirectory );
				self::assertSame( DeploymentPolicy::DISABLED, $operation->deployment_policy );
				return array(
					'status'         => 'failed',
					'correlation_id' => str_repeat( 'b', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE,
				);
			}
		);
		$service   = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, $coordinator ) );
		$package   = new BlueprintPackage( $type, $identifier, 'Example', $provider_code, 'repository-id', 'owner/repository', 'main', 'packages/example', null, array( 'commit' => $commit ) );
		$blueprint = new PackageBlueprint( array( $package ) );

		self::assertSame( $capable ? 'install' : 'blocked', $service->review( $blueprint )[0]->action->value );
		self::assertSame( $capable ? 'failed' : 'skipped', $service->apply( $blueprint, 0, 'install', array(), null, false, true, null )['status'] );
		self::assertSame( 'unknown', $service->compare_local( $package )['installed_equality'] );
	}

	/** @return iterable<string, array{string, string, int}> */
	public static function selected_initial_packages(): iterable {
		yield 'GitHub plugin' => array( 'plugin', 'gh', 40 );
		yield 'GitHub theme' => array( 'theme', 'gh', 40 );
		yield 'GitHub SHA256 refuses early' => array( 'plugin', 'gh', 64 );
		yield 'neutral SHA256 plugin' => array( 'plugin', 'bb', 64 );
		yield 'neutral theme' => array( 'theme', 'bb', 40 );
	}

	#[DataProvider( 'branch_install_refusals' )]
	public function test_branch_install_reports_the_deployment_outcome_and_reference( string $code, string $status, string $message ): void {
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$reference   = str_repeat( 'b', 32 );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturn(
			array(
				'status'         => 'failed',
				'outcome_code'   => $code,
				'correlation_id' => $reference,
			)
		);
		$service = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, $coordinator ) );
		$result  = $service->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'install', array(), null, false, true, null );

		self::assertSame( $status, $result['status'] );
		self::assertSame( $message . ' Activity ID: ' . $reference . '.', $result['message'] );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function branch_install_refusals(): iterable {
		yield 'source paused' => array( 'source_paused', 'skipped', 'Updates are paused by a site setting.' );
		yield 'provider unavailable' => array( 'provider_unavailable', 'failed', 'The Git provider could not be reached or returned an invalid response. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, confirm the provider is reachable, then retry.' );
	}

	public function test_a_paused_site_skips_a_branch_blueprint_package_before_installing(): void {
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->provider( archive_api_version: 2 );
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$service   = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, $coordinator ) );
		$blueprint = new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null, null, array( 'commit' => str_repeat( 'a', 40 ) ) ) ) );

		self::assertSame( 'install', $service->review( $blueprint )[0]->action->value );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$result = $service->apply( $blueprint, 0, 'install', array(), null, false, true, null );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}
		self::assertSame( array( 'skipped', 'Updates are paused by a site setting.' ), array( $result['status'], $result['message'] ) );
	}

	public function test_selected_repository_conflict_refuses_before_any_local_or_provider_probe(): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$themes   = $this->createMock( ThemeRepository::class );
		$provider = $this->provider();
		$plugins->expects( self::never() )->method( 'is_installed' );
		$themes->expects( self::never() )->method( 'is_installed' );
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$branch  = $this->package();
		$release = new BlueprintPackage( 'plugin', 'release/release.php', 'Release', $branch->provider, $branch->provider_repository_id, $branch->repository, '', null, new ManagedReleaseConfiguration( 'release', 'release.php' ) );
		$result  = $this->service( $plugins, $themes, $provider )->apply( new PackageBlueprint( array( $branch, $release ) ), 0, 'install', array(), null, true, true, array( 0, 1 ) );

		self::assertSame( 'skipped', $result['status'] );
		self::assertStringContainsString( 'selected packages conflict', $result['message'] );
	}

	public function test_release_preview_verifies_repository_without_claiming_apply_time_readiness(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::once() )->method( 'is_installed' )->with( 'example/example.php' )->willReturn( true );
		$plugins->expects( self::once() )->method( 'has_management_record' )->with( 'example/example.php' )->willReturn( false );
		$provider = $this->provider();
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$result = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider )->review( new PackageBlueprint( array( $this->release_package() ) ) )[0];

		self::assertSame( TargetPackageAction::ADOPT, $result->action );
		self::assertSame( TargetPackageReason::NONE, $result->reason );
	}

	public function test_release_install_preview_enriches_the_first_exact_candidate(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::once() )->method( 'is_installed' )->with( 'example/example.php' )->willReturn( false );
		$plugins->expects( self::once() )->method( 'has_management_record' )->with( 'example/example.php' )->willReturn( false );
		$provider = $this->release_provider();
		$provider->expects( self::exactly( 3 ) )->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$provider->expects( self::once() )->method( 'list_releases' )->willReturnCallback(
			function ( RepositoryReference $reference ): array {
				self::assertSame( 'owner/repository', $reference->locator );
				self::assertSame( 'repository-id', $reference->provider_repository_id );
				self::assertNull( $reference->credential_id );
				self::assertFalse( $reference->private );
				return $this->raw_candidate_list();
			}
		);
		$provider->expects( self::once() )->method( 'resolve_release' )->willReturnCallback(
			function ( RepositoryReference $reference, string $release_id, ?string $tag ): array {
				self::assertSame( 'repository-id', $reference->provider_repository_id );
				self::assertSame( '42', $release_id );
				self::assertSame( 'v1.2.3', $tag );
				return $this->raw_resolved_release( $release_id, (string) $tag );
			}
		);
		$bridge = $this->release_bridge(
			on_inspect: static function ( string $type, string $release_id, string $tag, string $channel ): void {
				self::assertSame( 'plugin', $type );
				self::assertSame( '42', $release_id );
				self::assertSame( 'v1.2.3', $tag );
				self::assertSame( 'stable', $channel );
			}
		);
		$facade = $this->prospective_facade( $provider, $plugins, release_bridge: $bridge );
		$result = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade )->review( new PackageBlueprint( array( $this->release_package() ) ) )[0];

		self::assertSame( TargetPackageAction::INSTALL, $result->action );
		self::assertSame( TargetPackageReason::NONE, $result->reason );
		self::assertSame( $this->release_review(), $result->release_review );
	}

	public function test_release_install_preview_does_not_inspect_a_second_candidate_after_first_inspection_fails(): void {
		$plugins  = $this->stub_plugins( false );
		$provider = $this->release_provider();
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$provider->expects( self::once() )->method( 'list_releases' )->willReturn(
			array(
				'candidates' => array(
					$this->raw_candidate( 'first', 'v1.2.3', '1.2.3', '2026-08-17T12:00:00Z' ),
					$this->raw_candidate( 'second', 'v1.2.2', '1.2.2', '2026-08-16T12:00:00Z' ),
				),
			)
		);
		$provider->expects( self::once() )->method( 'resolve_release' )->willReturnCallback(
			static function ( RepositoryReference $reference, string $release_id ): never {
				unset( $reference );
				self::assertSame( 'first', $release_id );
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
		);
		$facade = $this->prospective_facade( $provider, $plugins );
		$result = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade )->review( new PackageBlueprint( array( $this->release_package() ) ) )[0];

		self::assertSame( TargetPackageAction::BLOCKED, $result->action );
		self::assertSame( TargetPackageReason::RELEASE_UNAVAILABLE, $result->reason );
	}

	/** @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $review */
	#[DataProvider( 'invalid_release_reviews' )]
	public function test_release_install_apply_refuses_missing_or_legacy_review_tuple_before_provider_or_credential_work( ?array $review ): void {
		$plugins  = $this->stub_plugins( false );
		$provider = $this->provider();
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$result = $this->apply_release_install( $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider ), $review );

		self::assertSame( 'skipped', $result['status'] );
		self::assertSame( TargetPackageReason::RELEASE_REVIEW_CHANGED->message(), $result['message'] );
	}

	/** @return iterable<string, array{array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null}> */
	public static function invalid_release_reviews(): iterable {
		yield 'missing review tuple' => array( null );
		yield 'legacy unprefixed fingerprint' => array(
			array(
				'release_id'   => '42',
				'tag'          => 'v1.2.3',
				'version'      => '1.2.3',
				'channel'      => 'stable',
				'fingerprint'  => str_repeat( 'a', 64 ),
				'package_root' => 'example',
				'main_file'    => 'example.php',
			),
		);
	}

	public function test_release_install_apply_refuses_a_changed_fresh_review_without_installing(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::once() )->method( 'is_installed' )->willReturn( false );
		$plugins->expects( self::once() )->method( 'has_management_record' )->willReturn( false );
		$provider = $this->wired_release_provider( release_id: 'fresh', expected_resolve_release: 1 );
		$acquire  = 0;
		$facade   = $this->prospective_facade( $provider, $plugins, release_bridge: $this->forbid_acquire_bridge( $acquire, 'Acquire must not run for a changed review.' ) );
		$result   = $this->apply_release_install( $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade ), $this->release_review( 'reviewed' ) );

		self::assertSame( 'skipped', $result['status'] );
		self::assertSame( TargetPackageReason::RELEASE_REVIEW_CHANGED->message(), $result['message'] );
		self::assertSame( 0, $acquire );
	}

	public function test_release_install_apply_binds_reviewed_release_and_reads_back_management(): void {
		$plugin        = $this->release_managed_plugin( '' );
		$state         = $this->install_state();
		$plugins       = $this->stateful_release_plugins(
			$state,
			$plugin,
			expect_adopt_once: true,
			expect_readback_once: true,
			on_adopt: static function ( Plugin $adopted ): void {
				self::assertSame( DeploymentPolicy::DISABLED, $adopted->get_deployment_policy() );
			}
		);
		$provider      = $this->wired_release_provider( expected_resolve_release: 2 );
		$acquire_calls = 0;
		$expected_fp   = self::release_fingerprint();
		$bridge        = $this->release_bridge(
			on_acquire: static function ( string $type, string $release_id, string $tag, ?string $fingerprint, string $channel ) use ( &$acquire_calls, $expected_fp ): void {
				++$acquire_calls;
				self::assertSame( 'plugin', $type );
				self::assertSame( '42', $release_id );
				self::assertSame( 'v1.2.3', $tag );
				self::assertSame( $expected_fp, $fingerprint );
				self::assertSame( 'stable', $channel );
			}
		);
		$facade        = $this->prospective_facade( $provider, $plugins, executor: $this->succeeding_executor( 'install_plugin', $state ), release_bridge: $bridge );
		$result        = $this->apply_release_install(
			$this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade, store: $this->release_store_returning() ),
			$this->release_review()
		);

		self::assertSame( 'installed', $result['status'] );
		self::assertSame( 1, $acquire_calls );
	}

	public function test_release_install_refuses_when_the_target_appears_during_fresh_inspection(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::exactly( 2 ) )->method( 'is_installed' )->with( 'example/example.php' )->willReturn( false, true );
		$plugins->expects( self::exactly( 2 ) )->method( 'has_management_record' )->with( 'example/example.php' )->willReturn( false, false );
		$provider = $this->wired_release_provider( expected_list_releases: 1, expected_resolve_release: 1 );
		$acquire  = 0;
		$facade   = $this->prospective_facade( $provider, $plugins, release_bridge: $this->forbid_acquire_bridge( $acquire, 'Acquire must not run when target appears.' ) );
		$result   = $this->apply_release_install( $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade ), $this->release_review() );

		self::assertSame( 'skipped', $result['status'] );
		self::assertSame( 'none', $result['credential_state'] );
		self::assertSame( 0, $acquire );
	}

	public function test_transferred_credential_remains_temporary_through_preview_and_fresh_release_inspection_without_persistence_on_rejection(): void {
		$plugins   = $this->stub_plugins( false );
		$blueprint = new PackageBlueprint( array( $this->release_package() ), array( $this->imported_credential() ) );
		$secrets   = $this->createMock( SecretsFile::class );
		$this->configure_temporary_credential( $secrets, expect_twice: true, assert_label: 'Imported PAT' );
		$secrets->method( 'credential_material' )->willReturnCallback(
			fn ( ProviderCode|string $provider, ?string $id ): ?array => 'temporary-id' === $id
				? $this->secret_material( 'temporary-id', source: 'temporary', provider: (string) $provider )
				: null
		);
		$secrets->expects( self::never() )->method( 'import_credentials_if_absent' );
		$provider = $this->release_provider();
		$provider->expects( self::exactly( 6 ) )->method( 'resolve_repository' )->willReturnCallback(
			function ( RepositoryLookupRequest $request ): RepositoryDescriptor {
				self::assertSame( 'temporary-id', $request->credential_id );
				return $this->descriptor( credential_id: 'temporary-id' );
			}
		);
		$provider->expects( self::exactly( 2 ) )->method( 'list_releases' )->willReturnCallback(
			function ( RepositoryReference $reference ): array {
				self::assertSame( 'temporary-id', $reference->credential_id );
				return $this->raw_candidate_list();
			}
		);
		$inspections = 0;
		$provider->expects( self::exactly( 2 ) )->method( 'resolve_release' )->willReturnCallback(
			function ( RepositoryReference $reference ) use ( &$inspections ): array {
				self::assertSame( 'temporary-id', $reference->credential_id );
				++$inspections;
				if ( 1 === $inspections ) {
					return $this->raw_resolved_release( '42', 'v1.2.3' );
				}
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
		);
		$acquire   = 0;
		$facade    = $this->prospective_facade( $provider, $plugins, release_bridge: $this->forbid_acquire_bridge( $acquire, 'Acquire must not run on inspection rejection.' ) );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade, secrets: $secrets );
		$decisions = $this->credential_decisions();

		$preview = $service->review( $blueprint, $decisions )[0];
		self::assertSame( TargetPackageReason::NONE, $preview->reason );
		self::assertSame( TargetPackageAction::INSTALL, $preview->action );
		self::assertNotNull( $preview->release_review );

		$result = $service->apply( $blueprint, 0, 'install', $decisions, null, false, true, null, $preview->release_review );
		self::assertSame( 'skipped', $result['status'] );
		self::assertSame( 'none', $result['credential_state'] );
		self::assertSame( 0, $acquire );
	}

	public function test_successful_transferred_release_install_passes_the_persistent_imported_id_to_native_install(): void {
		$state          = $this->install_state();
		$plugins        = $this->stateful_release_plugins( $state, $this->release_managed_plugin( 'persisted-id' ) );
		$blueprint      = new PackageBlueprint( array( $this->release_package() ), array( $this->imported_credential() ) );
		$transfer_state = (object) array( 'persisted' => false );
		$secrets        = $this->createMock( SecretsFile::class );
		$this->configure_temporary_credential( $secrets, expect_twice: true, assert_label: 'Imported PAT' );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static fn (): array => $transfer_state->persisted ? array( 'persisted-id' => array( 'id' => 'persisted-id' ) ) : array()
		);
		$secrets->method( 'credential_material' )->willReturnCallback(
			fn ( ProviderCode|string $provider, ?string $id ): ?array => 'gh' === (string) $provider && in_array( $id, array( 'temporary-id', 'persisted-id' ), true )
				? $this->secret_material( $id, source: 'temporary-id' === $id ? 'temporary' : 'file' )
				: null
		);
		$secrets->expects( self::once() )->method( 'import_credentials_if_absent' )->willReturnCallback(
			static function () use ( $transfer_state ): array {
				$transfer_state->persisted = true;
				return array( 'persisted-id' );
			}
		);
		$provider = $this->release_provider();
		$provider->method( 'resolve_repository' )->willReturnCallback( fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( credential_id: $request->credential_id ) );
		$provider->method( 'list_releases' )->willReturn( $this->raw_candidate_list() );
		$resolve_credentials = array();
		$provider->method( 'resolve_release' )->willReturnCallback(
			function ( RepositoryReference $reference ) use ( &$resolve_credentials ): array {
				$resolve_credentials[] = $reference->credential_id;
				return $this->raw_resolved_release( '42', 'v1.2.3' );
			}
		);
		$bridge    = $this->release_bridge(
			on_acquire: static function () use ( &$resolve_credentials ): void {
				self::assertSame( 'persisted-id', end( $resolve_credentials ) );
			}
		);
		$facade    = $this->prospective_facade( $provider, $plugins, executor: $this->succeeding_executor( 'install_plugin', $state ), release_bridge: $bridge );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade, store: $this->release_store_returning(), secrets: $secrets );
		$decisions = $this->credential_decisions();

		$preview = $service->review( $blueprint, $decisions )[0];
		self::assertSame( TargetPackageAction::INSTALL, $preview->action );
		self::assertNotNull( $preview->release_review );

		$result = $service->apply( $blueprint, 0, 'install', $decisions, null, false, true, null, $preview->release_review );
		self::assertSame( 'installed', $result['status'], $result['message'] );
		self::assertSame( 'transferred_available', $result['credential_state'] );
	}

	public function test_transferred_release_target_choice_uses_the_saved_profile_for_preview_fresh_review_and_native_install(): void {
		$state     = $this->install_state();
		$plugins   = $this->stateful_release_plugins( $state, $this->release_managed_plugin( 'saved-target-id' ) );
		$blueprint = new PackageBlueprint( array( $this->release_package() ), array( $this->imported_credential() ) );
		$secrets   = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'with_temporary_credential' );
		$secrets->expects( self::never() )->method( 'import_credentials_if_absent' );
		$secrets->method( 'credential_profiles' )->willReturn( array( 'saved-target-id' => array( 'id' => 'saved-target-id' ) ) );
		$secrets->method( 'credential_material' )->willReturnCallback(
			fn ( ProviderCode|string $provider, ?string $id ): ?array => 'gh' === (string) $provider && 'saved-target-id' === $id
				? $this->secret_material( 'saved-target-id' )
				: null
		);
		$provider = $this->release_provider();
		$provider->method( 'resolve_repository' )->willReturnCallback( fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( credential_id: $request->credential_id ) );
		$provider->expects( self::exactly( 2 ) )->method( 'list_releases' )->willReturnCallback(
			function ( RepositoryReference $reference ): array {
				self::assertSame( 'saved-target-id', $reference->credential_id );
				return $this->raw_candidate_list();
			}
		);
		$provider->expects( self::exactly( 3 ) )->method( 'resolve_release' )->willReturnCallback(
			function ( RepositoryReference $reference ): array {
				self::assertSame( 'saved-target-id', $reference->credential_id );
				return $this->raw_resolved_release( '42', 'v1.2.3' );
			}
		);
		$facade    = $this->prospective_facade( $provider, $plugins, executor: $this->succeeding_executor( 'install_plugin', $state ) );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade, store: $this->release_store_returning(), secrets: $secrets );
		$decisions = $this->credential_decisions( BlueprintCredentialAction::TARGET, 'saved-target-id' );

		$preview = $service->review( $blueprint, $decisions )[0];
		self::assertSame( TargetPackageAction::INSTALL, $preview->action );
		self::assertNotNull( $preview->release_review );

		$result = $service->apply( $blueprint, 0, 'install', $decisions, null, false, true, null, $preview->release_review );
		self::assertSame( 'installed', $result['status'], $result['message'] );
		self::assertSame( 'target_selected', $result['credential_state'] );
	}

	public function test_release_install_refuses_mismatched_authoritative_postinstall_readback(): void {
		$mismatched = $this->release_managed_plugin( '' );
		$mismatched->set_repository( new ManagedRepository( 'gh', 'owner/other', 'other-id', 'main', false, null ) );
		$state    = $this->install_state();
		$plugins  = $this->stateful_release_plugins( $state, $this->release_managed_plugin( '' ), readback: $mismatched, expect_readback_once: true );
		$provider = $this->wired_release_provider( expected_resolve_release: 2 );
		$facade   = $this->prospective_facade( $provider, $plugins, executor: $this->succeeding_executor( 'install_plugin', $state ) );
		$result   = $this->apply_release_install(
			$this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade, store: $this->release_store_returning() ),
			$this->release_review()
		);

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'none', $result['credential_state'] );
	}

	public function test_release_install_binds_and_reads_back_a_theme_management_record(): void {
		$state  = $this->install_state();
		$themes = $this->createMock( ThemeRepository::class );
		$themes->method( 'is_installed' )->with( 'example-theme' )->willReturnCallback( static fn (): bool => (bool) $state->installed );
		$themes->method( 'has_management_record' )->with( 'example-theme' )->willReturnCallback( static fn (): bool => (bool) $state->managed );
		$installed = $this->createStub( Theme::class );
		$installed->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$installed->method( 'get_identifier' )->willReturn( 'example-theme' );
		$installed->method( 'get_version' )->willReturn( '1.2.3' );
		$installed->method( 'get_display_name' )->willReturn( 'Example Theme' );
		$installed->method( 'get_provider_code' )->willReturn( 'gh' );
		$installed->method( 'get_provider_repository_id' )->willReturn( 'repository-id' );
		$installed->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', false, null ) );
		$installed->method( 'get_subdirectory' )->willReturn( null );
		$installed->method( 'get_credential_id' )->willReturn( '' );
		$installed->method( 'is_private' )->willReturn( false );
		$installed->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::DISABLED );
		$themes->method( 'installed_theme_from_stylesheet' )->with( 'example-theme' )->willReturn( $installed );
		$themes->expects( self::once() )->method( 'adopt_release' )->willReturnCallback(
			static function () use ( $state ): PackageMutationResult {
				$state->managed = true;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$themes->expects( self::once() )->method( 'booster_theme_from_stylesheet' )->with( 'example-theme' )->willReturn( $installed );
		$provider = $this->wired_release_provider( expected_resolve_release: 2 );
		$facade   = $this->prospective_facade( $provider, themes: $themes, executor: $this->succeeding_executor( 'install_theme', $state ) );
		$config   = new ManagedReleaseConfiguration( 'example-theme', 'style.css' );
		$result   = $this->apply_release_install(
			$this->service( $this->createStub( PluginRepository::class ), $themes, $provider, prospective: $facade, store: $this->release_store_returning( $config ) ),
			$this->release_review( package_root: 'example-theme', main_file: 'style.css' ),
			new BlueprintPackage( 'theme', 'example-theme', 'Example Theme', 'gh', 'repository-id', 'owner/repository', '', null, $config )
		);

		self::assertSame( 'installed', $result['status'] );
	}

	#[DataProvider( 'release_install_failure_outcomes' )]
	public function test_release_install_apply_reports_uncertain_native_outcomes_without_adoption( string $code, string $message, string $expected_status ): void {
		$state   = $this->install_state();
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static function () use ( $code, $state ): bool {
				if ( 'management_state_uncertain' === $code && (bool) $state->installed ) {
					throw new RuntimeException( 'disk unreadable' );
				}
				return (bool) $state->installed;
			}
		);
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $this->release_managed_plugin( '' ) );
		$plugins->method( 'adopt_release' )->willReturn(
			'installed_but_unmanaged' === $code
				? PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_query_failed', 'Could not adopt release.' )
				: PackageMutationResult::changed( PackageStorageOperation::INSERT )
		);
		$provider = $this->wired_release_provider();
		$facade   = $this->prospective_facade(
			$provider,
			$plugins,
			executor: $this->succeeding_executor( 'install_plugin', $state, expect_once: false ),
			lock: $this->updater_lock( 'installation_cleanup_failed' !== $code ),
			unresolved_attempt: static fn (): bool => 'operation_in_progress' === $code
		);
		$package  = $this->release_package( new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) );
		$result   = $this->apply_release_install(
			$this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade ),
			$this->release_review(),
			$package
		);

		self::assertSame( $expected_status, $result['status'] );
		self::assertStringContainsString( $message, $result['message'] );
		self::assertNotSame( 'installed', $result['status'] );
		self::assertNotSame( 'adopted', $result['status'] );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function release_install_failure_outcomes(): iterable {
		yield 'files installed but management missing' => array( 'installed_but_unmanaged', 'management was not established', 'failed' );
		yield 'management state uncertain' => array( 'management_state_uncertain', 'management state', 'failed' );
		yield 'cleanup uncertain' => array( 'installation_cleanup_failed', 'cleanup', 'failed' );
		yield 'other deployment work unresolved' => array( 'operation_in_progress', 'Another deployment is still running or needs attention. No package was installed.', 'failed' );
	}

	#[DataProvider( 'release_apply_modes' )]
	public function test_release_apply_adopts_an_installed_plugin_through_the_final_release_facade( string $mode ): void {
		$writes  = 0;
		$revoked = false;
		$plugin  = $this->wp_plugin();
		$plugins = $this->stub_plugins( true, false, $plugin );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'adopt_release' )->willReturnCallback(
			static function () use ( &$writes ): PackageMutationResult {
				++$writes;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$config   = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$store    = $this->release_store_returning( $config );
		$provider = $this->release_provider( 'https://github.com/', 'https://github.com/owner/repository', 'https://github.com/owner/repository/releases/tag/v2.0.0' );
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor( credential_id: 'profile' ) );
		$provider->method( 'list_releases' )->willReturn(
			array(
				'candidates' => array(
					$this->raw_candidate( '1', 'v2.0.0', '2.0.0', '2026-01-01T00:00:00Z', 'https://github.com/owner/repository/releases/tag/v2.0.0' ),
				),
			)
		);
		$provider->method( 'resolve_release' )->willReturn( $this->raw_resolved_release( '1', 'v2.0.0' ) );
		$bridge  = $this->release_bridge(
			on_inspect: static function () use ( &$revoked, $mode ): void {
				$revoked = 'revoked' === $mode;
			}
		);
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( ProviderCode|string $provider_code ) use ( &$revoked ): array {
				self::assertSame( 'gh', $provider_code instanceof ProviderCode ? $provider_code->value : $provider_code );
				return $revoked ? array() : array( 'profile' => array() );
			}
		);
		$secrets->method( 'credential_material' )->willReturn( $this->secret_material( 'profile', 'synthetic-preview-material' ) );
		$lock      = $this->updater_lock( 'uncertain' !== $mode );
		$guard     = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		$tracking  = $this->release_tracking_facade( $plugins, $themes, $provider, $store, $lock, $guard, $bridge );
		$service   = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, lock: $lock, guard: $guard ), store: $store, secrets: $secrets, tracking: $tracking );
		$blueprint = new PackageBlueprint( array( $this->release_package( $config ) ) );

		$item = $service->review( $blueprint, array(), array( 0 => 'profile' ) )[0];
		self::assertSame( TargetPackageReason::NONE, $item->reason );
		self::assertSame( TargetPackageAction::ADOPT, $item->action );

		if ( 'revoked' === $mode ) {
			$failure = $this->assert_throws(
				RuntimeException::class,
				static fn () => $service->apply( $blueprint, 0, 'adopt', array(), 'profile', true, true, null ),
				'The final credential verification must refuse a revoked target profile.'
			);
			self::assertStringContainsString( 'not ready for published release tracking', $failure->getMessage() );
			self::assertSame( 0, $writes );
			return;
		}

		$result = $service->apply( $blueprint, 0, 'adopt', array(), 'profile', true, true, null );
		if ( 'uncertain' === $mode ) {
			self::assertSame( 'failed', $result['status'] );
			self::assertStringContainsString( 'could not confirm whether the release was connected', $result['message'] );
			self::assertNotSame( 'adopted', $result['status'] );
			self::assertSame( 1, $writes );
			return;
		}

		self::assertSame( 'adopted', $result['status'] );
		self::assertSame( 1, $writes );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugin->get_source() );
		self::assertSame( DeploymentPolicy::DISABLED, $plugin->get_deployment_policy() );
	}

	/** @return iterable<string, array{string}> */
	public static function release_apply_modes(): iterable {
		yield 'success' => array( 'success' );
		yield 'revoked target credential' => array( 'revoked' );
		yield 'uncertain lock release' => array( 'uncertain' );
	}

	public function test_unselected_release_does_not_block_branch_and_changed_selection_is_rechecked(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::once() )->method( 'is_installed' )->willReturn( false );
		$plugins->expects( self::once() )->method( 'has_management_record' )->willReturn( false );
		$provider = $this->provider();
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$branch    = $this->package();
		$release   = new BlueprintPackage( 'plugin', 'release/release.php', 'Release', $branch->provider, $branch->provider_repository_id, $branch->repository, '', null, new ManagedReleaseConfiguration( 'release', 'release.php' ) );
		$blueprint = new PackageBlueprint( array( $branch, $release ) );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider );

		self::assertSame( 'failed', $service->apply( $blueprint, 0, 'install', array(), null, false, false, array( 0 ) )['status'] );
		self::assertSame( 'skipped', $service->apply( $blueprint, 0, 'install', array(), null, false, true, array( 0, 1 ) )['status'] );
	}

	/** @param array<int, mixed> $selection */
	#[DataProvider( 'invalid_selections' )]
	public function test_invalid_selection_refuses_before_local_or_provider_access( array $selection ): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'is_installed' );
		$provider = $this->provider();
		$provider->expects( self::never() )->method( 'resolve_repository' );

		$this->expectException( InvalidArgumentException::class );
		$this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider )->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'install', array(), null, true, true, $selection );
	}

	/** @return iterable<string, array{array<int, mixed>}> */
	public static function invalid_selections(): iterable {
		yield 'empty' => array( array() );
		yield 'missing current row' => array( array( 1 ) );
		yield 'duplicate' => array( array( 0, 0 ) );
		yield 'unknown row' => array( array( 0, 1 ) );
		yield 'negative' => array( array( 0, -1 ) );
		yield 'string' => array( array( 0, '0' ) );
		yield 'non-list' => array( array( 1 => 0 ) );
	}

	#[DataProvider( 'package_counts' )]
	public function test_sequential_apply_classifies_each_selected_package_once( int $count ): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$themes   = $this->createMock( ThemeRepository::class );
		$provider = $this->provider();
		$packages = array();
		for ( $index = 0; $index < $count; ++$index ) {
			$packages[] = $this->package( 'example-' . $index . '/example.php' );
		}
		$identifiers = array();
		$plugins->expects( self::exactly( $count ) )->method( 'is_installed' )->willReturnCallback(
			static function ( string $identifier ) use ( &$identifiers ): bool {
				$identifiers[] = $identifier;
				return false;
			}
		);
		$plugins->expects( self::exactly( $count ) )->method( 'has_management_record' )->willReturn( false );
		$themes->expects( self::never() )->method( 'is_installed' );
		$themes->expects( self::never() )->method( 'has_management_record' );
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$service   = $this->service( $plugins, $themes, $provider );
		$blueprint = new PackageBlueprint( $packages );

		foreach ( $packages as $row => $package ) {
			self::assertSame( 'failed', $service->apply( $blueprint, $row, 'install', array(), null, false, false, null )['status'] );
		}
		self::assertSame( array_map( static fn ( BlueprintPackage $package ): string => $package->identifier, $packages ), $identifiers );
	}

	/** @return iterable<string, array{int}> */
	public static function package_counts(): iterable {
		yield 'ten' => array( 10 );
		yield 'twenty' => array( 20 );
		yield 'fifty' => array( 50 );
	}

	#[DataProvider( 'invalid_rows' )]
	public function test_invalid_row_is_rejected_before_any_local_or_provider_probe( int $row ): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$themes   = $this->createMock( ThemeRepository::class );
		$provider = $this->provider();
		$plugins->expects( self::never() )->method( 'is_installed' );
		$plugins->expects( self::never() )->method( 'has_management_record' );
		$themes->expects( self::never() )->method( 'is_installed' );
		$provider->expects( self::never() )->method( 'resolve_repository' );

		$this->expectException( InvalidArgumentException::class );
		$this->service( $plugins, $themes, $provider )->apply( new PackageBlueprint( array( $this->package() ) ), $row, 'install', array(), null, true, true, null );
	}

	/** @return iterable<string, array{int}> */
	public static function invalid_rows(): iterable {
		yield 'negative' => array( -1 );
		yield 'one past end' => array( 1 );
	}

	public function test_unrelated_theme_probe_cannot_abort_or_mutate_the_selected_plugin_review(): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$themes   = $this->createMock( ThemeRepository::class );
		$provider = $this->provider();
		$plugins->expects( self::once() )->method( 'is_installed' )->willReturn( false );
		$plugins->expects( self::once() )->method( 'has_management_record' )->willReturn( false );
		$themes->expects( self::never() )->method( 'is_installed' );
		$themes->method( 'is_installed' )->willReturnCallback(
			static function (): never {
				throw PackageStorageFailure::query_failed();
			}
		);
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$blueprint = new PackageBlueprint( array( new BlueprintPackage( 'theme', 'other-theme', 'Other', 'gh', 'other-id', 'owner/other', 'main', null ), $this->package() ) );
		$result    = $this->service( $plugins, $themes, $provider )->apply( $blueprint, 1, 'adopt', array(), null, true, true, null );

		self::assertSame( 'skipped', $result['status'] );
		self::assertStringContainsString( 'changed since review', $result['message'] );
	}

	public function test_selected_database_failure_still_aborts_before_provider_access(): void {
		$plugins  = $this->createStub( PluginRepository::class );
		$provider = $this->provider();
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willThrowException( PackageStorageFailure::unsupported_database() );
		$provider->expects( self::never() )->method( 'resolve_repository' );

		$this->expectException( PackageStorageFailure::class );
		$this->expectExceptionMessage( 'database requirements' );
		$this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider )->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'install', array(), null, true, true, null );
	}

	#[DataProvider( 'early_refusals' )]
	public function test_capability_and_consent_refusals_precede_provider_access( bool $installed, bool $adopt, bool $can_install, string $status, ?bool $can_adopt = null ): void {
		$plugins  = $this->stub_plugins( $installed );
		$provider = $this->provider();
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$result = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider )->apply(
			new PackageBlueprint( array( $this->package() ) ),
			0,
			$installed ? 'adopt' : 'install',
			array(),
			null,
			$adopt,
			$can_install,
			null,
			null,
			$can_adopt
		);

		self::assertSame( $status, $result['status'] );
		self::assertSame( 'none', $result['credential_state'] );
	}

	/** @return iterable<string, array{bool, bool, bool, string, ?bool}> */
	public static function early_refusals(): iterable {
		yield 'install without capability or adoption consent' => array( false, false, false, 'failed', null );
		yield 'install without capability with adoption consent' => array( false, true, false, 'failed', null );
		yield 'adopt without capability or consent' => array( true, false, false, 'failed', null );
		yield 'adopt without capability with consent' => array( true, true, false, 'failed', null );
		yield 'adopt without consent' => array( true, false, true, 'skipped', null );
		yield 'adopt with install capability only' => array( true, true, true, 'failed', false );
		yield 'adopt without install capability even with adopt flag' => array( true, true, false, 'failed', true );
		yield 'adopt with both capabilities without consent' => array( true, false, true, 'skipped', true );
	}

	public function test_install_proceeds_without_adopt_capability_while_adopt_requires_both(): void {
		$plugins  = $this->stub_plugins( false );
		$provider = $this->provider();
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturn( $this->descriptor( 'different-id' ) );
		$result = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider )->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'install', array(), null, false, true, null, null, false );

		self::assertSame( 'skipped', $result['status'] );
	}

	public function test_failed_provider_identity_cannot_reach_package_mutation(): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$provider = $this->provider();
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->expects( self::never() )->method( 'installed_plugin_from_file' );
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturn( $this->descriptor( 'different-id' ) );
		$result = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider )->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'adopt', array(), null, true, true, null );

		self::assertSame( 'skipped', $result['status'] );
		self::assertSame( 'none', $result['credential_state'] );
	}

	#[DataProvider( 'apply_entrypoints' )]
	public function test_provider_callback_cannot_bypass_fresh_installed_target_lookup( bool $candidate ): void {
		$plugins  = $this->createMock( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->provider();
		$changed  = (object) array( 'value' => false );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->expects( self::once() )->method( 'installed_plugin_from_file' )->willReturnCallback(
			static function () use ( &$changed ): never {
				self::assertTrue( $changed->value );
				throw new RuntimeException( 'Selected target changed during provider verification.' );
			}
		);
		$plugins->expects( self::never() )->method( 'adopt' );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			function () use ( &$changed ): RepositoryDescriptor {
				$changed->value = true;
				return $this->descriptor();
			}
		);
		$service = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, lock: $this->strict_updater_lock() ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Selected target changed during provider verification.' );
		if ( $candidate ) {
			$input          = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main' );
			$review         = $service->review_candidate( $input );
			$changed->value = false;
			$service->apply_candidate( $input, $review->fingerprint );
		} else {
			$service->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'adopt', array(), null, true, true, null );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function apply_entrypoints(): iterable {
		yield 'uploaded Blueprint' => array( false );
		yield 'public adoption candidate' => array( true );
	}

	#[DataProvider( 'source_failures' )]
	public function test_post_provider_source_admission_failure_prevents_adoption( bool $unsupported ): void {
		$plugins   = $this->createMock( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$provider  = $this->provider();
		$database  = new RepositorySourceGuardDatabase();
		$lifecycle = $this->createMock( Database::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$installed = $this->createStub( Plugin::class );
		$installed->method( 'get_identifier' )->willReturn( 'example/example.php' );
		$installed->method( 'get_provider_code' )->willReturn( 'gh' );
		$installed->method( 'get_provider_repository_id' )->willReturn( 'repository-id' );
		$plugins->expects( self::once() )->method( 'installed_plugin_from_file' )->willReturn( $installed );
		$plugins->expects( self::never() )->method( 'adopt' );
		$provider->expects( self::once() )->method( 'resolve_repository' )->willReturnCallback(
			function () use ( $database ): RepositoryDescriptor {
				$database->rows[] = (object) array(
					'provider'               => 'gh',
					'provider_repository_id' => 'repository-id',
					'type'                   => 2,
					'package'                => 'release-owner',
					'source'                 => 'release_asset',
				);
				return $this->descriptor();
			}
		);
		$ready = $lifecycle->expects( self::once() )->method( 'require_ready' );
		if ( $unsupported ) {
			$ready->willThrowException( PackageStorageFailure::unsupported_database() );
		}
		$operations = $this->operations( $plugins, $themes, lock: $this->strict_updater_lock(), guard: new RepositorySourceGuard( $database, $lifecycle ) );

		$this->expectException( PackageStorageFailure::class );
		$this->expectExceptionMessage( $unsupported ? 'database requirements' : 'already supplies releases' );
		$this->service( $plugins, $themes, $provider, $operations )->apply( new PackageBlueprint( array( $this->package() ) ), 0, 'adopt', array(), null, true, true, null );
	}

	/** @return iterable<string, array{bool}> */
	public static function source_failures(): iterable {
		yield 'release owner added during provider verification' => array( false );
		yield 'database unsupported after provider verification' => array( true );
	}

	public function test_blueprint_preview_writes_nothing_while_explicit_adoption_adopts_without_fake_form_arrays(): void {
		$installed      = $this->wp_plugin();
		$adopted_writes = 0;
		$plugins        = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->with( 'example/example.php' )->willReturn( true );
		$plugins->method( 'has_management_record' )->with( 'example/example.php' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->with( 'example/example.php' )->willReturn( $installed );
		$plugins->method( 'booster_plugin_from_file' )->with( 'example/example.php' )->willReturn( $installed );
		$plugins->expects( self::once() )->method( 'adopt' )->willReturnCallback(
			static function ( Plugin $plugin ) use ( &$adopted_writes ): PackageMutationResult {
				++$adopted_writes;
				self::assertSame( 'example/example.php', $plugin->get_identifier() );
				self::assertSame( 'persisted-pat', $plugin->get_credential_id() );
				self::assertTrue( (bool) $plugin->is_private() );
				self::assertSame( DeploymentPolicy::DISABLED, $plugin->get_deployment_policy() );
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$themes                = $this->createStub( ThemeRepository::class );
		$operations            = $this->operations( $plugins, $themes, $coordinator );
		$persisted_credentials = 0;
		$secrets               = $this->createMock( SecretsFile::class );
		$this->configure_temporary_credential( $secrets );
		$secrets->method( 'credential_material' )->willReturn( $this->secret_material( 'temporary-id', source: 'temporary' ) );
		$secrets->expects( self::once() )->method( 'import_credentials_if_absent' )->willReturnCallback(
			static function () use ( &$persisted_credentials ): array {
				++$persisted_credentials;
				return array( 'persisted-pat' );
			}
		);
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturnCallback(
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( is_private: true, credential_id: $request->credential_id )
		);
		$service   = $this->service( $plugins, $themes, $provider, $operations, secrets: $secrets );
		$blueprint = new PackageBlueprint( array( $this->package() ), array( $this->imported_credential() ) );
		$decisions = $this->credential_decisions();

		// 1. Preview performs zero management, credential, or filesystem writes.
		self::assertSame( TargetPackageAction::ADOPT, $service->review( $blueprint, $decisions )[0]->action );
		self::assertSame( 0, $adopted_writes );
		self::assertSame( 0, $persisted_credentials );

		// 2. Apply without explicit adoption consent skips with zero writes.
		self::assertSame( 'skipped', $service->apply( $blueprint, 0, 'adopt', $decisions, null, false, true, null )['status'] );
		self::assertSame( 0, $adopted_writes );
		self::assertSame( 0, $persisted_credentials );

		// 3. Explicit adoption imports the credential and persists the disabled management record.
		$adopted = $service->apply( $blueprint, 0, 'adopt', $decisions, null, true, true, null );
		self::assertSame( 'adopted', $adopted['status'] );
		self::assertSame( 'transferred_available', $adopted['credential_state'] );
		self::assertSame( 1, $adopted_writes );
		self::assertSame( 1, $persisted_credentials );
	}

	public function test_previously_valid_candidate_and_blueprint_reviews_are_refused_when_target_changes(): void {
		$installed_state = true;
		$repo_id         = 'repository-id';
		$plugins         = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static function () use ( &$installed_state ): bool {
				return $installed_state;
			}
		);
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->expects( self::never() )->method( 'adopt' );
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturnCallback(
			function () use ( &$repo_id ): RepositoryDescriptor {
				return $this->descriptor( $repo_id );
			}
		);
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider );
		$candidate = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main' );

		$review = $service->review_candidate( $candidate );
		self::assertSame( PortabilityReviewResult::ADOPT, $review->action );

		// Target repository identity moves after review: apply_candidate refuses with review_changed.
		$repo_id = 'repository-id-changed';
		$applied = $service->apply_candidate( $candidate, $review->fingerprint );
		self::assertSame( PortabilityApplyResult::BLOCKED, $applied->status );
		self::assertSame( 'review_changed', $applied->reason );
		self::assertFalse( $applied->target_verified );

		// Blueprint branch review changes from adopt to install when package disappears: apply refuses.
		$repo_id   = 'repository-id';
		$blueprint = new PackageBlueprint( array( $this->package() ) );
		self::assertSame( TargetPackageAction::ADOPT, $service->review( $blueprint )[0]->action );
		$installed_state = false;
		$result          = $service->apply( $blueprint, 0, 'adopt', array(), null, true, true, null );
		self::assertSame( 'skipped', $result['status'] );
		self::assertStringContainsString( 'changed since review', $result['message'] );
	}

	public function test_blueprint_release_review_and_apply_refuse_unauthorized_actor_on_internal_facade(): void {
		$plugins  = $this->stub_plugins( false );
		$provider = $this->release_provider();
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$provider->expects( self::never() )->method( 'list_releases' );
		$provider->expects( self::never() )->method( 'resolve_release' );
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( 'install_plugin' );
		$facade    = $this->prospective_facade( $provider, $plugins, executor: $executor, can_manage: false );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider, prospective: $facade );
		$blueprint = new PackageBlueprint( array( $this->release_package() ) );

		$plan = $service->review( $blueprint );
		self::assertSame( TargetPackageAction::BLOCKED, $plan[0]->action );
		self::assertNull( $plan[0]->release_review );
		self::assertSame( 'skipped', $service->apply( $blueprint, 0, 'install', array(), null, false, true, null, $this->release_review() )['status'] );
	}

	public function test_transporter_apply_reuses_delegated_owners_records_failures_and_unconfirmed_and_skips_no_change_or_skipped(): void {
		$connection = new InMemoryActivityConnection();
		$activity   = new ActivityStore( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard                                   = array();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};
		try {
			// 1. Branch adoption through Transporter: exactly ONE package.adopt row (no duplicate).
			$plugin = $this->wp_plugin();
			$plugin->set_adoption_token( 'gh:repository-id:11111111-1111-4111-8111-111111111111' );
			$plugins = $this->stub_plugins( true, false, $plugin );
			$plugins->method( 'adopt' )->willReturn( PackageMutationResult::changed( PackageStorageOperation::INSERT ) );
			$themes     = $this->createStub( ThemeRepository::class );
			$operations = $this->operations( $plugins, $themes, activity: $activity );
			$provider   = $this->provider();
			$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
			$blueprint = new PackageBlueprint( array( $this->package() ) );
			$service   = $this->service( $plugins, $themes, $provider, $operations, activity: $activity );

			// Review/Preview writes ZERO Activity rows.
			$service->review( $blueprint );
			self::assertCount( 0, $connection->rows );

			// Skipped row (adopt unchecked) & unauthorized ($can_install = false) write ZERO Activity rows.
			self::assertSame( 'skipped', $service->apply( $blueprint, 0, 'adopt', array(), null, false, true, null )['status'] );
			self::assertSame( 'failed', $service->apply( $blueprint, 0, 'adopt', array(), null, true, false, null )['status'] );
			self::assertCount( 0, $connection->rows );

			// Selected Branch adoption writes EXACTLY ONE package.adopt row (no duplicate blueprint.apply row).
			self::assertSame( 'adopted', $service->apply( $blueprint, 0, 'adopt', array(), null, true, true, null )['status'] );
			self::assertCount( 1, $connection->rows );
			self::assertSame( 'package.adopt', $connection->rows[0]['operation'] );

			// 2. Already-managed no-change row writes ZERO Activity rows.
			$managed_service = $this->service( $this->stub_plugins( true, true, $plugin ), $themes, $provider, $operations, activity: $activity );
			self::assertSame( 'unchanged', $managed_service->apply( $blueprint, 0, 'managed', array(), null, false, true, null )['status'] );
			self::assertCount( 1, $connection->rows );

			// 3. Prospective Release install through Transporter: verified install writes ONE package.install row;
			//    post-install verification mismatch preserves lower package.install row and writes ONE distinct blueprint.apply unconfirmed row.
			$state            = $this->install_state();
			$release_plugins  = $this->stateful_release_plugins( $state, $this->wp_plugin( version: '1.2.3' ) );
			$release_provider = $this->wired_release_provider();
			$facade           = $this->prospective_facade( $release_provider, $release_plugins, executor: $this->succeeding_executor( 'install_plugin', $state, expect_once: false ), activity: $activity );
			$release_store    = $this->release_store_returning();
			$release_service  = $this->service( $release_plugins, $themes, $release_provider, prospective: $facade, store: $release_store, activity: $activity );

			self::assertSame( 'installed', $this->apply_release_install( $release_service, $this->release_review() )['status'] );
			self::assertCount( 2, $connection->rows );
			self::assertSame( 'package.install', $connection->rows[1]['operation'] );

			// Force post-delegation target_verified() mismatch (reread configuration is null).
			$state->installed = false;
			$state->managed   = false;
			$mismatch_service = $this->service( $release_plugins, $themes, $release_provider, prospective: $facade, store: $this->release_store_returning( null ), activity: $activity );
			self::assertSame( 'failed', $this->apply_release_install( $mismatch_service, $this->release_review() )['status'] );
			self::assertCount( 4, $connection->rows );
			self::assertSame( 'package.install', $connection->rows[2]['operation'] );
			self::assertSame( array( 'blueprint.apply', 'incomplete', 'blueprint.verification_unconfirmed' ), array( $connection->rows[3]['operation'], $connection->rows[3]['status'], $connection->rows[3]['stage'] ) );
			self::assertCount( 4, $heard );
			self::assertSame( array( 'blueprint.apply', 'needs_attention', 'blueprint.verification_unconfirmed' ), array( $heard[3]['operation'] ?? null, $heard[3]['status'] ?? null, $heard[3]['reason'] ?? null ) );

			// 4. Non-delegated Apply rejection (stale candidate fingerprint) records ONE blueprint.apply rejected row.
			$state->installed  = false;
			$state->managed    = false;
			$no_facade_service = $this->service( $release_plugins, $themes, $release_provider, prospective: null, store: $release_store, activity: $activity );
			$failed_apply      = $no_facade_service->apply_candidate(
				new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main' ),
				'stale-fingerprint'
			);
			self::assertSame( 'blocked', $failed_apply->status );
			self::assertSame( 'review_changed', $failed_apply->reason );
			self::assertCount( 5, $connection->rows );
			self::assertSame( array( 'blueprint.apply', 'rejected', 'review_changed' ), array( $connection->rows[4]['operation'], $connection->rows[4]['status'], $connection->rows[4]['reason'] ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		}
	}

	public function test_transporter_apply_records_post_install_reread_throws_storage_failures_pre_recorder_refusals_and_credential_only_failures(): void {
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$themes   = $this->createStub( ThemeRepository::class );
			$provider = $this->provider();
			$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
			$blueprint = new PackageBlueprint( array( $this->package() ) );

			// 1. Initial storage exception: authorized caller records blueprint.apply/apply_failed; unauthorized ($can_install=false) writes ZERO rows.
			$failing_plugins = $this->createStub( PluginRepository::class );
			$failing_plugins->method( 'is_installed' )->willThrowException( PackageStorageFailure::write_failed() );
			$storage_service = $this->service( $failing_plugins, $themes, $provider, activity: $activity );

			$this->assert_throws( PackageStorageFailure::class, static fn () => $storage_service->apply( $blueprint, 0, 'adopt', array(), null, true, false, null ) );
			self::assertCount( 0, $connection->inserted );

			$this->assert_throws( PackageStorageFailure::class, static fn () => $storage_service->apply( $blueprint, 0, 'adopt', array(), null, true, true, null ) );
			self::assertCount( 1, $connection->inserted );
			self::assertSame( 'blueprint.apply', $connection->inserted[0]['operation'] );

			// 2. Post-release-install reread throw records blueprint.verification_unconfirmed while preserving the lower package.install row.
			$state            = $this->install_state();
			$reread_plugins   = $this->stateful_release_plugins( $state, $this->wp_plugin( version: '1.2.3' ), readback_throw: new RuntimeException( 'post-install reread failed' ) );
			$release_provider = $this->wired_release_provider();
			$facade           = $this->prospective_facade( $release_provider, $reread_plugins, executor: $this->succeeding_executor( 'install_plugin', $state, expect_once: false ), activity: $activity );
			$reread_service   = $this->service( $reread_plugins, $themes, $release_provider, prospective: $facade, store: $this->release_store_returning(), activity: $activity );

			$this->assert_throws( RuntimeException::class, fn () => $this->apply_release_install( $reread_service, $this->release_review() ) );
			self::assertCount( 3, $connection->inserted );
			self::assertSame( 'package.install', $connection->inserted[1]['operation'] );
			self::assertSame( 'blueprint.apply', $connection->inserted[2]['operation'] );
			$progress = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'blueprint.verification_unconfirmed', $progress[0]['args'][0] );

			// 3. Pre-recorder adoption refusal (WP Pusher coexistence via real PackageOperationService) records blueprint.apply/apply_rejected.
			$adopt_plugins                                   = $this->stub_plugins( true, false );
			$refusal_service                                 = $this->service( $adopt_plugins, $themes, $provider, $this->operations( $adopt_plugins, $themes, activity: $activity ), activity: $activity );
			$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN );
			try {
				$this->assert_throws( RuntimeException::class, static fn () => $refusal_service->apply( $blueprint, 0, 'adopt', array(), null, true, true, null ) );
			} finally {
				$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array();
			}
			self::assertCount( 4, $connection->inserted );
			self::assertSame( 'blueprint.apply', $connection->inserted[3]['operation'] );

			// 4. Failed credential-only import with $can_install = false (authorized by separate credential authority) records blueprint.apply/credential_store_unavailable.
			$managed_plugin = $this->wp_plugin();
			$managed_plugin->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', true ) );
			$credential_bp = new PackageBlueprint(
				array( $this->package() ),
				array( $this->imported_credential( 'test-secret-value', 'Team Token', 'token' ) )
			);
			$cred_service  = $this->service(
				$this->stub_plugins( true, true, $managed_plugin ),
				$themes,
				$provider,
				secrets: new SecretsFile( null, array(), new ProviderSecretPolicyCatalog() ),
				activity: $activity
			);
			$this->assert_throws(
				LocalSecretStoreUnavailable::class,
				fn () => $cred_service->apply( $credential_bp, 0, 'managed', $this->credential_decisions(), null, false, false, null )
			);
			self::assertCount( 5, $connection->inserted );
			self::assertSame( 'blueprint.apply', $connection->inserted[4]['operation'] );

			$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
			self::assertCount( 4, $completions );
			self::assertSame( array( 'failed', 'apply_failed' ), array( $completions[0]['args'][0], $completions[0]['args'][1] ) );
			self::assertSame( array( 'succeeded', 'package_installed' ), array( $completions[1]['args'][0], $completions[1]['args'][1] ) );
			self::assertSame( array( 'rejected', 'apply_rejected' ), array( $completions[2]['args'][0], $completions[2]['args'][1] ) );
			self::assertSame( array( 'failed', 'credential_store_unavailable' ), array( $completions[3]['args'][0], $completions[3]['args'][1] ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_transporter_release_adoption_lock_release_uncertainty_writes_zero_activity_even_when_reread_config_is_null(): void {
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$plugin  = $this->wp_plugin();
			$plugins = $this->stub_plugins( true, false, $plugin );
			$plugins->method( 'adopt_release' )->willReturn( PackageMutationResult::changed( PackageStorageOperation::INSERT ) );
			$themes = $this->createStub( ThemeRepository::class );
			// Reread configuration returns null so target_verified() would fail if called before handling 'uncertain'.
			$store    = $this->release_store_returning( null );
			$provider = $this->wired_release_provider();
			$lock     = $this->updater_lock( false );
			$guard    = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
			$tracking = $this->release_tracking_facade( $plugins, $themes, $provider, $store, $lock, $guard );
			$service  = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, lock: $lock, guard: $guard, activity: $activity ), store: $store, activity: $activity, tracking: $tracking );

			$result = $service->apply( new PackageBlueprint( array( $this->release_package() ) ), 0, 'adopt', array(), null, true, true, null );

			self::assertSame( 'failed', $result['status'] );
			self::assertStringContainsString( 'could not confirm whether the release was connected', $result['message'] );
			self::assertCount( 0, $connection->inserted, 'Uncertain lock release must write ZERO Activity rows.' );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_already_managed_releases_package_supports_credential_only_recovery(): void {
		$config = new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' );
		$plugin = $this->wp_plugin();
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', '', true ) );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 1 );
		$plugins  = $this->stub_plugins( true, true, $plugin );
		$store    = $this->release_store_returning( $config );
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturnCallback(
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( is_private: true, credential_id: $request->credential_id )
		);
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'assert_managed_storage_ready' );
		$this->configure_temporary_credential( $secrets, temp_id: 'temp-id' );
		$secrets->method( 'credential_material' )->willReturn( $this->secret_material( 'temp-id', 'synthetic-secret', 'temporary' ) );
		$secrets->expects( self::once() )->method( 'import_credentials_if_absent' )->willReturn( array( 'imported-release-profile' ) );
		$themes    = $this->createStub( ThemeRepository::class );
		$service   = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes, $store ),
			new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ) ), $secrets ),
			$this->operations( $plugins, $themes ),
			$secrets,
			release_store: $store
		);
		$blueprint = new PackageBlueprint( array( $this->release_package( $config ) ), array( $this->imported_credential( 'synthetic-secret', 'Release token' ) ) );
		$decisions = $this->credential_decisions();

		$reviewed = $service->review( $blueprint, $decisions );
		self::assertSame( TargetPackageAction::MANAGED, $reviewed[0]->action );
		self::assertSame( TargetPackageReason::ALREADY_MANAGED, $reviewed[0]->reason );

		$applied = $service->apply( $blueprint, 0, 'managed', $decisions, null, false, false, null );
		self::assertSame( 'credential_available', $applied['status'] );
		self::assertSame( 'transferred_available', $applied['credential_state'] );
	}

	/** @param list<string> $active_plugins */
	#[DataProvider( 'conflicting_plugin_cases' )]
	public function test_conflicting_deployment_plugins_block_blueprint_review_and_portability_api_review_and_apply( array $active_plugins, bool $register_filter ): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => 'adopt/adopt.php' === $id || 'managed/managed.php' === $id );
		$plugins->method( 'has_management_record' )->willReturnCallback( static fn ( string $id ): bool => 'managed/managed.php' === $id );
		$managed_plugin = $this->wp_plugin( 'managed/managed.php', 'Managed' );
		$managed_plugin->set_repository( new ManagedRepository( 'gh', 'owner/managed', 'repo-managed', 'main', false ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $managed_plugin );
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/adopt', 'adopt', 'repo-adopt', false, 'main', null ) );
		$service   = $this->service( $plugins, $this->createStub( ThemeRepository::class ), $provider );
		$candidate = new PortabilityCandidate( 'plugin', 'adopt/adopt.php', 'Adopt', 'gh', 'owner/adopt', 'main' );
		$blueprint = new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'install/install.php', 'Install', 'gh', 'repo-install', 'owner/install', 'main', null ),
				new BlueprintPackage( 'plugin', 'adopt/adopt.php', 'Adopt', 'gh', 'repo-adopt', 'owner/adopt', 'main', null ),
				new BlueprintPackage( 'plugin', 'managed/managed.php', 'Managed', 'gh', 'repo-managed', 'owner/managed', 'main', null ),
			)
		);

		$ready_review = $service->review_candidate( $candidate );
		self::assertSame( PortabilityReviewResult::ADOPT, $ready_review->action );

		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = $active_plugins;
		if ( $register_filter ) {
			$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = static fn ( array $defaults ): array => $defaults + array( 'other-deploy/other-deploy.php' => 'Other Deploy' );
		}
		try {
			$reviewed = $service->review( $blueprint );
			self::assertSame( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, $reviewed[0]->reason );
			self::assertSame( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, $reviewed[1]->reason );
			self::assertSame( TargetPackageAction::MANAGED, $reviewed[2]->action );

			$blocked_review = $service->review_candidate( $candidate );
			self::assertSame( PortabilityReviewResult::BLOCKED, $blocked_review->action );
			self::assertSame( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->value, $blocked_review->reason );

			$blocked_apply = $service->apply_candidate( $candidate, $ready_review->fingerprint );
			self::assertSame( PortabilityApplyResult::BLOCKED, $blocked_apply->status );
			self::assertSame( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->value, $blocked_apply->reason );
		} finally {
			$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array();
			unset( $GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] );
		}
	}

	/** @return iterable<string, array{list<string>, bool}> */
	public static function conflicting_plugin_cases(): iterable {
		yield 'built-in WP Pusher active' => array( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ), false );
		yield 'filtered conflicting plugin active' => array( array( 'other-deploy/other-deploy.php' ), true );
	}

	public function test_review_running_out_of_time_twice_still_reaches_the_last_rows(): void {
		$now      = 0.0;
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( RepositoryLookupRequest $request ) use ( &$now ): RepositoryDescriptor {
				$now += 4.5;
				$slug = substr( $request->locator, 6 );
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, $slug, 'repo-' . $slug, false, 'main', null );
			}
		);
		$secrets   = $this->createStub( SecretsFile::class );
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$verifier  = new BlueprintRepositoryVerifier(
			new ProviderRegistry( array( $provider ) ),
			$secrets,
			static function () use ( &$now ): float {
				return $now;
			}
		);
		$service   = new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), $verifier, $this->operations( $plugins, $themes ), $secrets );
		$blueprint = new PackageBlueprint(
			array_map(
				static fn ( string $slug ): BlueprintPackage => new BlueprintPackage( 'plugin', $slug . '/' . $slug . '.php', ucfirst( $slug ), 'gh', 'repo-' . $slug, 'owner/' . $slug, 'main', null ),
				array( 'alpha', 'bravo', 'charlie', 'delta', 'echo' )
			)
		);
		$actions   = static fn ( array $items ): array => array_map( static fn ( BlueprintPlanItem $item ): string => $item->action->value, $items );

		$next  = null;
		$first = $service->review( $blueprint, array(), array(), 0, $next );
		self::assertSame( 2, $next );
		self::assertSame( array( 'install', 'install', 'blocked', 'blocked', 'blocked' ), $actions( $first ) );
		self::assertSame( TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, $first[4]->reason );

		$second = $service->review( $blueprint, array(), array(), $next, $next );
		self::assertSame( 4, $next );
		self::assertSame( array( 'blocked', 'blocked', 'install', 'install', 'blocked' ), $actions( $second ) );
		self::assertSame( TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, $second[4]->reason );

		$third = $service->review( $blueprint, array(), array(), $next, $next );
		self::assertSame( 1, $next );
		self::assertSame( array( 'install', 'blocked', 'blocked', 'blocked', 'install' ), $actions( $third ) );
		self::assertSame( 'echo/echo.php', $third[4]->package->identifier );
	}

	/**
	 * @param list<BlueprintPackage> $packages
	 * @param list<int>|null         $selected
	 * @param list<string>           $expected_identifiers
	 */
	#[DataProvider( 'theme_apply_order_cases' )]
	public function test_apply_order_places_parent_themes_before_children_without_changing_blueprint_identity( array $packages, ?array $selected, array $expected_identifiers ): void {
		$blueprint = new PackageBlueprint( $packages );
		$reversed  = new PackageBlueprint( array_reverse( $packages ) );
		self::assertSame( $blueprint->canonical_json(), $reversed->canonical_json() );
		self::assertSame( $blueprint->artifact_identity(), $reversed->artifact_identity() );
		self::assertSame(
			$expected_identifiers,
			array_map(
				static fn ( int $row ): string => $blueprint->packages[ $row ]->identifier,
				PortabilityApplicationService::apply_order( $blueprint, $selected )
			)
		);
	}

	/** @return iterable<string, array{list<BlueprintPackage>, list<int>|null, list<string>}> */
	public static function theme_apply_order_cases(): iterable {
		$pkg = static fn ( string $type, string $id, ?string $parent_theme = null ): BlueprintPackage => new BlueprintPackage(
			$type,
			$id,
			$id,
			'gh',
			'repo-' . $id,
			'owner/' . str_replace( '/', '-', $id ),
			'main',
			null,
			requirements: null === $parent_theme ? null : array(
				'basis'             => 'installed_headers',
				'observed_identity' => array(),
				'declarations'      => array( 'parent_theme' => $parent_theme ),
			)
		);

		yield 'child sorting alphabetically before parent' => array(
			array( $pkg( 'theme', 'acme-child', 'storefront' ), $pkg( 'theme', 'storefront' ) ),
			null,
			array( 'storefront', 'acme-child' ),
		);
		yield 'three-level chain preserves independent plugins and themes' => array(
			array( $pkg( 'plugin', 'alpha/alpha.php' ), $pkg( 'theme', 'a-grandchild', 'm-parent' ), $pkg( 'theme', 'b-independent' ), $pkg( 'theme', 'm-parent', 'z-grandparent' ), $pkg( 'theme', 'z-grandparent' ) ),
			null,
			array( 'alpha/alpha.php', 'b-independent', 'z-grandparent', 'm-parent', 'a-grandchild' ),
		);
		yield 'cycle terminates deterministically without blocking valid parent-child pair' => array(
			array( $pkg( 'theme', 'a-cycle', 'b-cycle' ), $pkg( 'theme', 'b-cycle', 'a-cycle' ), $pkg( 'theme', 'c-child', 'd-parent' ), $pkg( 'theme', 'd-parent' ) ),
			null,
			array( 'd-parent', 'c-child', 'a-cycle', 'b-cycle' ),
		);
		yield 'selected subset omitting parent keeps child row in order' => array(
			array( $pkg( 'theme', 'acme-child', 'storefront' ), $pkg( 'theme', 'storefront' ) ),
			array( 0 ),
			array( 'acme-child' ),
		);
	}

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $action
	 * @return T
	 */
	private function assert_throws( string $expected_class, callable $action, string $message = '' ): Throwable {
		$caught = null;
		try {
			$action();
		} catch ( AssertionFailedError $assertion_failure ) {
			throw $assertion_failure;
		} catch ( Throwable $throwable ) {
			if ( ! $throwable instanceof $expected_class ) {
				throw $throwable;
			}
			$caught = $throwable;
		}

		self::assertInstanceOf( $expected_class, $caught, '' !== $message ? $message : "Expected {$expected_class} to be thrown." );
		return $caught;
	}

	/**
	 * @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $review
	 * @return array<string, mixed>
	 */
	private function apply_release_install( PortabilityApplicationService $service, ?array $review, ?BlueprintPackage $package = null ): array {
		return $service->apply( new PackageBlueprint( array( $package ?? $this->release_package() ) ), 0, 'install', array(), null, false, true, null, $review );
	}

	private function wp_plugin( string $file = 'example/example.php', string $name = 'Example', string $version = '1.0.0' ): Plugin {
		return Plugin::from_wp_array(
			$file,
			array(
				'Name'        => $name,
				'PluginURI'   => '',
				'Version'     => $version,
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => $name,
				'AuthorName'  => '',
			)
		);
	}

	private function release_managed_plugin( string $credential_id ): Plugin {
		$plugin = $this->wp_plugin( version: '1.2.3' );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', false, $credential_id ) );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 1 );
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		return $plugin;
	}

	/** @return PluginRepository&Stub */
	private function stub_plugins( bool $installed, bool $managed = false, ?Plugin $plugin = null ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( $installed );
		$plugins->method( 'has_management_record' )->willReturn( $managed );
		if ( null !== $plugin ) {
			$plugins->method( 'installed_plugin_from_file' )->willReturn( $plugin );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $plugin );
		}
		return $plugins;
	}

	private function install_state(): stdClass {
		$state            = new stdClass();
		$state->installed = false;
		$state->managed   = false;
		return $state;
	}

	/** @param (callable(Plugin): void)|null $on_adopt */
	private function stateful_release_plugins(
		stdClass $state,
		Plugin $installed,
		?Plugin $readback = null,
		bool $expect_adopt_once = false,
		bool $expect_readback_once = false,
		?callable $on_adopt = null,
		?Throwable $readback_throw = null
	): PluginRepository {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->with( 'example/example.php' )->willReturnCallback( static fn (): bool => (bool) $state->installed );
		$plugins->method( 'has_management_record' )->with( 'example/example.php' )->willReturnCallback( static fn (): bool => (bool) $state->managed );
		$plugins->method( 'installed_plugin_from_file' )->with( 'example/example.php' )->willReturn( $installed );
		$adopt_rule = $expect_adopt_once ? $plugins->expects( self::once() )->method( 'adopt_release' ) : $plugins->method( 'adopt_release' );
		$adopt_rule->willReturnCallback(
			static function ( Plugin $adopted ) use ( $state, $on_adopt ): PackageMutationResult {
				if ( null !== $on_adopt ) {
					$on_adopt( $adopted );
				}
				$state->managed = true;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$readback_rule = $expect_readback_once
			? $plugins->expects( self::once() )->method( 'booster_plugin_from_file' )->with( 'example/example.php' )
			: $plugins->method( 'booster_plugin_from_file' );
		if ( null !== $readback_throw ) {
			$readback_rule->willThrowException( $readback_throw );
		} else {
			$readback_rule->willReturn( $readback ?? $installed );
		}
		return $plugins;
	}

	private function succeeding_executor( string $method, stdClass $state, bool $expect_once = true ): WordPressCorePackageExecutor {
		$executor = $expect_once ? $this->createMock( WordPressCorePackageExecutor::class ) : $this->createStub( WordPressCorePackageExecutor::class );
		$rule     = $expect_once ? $executor->expects( self::once() )->method( $method ) : $executor->method( $method );
		$rule->willReturnCallback(
			static function () use ( $state ): CorePackageExecutionResult {
				$state->installed = true;
				return CorePackageExecutionResult::succeeded();
			}
		);
		return $executor;
	}

	private function updater_lock( bool $release_succeeds = true ): WordPressUpdaterLock {
		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'current_token' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( $release_succeeds );
		return $lock;
	}

	private function strict_updater_lock(): WordPressUpdaterLock {
		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'test-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'test-lock' )->willReturn( true );
		return $lock;
	}

	private function release_store_returning( ?ManagedReleaseConfiguration $config = new ManagedReleaseConfiguration( 'example', 'example.php' ) ): ManagedReleaseStore {
		$store = $this->createStub( ManagedReleaseStore::class );
		$store->method( 'configuration' )->willReturn( $config );
		return $store;
	}

	/** @param SecretsFile&MockObject $secrets */
	private function configure_temporary_credential( MockObject $secrets, string $temp_id = 'temporary-id', bool $expect_twice = false, ?string $assert_label = null ): void {
		$rule = $expect_twice ? $secrets->expects( self::exactly( 2 ) )->method( 'with_temporary_credential' ) : $secrets->method( 'with_temporary_credential' );
		$rule->willReturnCallback(
			static function ( ProviderCode|string $provider, array $metadata, string $secret, callable $operation ) use ( $temp_id, $assert_label ): mixed {
				if ( null !== $assert_label ) {
					self::assertSame( 'gh', (string) $provider );
					self::assertSame( $assert_label, $metadata['label'] );
					self::assertSame( 'temporary-secret', $secret );
				}
				return $operation( $temp_id );
			}
		);
	}

	/** @return RepositoryProvider&MockObject */
	private function provider( int $archive_api_version = 1 ): RepositoryProvider {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://provider.example.test/', 'Owner', archive_api_version: $archive_api_version )
		);
		return $provider;
	}

	private function descriptor( string $identity = 'repository-id', bool $is_private = false, ?string $credential_id = null ): RepositoryDescriptor {
		return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'example', $identity, $is_private, 'main', $credential_id );
	}

	private function package( string $identifier = 'example/example.php' ): BlueprintPackage {
		return new BlueprintPackage( 'plugin', $identifier, 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null );
	}

	private function release_package( ?ManagedReleaseConfiguration $config = null ): BlueprintPackage {
		return new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', '', null, $config ?? new ManagedReleaseConfiguration( 'example', 'example.php' ) );
	}

	private function imported_credential( string $secret = 'temporary-secret', string $label = 'Imported PAT', string $kind = 'classic' ): BlueprintCredential {
		return new BlueprintCredential(
			'gh',
			$label,
			$kind,
			array(),
			$secret,
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			)
		);
	}

	/** @return array<int, array{action: BlueprintCredentialAction, target_id: ?string}> */
	private function credential_decisions( BlueprintCredentialAction $action = BlueprintCredentialAction::IMPORT, ?string $target_id = null ): array {
		return array(
			0 => array(
				'action'    => $action,
				'target_id' => $target_id,
			),
		);
	}

	/** @return array{id: string, provider: string, source: string, kind: string, secret: string} */
	private function secret_material( string $id, string $secret = 'temporary-secret', string $source = 'file', string $kind = 'classic', string $provider = 'gh' ): array {
		return array(
			'id'       => $id,
			'provider' => $provider,
			'source'   => $source,
			'kind'     => $kind,
			'secret'   => $secret,
		);
	}

	/** @return RepositoryProvider&MockObject */
	private function release_provider( string $homepage = 'https://provider.example.test/', string $update_uri = 'https://provider.example.test/owner/repository', string $details_url = 'https://provider.example.test/owner/repository/releases/tag/v1.2.3' ): RepositoryProvider {
		$provider = $this->createMockForIntersectionOfInterfaces( array( RepositoryProvider::class, RepositoryReleaseSupport::class ) );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', $homepage, 'Owner' ) );
		$provider->method( 'expected_update_uri' )->willReturn( $update_uri );
		$provider->method( 'release_details_url' )->willReturn( $details_url );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		return $provider;
	}

	/** @return RepositoryProvider&MockObject */
	private function wired_release_provider( string $release_id = '42', ?int $expected_list_releases = null, ?int $expected_resolve_release = null ): RepositoryProvider {
		$provider = $this->release_provider();
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$list_rule = null !== $expected_list_releases
			? $provider->expects( self::exactly( $expected_list_releases ) )->method( 'list_releases' )
			: $provider->method( 'list_releases' );
		$list_rule->willReturn( $this->raw_candidate_list( $release_id ) );
		$resolve_rule = null !== $expected_resolve_release
			? $provider->expects( self::exactly( $expected_resolve_release ) )->method( 'resolve_release' )
			: $provider->method( 'resolve_release' );
		$resolve_rule->willReturn( $this->raw_resolved_release( $release_id, 'v1.2.3' ) );
		return $provider;
	}

	private function forbid_acquire_bridge( int &$acquire_calls, string $message ): ManagedReleaseSourceBridge {
		return $this->release_bridge(
			on_acquire: static function () use ( &$acquire_calls, $message ): never {
				++$acquire_calls;
				throw new RuntimeException( $message );
			}
		);
	}

	/**
	 * @param (callable(string, string, string, string): void)|null          $on_inspect
	 * @param (callable(string, string, string, ?string, string): void)|null $on_acquire
	 */
	private function release_bridge( ?callable $on_inspect = null, ?callable $on_acquire = null ): ManagedReleaseSourceBridge {
		$inspect_override = null === $on_inspect ? null : static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, array $context, mixed $raw ) use ( $on_inspect ): array {
			unset( $provider_code, $locator );
			if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
				return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete', 'resolve' );
			}
			$on_inspect( $target_type, $release_id, $tag, $channel );

			return array(
				'ok'             => true,
				'code'           => 'release_inspected',
				'value'          => FakeProtocol13ReleaseBridge::inspection_facts( $context, $raw ),
				'retry_after'    => null,
				'cleanup_status' => 'complete',
			);
		};
		$acquire_override = null === $on_acquire ? null : static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, ?string $expected_fingerprint, array $context, mixed $raw ) use ( $on_acquire ): array {
			unset( $provider_code, $locator );
			if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
				return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete', 'resolve' );
			}
			$on_acquire( $target_type, $release_id, $tag, $expected_fingerprint, $channel );
			$facts = FakeProtocol13ReleaseBridge::inspection_facts( $context, $raw );
			$path  = tempnam( sys_get_temp_dir(), 'ran-booster-bp-release-' );
			self::assertIsString( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only synthetic release archive fixture.
			file_put_contents( $path, self::FAKE_ARCHIVE_BYTES );
			$custody = TestReleaseArtifactCustody::from_path( $path, str_repeat( 'c', 40 ), (string) $facts['version'] );

			return array(
				'ok'             => true,
				'code'           => 'release_acquired',
				'value'          => array(
					'inspection' => $facts,
					'artifact'   => $custody,
				),
				'retry_after'    => null,
				'cleanup_status' => 'retained',
			);
		};

		return ( new FakeProtocol13ReleaseBridge( inspect_override: $inspect_override, acquire_override: $acquire_override ) )->bridge();
	}

	/** @return array<string, mixed> */
	private function raw_candidate( string $release_id, string $tag = 'v1.2.3', string $version = '1.2.3', string $published_at = '2026-08-17T12:00:00Z', ?string $details_url = null ): array {
		return array(
			'release_identity'      => $release_id,
			'tag'                   => $tag,
			'version'               => $version,
			'prerelease'            => false,
			'publication_immutable' => true,
			'published_at'          => $published_at,
			'details_url'           => $details_url ?? 'https://provider.example.test/owner/repository/releases/tag/' . rawurlencode( $tag ),
			'expected_asset_names'  => array( 'example.zip' ),
		);
	}

	/** @return array{candidates: list<array<string, mixed>>} */
	private function raw_candidate_list( string $release_id = '42' ): array {
		return array( 'candidates' => array( $this->raw_candidate( $release_id ) ) );
	}

	/** @return array<string, mixed> */
	private function raw_resolved_release( string $release_id, string $tag ): array {
		return array(
			'repository_identity' => 'repository-id',
			'release_identity'    => $release_id,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => false,
			'details_url'         => 'https://provider.example.test/owner/repository/releases/tag/' . rawurlencode( $tag ),
			'commit_identity'     => str_repeat( 'c', 40 ),
			'artifact_filename'   => 'example.zip',
			'artifact_identity'   => 'asset-42',
			'artifact_size'       => strlen( self::FAKE_ARCHIVE_BYTES ),
			'artifact_sha256'     => hash( 'sha256', self::FAKE_ARCHIVE_BYTES ),
			'assurance_facts'     => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => true,
				'publication_immutable'         => true,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			'download'            => array(
				'url'             => 'https://provider.example.test/owner/repository/releases/download/' . rawurlencode( $tag ) . '/example.zip',
				'allowed_origins' => array( 'https://provider.example.test' ),
			),
		);
	}

	/** @param (callable(string, string): bool)|null $unresolved_attempt */
	private function prospective_facade(
		RepositoryProvider $provider,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?WordPressCorePackageExecutor $executor = null,
		?WordPressUpdaterLock $lock = null,
		?callable $unresolved_attempt = null,
		?ActivityStore $activity = null,
		?ManagedReleaseSourceBridge $release_bridge = null,
		bool $can_manage = true
	): NativeProspectiveReleaseFacade {
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor ?? $this->createStub( WordPressCorePackageExecutor::class ),
			$plugins ?? $this->createStub( PluginRepository::class ),
			$themes ?? $this->createStub( ThemeRepository::class ),
			$lock ?? $this->updater_lock(),
			$registry,
			can_manage: static fn (): bool => $can_manage,
			current_user_id: static fn (): int => 7,
			source_guard: new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			unresolved_attempt: $unresolved_attempt ?? static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			activity: $activity,
			release_bridge: $release_bridge ?? $this->release_bridge()
		);
	}

	private function release_tracking_facade(
		PluginRepository $plugins,
		ThemeRepository $themes,
		RepositoryProvider $provider,
		ManagedReleaseStore $store,
		WordPressUpdaterLock $lock,
		RepositorySourceGuard $guard,
		?ManagedReleaseSourceBridge $bridge = null
	): NativeReleaseTrackingFacade {
		$bridge  ??= $this->release_bridge();
		$registry  = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, release_bridge: $bridge );

		return new NativeReleaseTrackingFacade( $plugins, $themes, $store, $registrar, $lock, $registry, metadata_eligible: static fn (): bool => true, source_guard: $guard, release_bridge: $bridge );
	}

	private static function release_fingerprint( string $tag = 'v1.2.3' ): string {
		return 'v2:' . hash( 'sha256', $tag . '|' . hash( 'sha256', self::FAKE_ARCHIVE_BYTES ) );
	}

	/** @return array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string} */
	private function release_review( string $release_id = '42', string $package_root = 'example', string $main_file = 'example.php' ): array {
		return array(
			'release_id'   => $release_id,
			'tag'          => 'v1.2.3',
			'version'      => '1.2.3',
			'channel'      => 'stable',
			'fingerprint'  => self::release_fingerprint(),
			'package_root' => $package_root,
			'main_file'    => $main_file,
		);
	}

	private function operations(
		PluginRepository $plugins,
		ThemeRepository $themes,
		?DeploymentCoordinator $deployments = null,
		?WordPressUpdaterLock $lock = null,
		?RepositorySourceGuard $guard = null,
		?ActivityStore $activity = null
	): PackageOperationService {
		$lock ??= $this->updater_lock();

		return new PackageOperationService(
			$plugins,
			$themes,
			$deployments ?? $this->createStub( DeploymentCoordinator::class ),
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock,
			$guard ?? new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			$activity
		);
	}

	private function service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		RepositoryProvider $provider,
		?PackageOperationService $operations = null,
		?NativeProspectiveReleaseFacade $prospective = null,
		?ManagedReleaseStore $store = null,
		?SecretsFile $secrets = null,
		?ActivityStore $activity = null,
		?NativeReleaseTrackingFacade $tracking = null
	): PortabilityApplicationService {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$secrets  = $secrets ?? new SecretsFile( null, array(), $catalog );

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			$operations ?? $this->operations( $plugins, $themes, activity: $activity ),
			$secrets,
			$tracking,
			$store ?? new ManagedReleaseStore(),
			$prospective,
			activity: $activity
		);
	}
}
