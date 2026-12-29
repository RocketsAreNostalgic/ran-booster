<?php
/**
 * Behavioral tests for PortabilityApplicationService review, apply, release, credential, and activity flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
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
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\FakeProtocol13ReleaseSession;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Throwable;
use WP_Theme;

require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Runtime/RuntimeSupportWordPressFunctions.php';
require_once __DIR__ . '/WpPusherCoexistenceWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositorySourceGuardDatabase.php';
require_once __DIR__ . '/../Support/WpThemeStub.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
// Load the elected ReleaseVersion contract so ReleaseTrackingReadService::release_adoption_ready() matches runtime behavior when this file runs standalone.
require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';

/**
 * Verifies Transporter blueprint review, apply, credential transfer, release tracking, and activity recording.
 */
final class PortabilityApplicationServiceTest extends TestCase {

	use AssertsExceptions;
	use TempDirectoryTrait;

	private const FAKE_ARCHIVE_BYTES = 'fake-protocol-13-archive';

	#[Before]
	#[After]
	protected function reset_portability_globals(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins']         = array();
		$GLOBALS['ran_booster_wp_pusher_network_plugins']        = array();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
		unset(
			$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_fired'],
			$GLOBALS['ran_booster_wp_theme_stub_data']
		);
	}

	public function test_each_service_preview_owns_one_observation_lifetime(): void {
		$service   = $this->service( $this->plugins( false ), provider: $this->provider( resolves: 2 ) );
		$blueprint = $this->blueprint( ...array_map( fn ( int $row ): BlueprintPackage => $this->package( 'example-' . $row . '/example.php' ), range( 0, 127 ) ) );

		foreach ( array( $service->review( $blueprint ), $service->review( $blueprint ) ) as $pass => $review ) {
			self::assertCount( 128, $review, 'pass ' . $pass );
			foreach ( $review as $item ) {
				self::assertSame( TargetPackageAction::INSTALL, $item->action, $pass . ':' . $item->package->identifier );
			}
		}
	}

	public function test_new_format_fields_cannot_be_ignored_by_branch_application(): void {
		$service   = $this->service( $this->plugins( true, installed_calls: 4, managed_calls: 4 ), $this->never_probed_themes(), $this->provider( resolves: 1 ) );
		$blueprint = $this->blueprint( $this->release_package() );

		self::assertSame( 'none', $service->review( $blueprint )[0]->reason->value );
		foreach ( array( 'install', 'managed', 'blocked' ) as $forged_action ) {
			$this->assert_row_result( $this->apply_row( $service, $blueprint, $forged_action, adopt: true ), 'skipped', label: $forged_action );
		}
	}

	public function test_selected_initial_target_appearing_after_review_never_becomes_adoption(): void {
		$service   = $this->service( $this->plugins( array( false, true ), installed_calls: 2 ), provider: $this->provider( resolves: 0 ) );
		$blueprint = $this->blueprint( $this->package( commit: str_repeat( 'a', 40 ) ) );

		$service->review( $blueprint );
		$this->assert_row_result( $this->apply_row( $service, $blueprint, adopt: true ), 'skipped' );
	}

	#[DataProvider( 'unsupported_initial_identifiers' )]
	public function test_selected_initial_identity_refuses_before_provider_work( string $identifier, string $expected_reason ): void {
		$service   = $this->service( provider: $this->provider( resolves: 0 ) );
		$blueprint = $this->blueprint( $this->package( $identifier, commit: str_repeat( 'a', 40 ) ) );

		self::assertSame( $expected_reason, $service->review( $blueprint )[0]->reason->value );
		$this->assert_row_result( $this->apply_row( $service, $blueprint ), 'skipped' );
	}

	/** @return iterable<string, array{string, string}> */
	public static function unsupported_initial_identifiers(): iterable {
		yield 'single file' => array( 'example.php', 'unsupported_package_layout' );
		yield 'nested main file' => array( 'example/includes/main.php', 'unsupported_package_layout' );
		yield 'unsupported root' => array( 'Example/main.php', 'package_folder_mismatch' );
		yield 'too long for producer' => array( 'example/' . str_repeat( 'a', 180 ) . '.php', 'unsupported_blueprint_operation' );
	}

	#[DataProvider( 'selected_initial_packages' )]
	public function test_selected_initial_install_uses_exact_domain_intent_or_refuses_unsupported_runtime( string $type, string $provider_code, int $commit_length ): void {
		self::assertTrue( class_exists( BranchDeploymentRunner::class ) );
		$capable     = 'gh' !== $provider_code || 40 === $commit_length;
		$plugins     = $this->createStub( PluginRepository::class );
		$themes      = $this->createStub( ThemeRepository::class );
		$identifier  = 'plugin' === $type ? 'example/example.php' : 'example';
		$commit      = str_repeat( 'a', $commit_length );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( $this->invocation( $capable ? 1 : 0 ) )->method( 'execute_manual' )->willReturnCallback(
			static function ( PackageOperation $operation ) use ( $identifier, $commit ): array {
				self::assertSame( array( $commit, $identifier, 'main', 'packages/example', DeploymentPolicy::DISABLED ), array( $operation->selected_commit, $operation->expected_identifier, $operation->branch, $operation->subdirectory, $operation->deployment_policy ) );
				return array(
					'status'         => 'failed',
					'correlation_id' => str_repeat( 'b', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE,
				);
			}
		);
		$service   = $this->service( $plugins, $themes, $this->provider( 2, $provider_code, resolves: $capable ? 2 : 0 ), $this->operations( $plugins, $themes, $coordinator ) );
		$package   = $this->package( $identifier, $type, $provider_code, subdirectory: 'packages/example', commit: $commit );
		$blueprint = $this->blueprint( $package );

		self::assertSame( $capable ? 'install' : 'blocked', $service->review( $blueprint )[0]->action->value );
		$this->assert_row_result( $this->apply_row( $service, $blueprint ), $capable ? 'failed' : 'skipped' );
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
		$plugins     = $this->createStub( PluginRepository::class );
		$themes      = $this->createStub( ThemeRepository::class );
		$reference   = str_repeat( 'b', 32 );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturn(
			array(
				'status'         => 'failed',
				'outcome_code'   => $code,
				'correlation_id' => $reference,
			)
		);
		$service = $this->service( $plugins, $themes, $this->provider( resolves: true ), $this->operations( $plugins, $themes, $coordinator ) );

		$this->assert_row_result( $this->apply_row( $service, $this->blueprint() ), $status, message: $message . ' Activity ID: ' . $reference . '.' );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function branch_install_refusals(): iterable {
		yield 'source paused' => array( 'source_paused', 'skipped', 'Updates are paused by a site setting.' );
		yield 'provider unavailable' => array( 'provider_unavailable', 'failed', 'The Git provider could not be reached or returned an invalid response. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, confirm the provider is reachable, then retry.' );
	}

	public function test_a_paused_site_skips_a_branch_blueprint_package_before_installing(): void {
		$plugins     = $this->createStub( PluginRepository::class );
		$themes      = $this->createStub( ThemeRepository::class );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$service   = $this->service( $plugins, $themes, $this->provider( 2, resolves: true ), $this->operations( $plugins, $themes, $coordinator ) );
		$blueprint = $this->blueprint( $this->package( commit: str_repeat( 'a', 40 ) ) );

		self::assertSame( 'install', $service->review( $blueprint )[0]->action->value );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		$this->assert_row_result( $this->apply_row( $service, $blueprint ), 'skipped', message: 'Updates are paused by a site setting.' );
	}

	#[DataProvider( 'branch_release_conflict_cases' )]
	public function test_selected_repository_conflict_checks_selected_subset_before_probes( bool $conflict_first ): void {
		$probes    = $conflict_first ? 0 : 1;
		$branch    = $this->package();
		$release   = new BlueprintPackage( 'plugin', 'release/release.php', 'Release', $branch->provider, $branch->provider_repository_id, $branch->repository, '', null, new ManagedReleaseConfiguration( 'release', 'release.php' ) );
		$blueprint = $this->blueprint( $branch, $release );
		$service   = $this->service( $this->plugins( false, installed_calls: $probes, managed_calls: $probes ), $this->never_probed_themes(), $this->provider( resolves: 0 ) );

		if ( $conflict_first ) {
			$this->assert_row_result( $this->apply_row( $service, $blueprint, adopt: true, selected_rows: array( 0, 1 ) ), 'skipped', message_contains: 'selected packages conflict' );
			return;
		}

		$this->assert_row_result( $this->apply_row( $service, $blueprint, can_install: false, selected_rows: array( 0 ) ), 'failed' );
		$this->assert_row_result( $this->apply_row( $service, $blueprint, selected_rows: array( 0, 1 ) ), 'skipped' );
	}

	/** @return iterable<string, array{bool}> */
	public static function branch_release_conflict_cases(): iterable {
		yield 'conflicting selection refuses before local or provider probe' => array( true );
		yield 'unselected release does not block branch until added to selection' => array( false );
	}

	public function test_release_preview_verifies_repository_without_claiming_apply_time_readiness(): void {
		$plugins = $this->plugins( true, installed_calls: 1, managed_calls: 1, expected_file: 'example/example.php' );
		$result  = $this->service( $plugins, provider: $this->provider( resolves: 1 ) )->review( $this->blueprint( $this->release_package() ) )[0];

		self::assertSame( array( TargetPackageAction::ADOPT, TargetPackageReason::NONE ), array( $result->action, $result->reason ) );
	}

	#[DataProvider( 'release_preview_candidate_cases' )]
	public function test_release_install_preview_inspects_only_first_candidate( bool $first_fails ): void {
		$plugins  = $this->plugins( false, installed_calls: 1, managed_calls: 1, expected_file: 'example/example.php' );
		$provider = $this->release_provider();
		$provider->expects( self::exactly( 3 ) )->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$provider->expects( self::once() )->method( 'list_releases' )->willReturnCallback(
			function ( RepositoryReference $reference ) use ( $first_fails ): array {
				self::assertSame( array( 'owner/repository', 'repository-id', null, false ), array( $reference->locator, $reference->provider_repository_id, $reference->credential_id, $reference->private ) );
				return array(
					'candidates' => $first_fails
						? array( $this->raw_candidate( 'first' ), $this->raw_candidate( 'second', 'v1.2.2', '1.2.2', '2026-08-16T12:00:00Z' ) )
						: array( $this->raw_candidate( '42' ) ),
				);
			}
		);
		$provider->expects( self::once() )->method( 'resolve_release' )->willReturnCallback(
			function ( RepositoryReference $reference, string $release_id, ?string $tag ) use ( $first_fails ): array {
				self::assertSame( 'repository-id', $reference->provider_repository_id );
				if ( $first_fails ) {
					self::assertSame( 'first', $release_id );
					throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
				}
				self::assertSame( array( '42', 'v1.2.3' ), array( $release_id, $tag ) );
				return $this->raw_resolved_release( $release_id, (string) $tag );
			}
		);
		$bridge = $first_fails ? null : $this->release_bridge(
			on_inspect: static fn ( string $type, string $release_id, string $tag, string $channel ) => self::assertSame( array( 'plugin', '42', 'v1.2.3', 'stable' ), array( $type, $release_id, $tag, $channel ) )
		);
		$result = $this->service( $plugins, provider: $provider, prospective: $this->prospective_facade( $provider, $plugins, release_bridge: $bridge ) )->review( $this->blueprint( $this->release_package() ) )[0];

		self::assertSame(
			$first_fails ? array( TargetPackageAction::BLOCKED, TargetPackageReason::RELEASE_UNAVAILABLE ) : array( TargetPackageAction::INSTALL, TargetPackageReason::NONE ),
			array( $result->action, $result->reason )
		);
		if ( ! $first_fails ) {
			self::assertSame( self::release_review(), $result->release_review );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function release_preview_candidate_cases(): iterable {
		yield 'enriches first exact candidate' => array( false );
		yield 'stops after first inspection fails' => array( true );
	}

	/** @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $review */
	#[DataProvider( 'invalid_release_reviews' )]
	public function test_release_install_apply_refuses_missing_or_legacy_review_tuple_before_provider_or_credential_work( ?array $review ): void {
		$result = $this->apply_release_install( $this->service( $this->plugins( false ), provider: $this->provider( resolves: 0 ) ), $review );

		$this->assert_row_result( $result, 'skipped', message: TargetPackageReason::RELEASE_REVIEW_CHANGED->message() );
	}

	/** @return iterable<string, array{array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null}> */
	public static function invalid_release_reviews(): iterable {
		yield 'missing review tuple' => array( null );
		yield 'legacy unprefixed fingerprint' => array( array_replace( self::release_review(), array( 'fingerprint' => str_repeat( 'a', 64 ) ) ) );
	}

	#[DataProvider( 'release_install_pre_acquire_refusals' )]
	public function test_release_install_apply_refuses_stale_review_or_late_target_without_acquiring( bool $target_appears ): void {
		$plugins  = $this->plugins( $target_appears ? array( false, true ) : false, installed_calls: $target_appears ? 2 : 1, managed_calls: $target_appears ? 2 : 1, expected_file: 'example/example.php' );
		$provider = $this->wired_release_provider( $target_appears ? '42' : 'fresh', $target_appears ? 1 : null, 1 );
		$acquire  = 0;
		$facade   = $this->prospective_facade( $provider, $plugins, release_bridge: $this->forbid_acquire_bridge( $acquire, 'Acquire must not run for a refused release install.' ) );
		$result   = $this->apply_release_install( $this->service( $plugins, provider: $provider, prospective: $facade ), self::release_review( $target_appears ? '42' : 'reviewed' ) );

		$this->assert_row_result( $result, 'skipped', 'none', message: $target_appears ? null : TargetPackageReason::RELEASE_REVIEW_CHANGED->message() );
		self::assertSame( 0, $acquire );
	}

	/** @return iterable<string, array{bool}> */
	public static function release_install_pre_acquire_refusals(): iterable {
		yield 'changed fresh review' => array( false );
		yield 'target appears during fresh inspection' => array( true );
	}

	#[DataProvider( 'release_install_plugin_readback_cases' )]
	public function test_release_install_apply_binds_reviewed_release_and_verifies_authoritative_readback( bool $mismatch ): void {
		$state         = $this->install_state();
		$plugins       = $this->stateful_release_plugins(
			$state,
			$this->managed_plugin( version: '1.2.3', credential_id: '', source: PackageSource::RELEASE_ASSET ),
			readback: $mismatch ? $this->managed_plugin( version: '1.2.3', locator: 'owner/other', repo_id: 'other-id', source: PackageSource::RELEASE_ASSET ) : null,
			expect_adopt_once: ! $mismatch,
			expect_readback_once: true,
			on_adopt: static fn ( Plugin $adopted ) => self::assertSame( DeploymentPolicy::DISABLED, $adopted->get_deployment_policy() )
		);
		$acquire_calls = 0;
		$expected_fp   = self::release_fingerprint();
		$bridge        = $mismatch ? null : $this->release_bridge(
			on_acquire: static function ( string $type, string $release_id, string $tag, ?string $fingerprint, string $channel ) use ( &$acquire_calls, $expected_fp ): void {
				++$acquire_calls;
				self::assertSame( array( 'plugin', '42', 'v1.2.3', $expected_fp, 'stable' ), array( $type, $release_id, $tag, $fingerprint, $channel ) );
			}
		);
		$provider      = $this->wired_release_provider( expected_resolve_release: 2 );
		$facade        = $this->prospective_facade( $provider, $plugins, executor: $this->succeeding_executor( 'install_plugin', $state ), release_bridge: $bridge );
		$result        = $this->apply_release_install( $this->service( $plugins, provider: $provider, prospective: $facade, store: $this->release_store_returning() ), self::release_review() );

		$this->assert_row_result( $result, $mismatch ? 'failed' : 'installed', 'none' );
		if ( ! $mismatch ) {
			self::assertSame( 1, $acquire_calls );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function release_install_plugin_readback_cases(): iterable {
		yield 'matching readback establishes disabled management' => array( false );
		yield 'mismatched authoritative readback fails' => array( true );
	}

	#[DataProvider( 'transferred_release_credential_cases' )]
	public function test_transferred_release_install_credential_lifecycle(
		BlueprintCredentialAction $action,
		?string $target_id,
		bool $reject_fresh,
		bool $persist_import,
		?string $expected_lookup_id,
		?int $resolve_count,
		string $expected_status,
		string $expected_credential_state
	): void {
		$state               = $this->install_state();
		$persisted_id        = $target_id ?? 'persisted-id';
		$plugins             = $reject_fresh ? $this->plugins( false ) : $this->stateful_release_plugins( $state, $this->managed_plugin( version: '1.2.3', credential_id: $persisted_id, source: PackageSource::RELEASE_ASSET ) );
		$blueprint           = new PackageBlueprint( array( $this->release_package() ), array( $this->imported_credential() ) );
		$persisted           = BlueprintCredentialAction::TARGET === $action;
		$allowed_ids         = $persisted ? array( $persisted_id ) : ( $reject_fresh ? array( 'temporary-id' ) : array( 'temporary-id', 'persisted-id' ) );
		$secrets             = $this->createMock( SecretsFile::class );
		$acquire_calls       = 0;
		$resolve_credentials = array();

		if ( BlueprintCredentialAction::IMPORT === $action ) {
			$this->configure_temporary_credential( $secrets, expect_twice: true, assert_label: 'Imported PAT' );
		} else {
			$secrets->expects( self::never() )->method( 'with_temporary_credential' );
		}
		$secrets->expects( $this->invocation( $persist_import ? 1 : 0 ) )->method( 'import_credentials_if_absent' )->willReturnCallback(
			static function () use ( &$persisted ): array {
				$persisted = true;
				return array( 'persisted-id' );
			}
		);
		$secrets->method( 'credential_profiles' )->willReturnCallback( static fn (): array => $persisted ? array( $persisted_id => array( 'id' => $persisted_id ) ) : array() );
		$secrets->method( 'credential_material' )->willReturnCallback(
			fn ( ProviderCode|string $provider, ?string $id ): ?array => ( $reject_fresh || 'gh' === (string) $provider ) && in_array( $id, $allowed_ids, true )
				? $this->secret_material( $id, source: 'temporary-id' === $id ? 'temporary' : 'file', provider: (string) $provider )
				: null
		);

		$provider  = $this->release_provider();
		$assert_id = static function ( ?string $actual ) use ( $expected_lookup_id ): void {
			if ( null !== $expected_lookup_id ) {
				self::assertSame( $expected_lookup_id, $actual );
			}
		};
		$provider->expects( $this->invocation( $reject_fresh ? 6 : null ) )->method( 'resolve_repository' )->willReturnCallback(
			function ( RepositoryLookupRequest $request ) use ( $reject_fresh, $assert_id ): RepositoryDescriptor {
				if ( $reject_fresh ) {
					$assert_id( $request->credential_id );
				}
				return $this->descriptor( credential_id: $request->credential_id );
			}
		);
		$provider->expects( $this->invocation( null !== $expected_lookup_id ? 2 : null ) )->method( 'list_releases' )->willReturnCallback(
			function ( RepositoryReference $reference ) use ( $assert_id ): array {
				$assert_id( $reference->credential_id );
				return array( 'candidates' => array( $this->raw_candidate( '42' ) ) );
			}
		);
		$inspections = 0;
		$provider->expects( $this->invocation( $resolve_count ) )->method( 'resolve_release' )->willReturnCallback(
			function ( RepositoryReference $reference ) use ( $reject_fresh, $assert_id, &$inspections, &$resolve_credentials ): array {
				$resolve_credentials[] = $reference->credential_id;
				$assert_id( $reference->credential_id );
				if ( $reject_fresh && 2 === ++$inspections ) {
					throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
				}
				return $this->raw_resolved_release( '42', 'v1.2.3' );
			}
		);
		$bridge = match ( true ) {
			$reject_fresh   => $this->forbid_acquire_bridge( $acquire_calls, 'Acquire must not run on inspection rejection.' ),
			$persist_import => $this->release_bridge(
				on_acquire: static function () use ( &$resolve_credentials ): void {
					self::assertSame( 'persisted-id', end( $resolve_credentials ) );
				}
			),
			default         => null,
		};
		$facade    = $this->prospective_facade( $provider, $plugins, executor: $reject_fresh ? null : $this->succeeding_executor( 'install_plugin', $state ), release_bridge: $bridge );
		$service   = $this->service( $plugins, provider: $provider, prospective: $facade, store: $reject_fresh ? null : $this->release_store_returning(), secrets: $secrets );
		$decisions = $this->credential_decisions( $action, $target_id );

		$preview = $service->review( $blueprint, $decisions )[0];
		self::assertSame( array( TargetPackageReason::NONE, TargetPackageAction::INSTALL ), array( $preview->reason, $preview->action ) );
		self::assertNotNull( $preview->release_review );

		$result = $this->apply_row( $service, $blueprint, credential_decisions: $decisions, release_review: $preview->release_review );
		$this->assert_row_result( $result, $expected_status, $expected_credential_state, label: $result['message'] );
		if ( $reject_fresh ) {
			self::assertSame( 0, $acquire_calls );
		}
	}

	/** @return iterable<string, array{BlueprintCredentialAction, ?string, bool, bool, ?string, ?int, string, string}> */
	public static function transferred_release_credential_cases(): iterable {
		yield 'import rejected on fresh inspection' => array( BlueprintCredentialAction::IMPORT, null, true, false, 'temporary-id', 2, 'skipped', 'none' );
		yield 'import persists before native install' => array( BlueprintCredentialAction::IMPORT, null, false, true, null, null, 'installed', 'transferred_available' );
		yield 'target choice reuses saved profile' => array( BlueprintCredentialAction::TARGET, 'saved-target-id', false, false, 'saved-target-id', 3, 'installed', 'target_selected' );
	}

	public function test_release_install_binds_and_reads_back_a_theme_management_record(): void {
		$GLOBALS['ran_booster_wp_theme_stub_data'] = array(
			'example-theme' => array(
				'headers' => array(
					'Name'    => 'Example Theme',
					'Version' => '1.2.3',
				),
			),
		);
		$installed                                 = Theme::from_wp_theme_object( new WP_Theme( 'example-theme' ) );
		$installed->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', false, null ) );
		$installed->set_source( PackageSource::RELEASE_ASSET, 1 );
		$installed->set_deployment_policy( DeploymentPolicy::DISABLED );

		$state  = $this->install_state();
		$themes = $this->createMock( ThemeRepository::class );
		$themes->method( 'is_installed' )->with( 'example-theme' )->willReturnCallback( static fn (): bool => (bool) $state->installed );
		$themes->method( 'has_management_record' )->with( 'example-theme' )->willReturnCallback( static fn (): bool => (bool) $state->managed );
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
			$this->service( themes: $themes, provider: $provider, prospective: $facade, store: $this->release_store_returning( $config ) ),
			self::release_review( package_root: 'example-theme', main_file: 'style.css' ),
			new BlueprintPackage( 'theme', 'example-theme', 'Example Theme', 'gh', 'repository-id', 'owner/repository', '', null, $config )
		);

		$this->assert_row_result( $result, 'installed' );
	}

	#[DataProvider( 'release_install_failure_outcomes' )]
	public function test_release_install_apply_reports_uncertain_native_outcomes_without_adoption( string $code, string $message, string $expected_status ): void {
		$state   = $this->install_state();
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static fn (): bool => 'management_state_uncertain' === $code && (bool) $state->installed
				? throw new RuntimeException( 'disk unreadable' )
				: (bool) $state->installed
		);
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $this->managed_plugin( version: '1.2.3', credential_id: '', source: PackageSource::RELEASE_ASSET ) );
		$plugins->method( 'adopt_release' )->willReturn(
			'installed_but_unmanaged' === $code
				? PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_query_failed', 'Could not adopt release.' )
				: PackageMutationResult::changed( PackageStorageOperation::INSERT )
		);
		$provider = $this->wired_release_provider();
		$facade   = $this->prospective_facade( $provider, $plugins, executor: $this->succeeding_executor( 'install_plugin', $state, false ), lock: $this->updater_lock( 'installation_cleanup_failed' !== $code ), unresolved_attempt: static fn (): bool => 'operation_in_progress' === $code );
		$result   = $this->apply_release_install( $this->service( $plugins, provider: $provider, prospective: $facade ), self::release_review(), $this->release_package( new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) ) );

		$this->assert_row_result( $result, $expected_status, message_contains: $message );
		self::assertNotContains( $result['status'], array( 'installed', 'adopted' ) );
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
		$plugins = $this->plugins( true, plugin: $plugin );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'adopt_release' )->willReturnCallback(
			static function () use ( &$writes ): PackageMutationResult {
				++$writes;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$is_uncertain = 'uncertain' === $mode || 'uncertain_null_reread' === $mode;
		$config       = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$store        = $this->release_store_returning( 'uncertain_null_reread' === $mode ? null : $config );
		$provider     = $this->wired_release_provider( '1', tag: 'v2.0.0', version: '2.0.0', published_at: '2026-01-01T00:00:00Z', credential_id: 'profile', homepage: 'https://github.com/', update_uri: 'https://github.com/owner/repository', details_url: 'https://github.com/owner/repository/releases/tag/v2.0.0' );
		$bridge       = $this->release_bridge(
			on_inspect: static function () use ( &$revoked, $mode ): void {
				$revoked = 'revoked' === $mode;
			}
		);
		$secrets      = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( ProviderCode|string $provider_code ) use ( &$revoked ): array {
				self::assertSame( 'gh', $provider_code instanceof ProviderCode ? $provider_code->value : $provider_code );
				return $revoked ? array() : array( 'profile' => array() );
			}
		);
		$secrets->method( 'credential_material' )->willReturn( $this->secret_material( 'profile', 'synthetic-preview-material' ) );
		$connection = new ActivityConnection();
		$activity   = $this->activity_store( $connection );
		$lock       = $this->updater_lock( ! $is_uncertain );
		$guard      = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		$tracking   = $this->release_tracking_facade( $plugins, $themes, $provider, $store, $lock, $guard, $bridge );
		$service    = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, lock: $lock, guard: $guard, activity: $activity ), store: $store, secrets: $secrets, activity: $activity, tracking: $tracking );
		$blueprint  = $this->blueprint( $this->release_package( $config ) );

		$item = $service->review( $blueprint, array(), array( 0 => 'profile' ) )[0];
		self::assertSame( array( TargetPackageReason::NONE, TargetPackageAction::ADOPT ), array( $item->reason, $item->action ) );

		if ( 'revoked' === $mode ) {
			$failure = self::assert_throws( RuntimeException::class, fn () => $this->apply_row( $service, $blueprint, 'adopt', target_credential_id: 'profile', adopt: true ), 'The final credential verification must refuse a revoked target profile.' );
			self::assertStringContainsString( 'not ready for published release tracking', $failure->getMessage() );
			self::assertSame( 0, $writes );
			return;
		}

		$result = $this->apply_row( $service, $blueprint, 'adopt', target_credential_id: 'profile', adopt: true );
		self::assertSame( 1, $writes );
		if ( $is_uncertain ) {
			$this->assert_row_result( $result, 'failed', message_contains: 'could not confirm whether the release was connected' );
			self::assertCount( 0, $connection->inserted, 'Uncertain lock release must write ZERO Activity rows.' );
			return;
		}

		$this->assert_row_result( $result, 'adopted' );
		self::assertSame( array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED ), array( $plugin->get_source(), $plugin->get_deployment_policy() ) );
	}

	/** @return iterable<string, array{string}> */
	public static function release_apply_modes(): iterable {
		yield 'success' => array( 'success' );
		yield 'revoked target credential' => array( 'revoked' );
		yield 'uncertain lock release' => array( 'uncertain' );
		yield 'uncertain lock release with null reread writes zero activity' => array( 'uncertain_null_reread' );
	}

	/** @param array<int, mixed>|null $selection */
	#[DataProvider( 'invalid_row_or_selection_cases' )]
	public function test_invalid_row_or_selection_refuses_before_local_or_provider_probe( int $row, ?array $selection ): void {
		$service = $this->service( $this->plugins( false, installed_calls: 0, managed_calls: 0 ), $this->never_probed_themes(), $this->provider( resolves: 0 ) );

		$this->expectException( InvalidArgumentException::class );
		$this->apply_row( $service, $this->blueprint(), row: $row, adopt: true, selected_rows: $selection );
	}

	/** @return iterable<string, array{int, array<int, mixed>|null}> */
	public static function invalid_row_or_selection_cases(): iterable {
		yield 'negative row' => array( -1, null );
		yield 'row one past end' => array( 1, null );
		yield 'empty selection' => array( 0, array() );
		yield 'selection missing current row' => array( 0, array( 1 ) );
		yield 'duplicate selection' => array( 0, array( 0, 0 ) );
		yield 'unknown row in selection' => array( 0, array( 0, 1 ) );
		yield 'negative row in selection' => array( 0, array( 0, -1 ) );
		yield 'string row in selection' => array( 0, array( 0, '0' ) );
		yield 'non-list selection' => array( 0, array( 1 => 0 ) );
	}

	#[DataProvider( 'package_counts' )]
	public function test_sequential_apply_classifies_each_selected_package_once( int $count ): void {
		$plugins     = $this->createMock( PluginRepository::class );
		$packages    = array_map( fn ( int $index ): BlueprintPackage => $this->package( 'example-' . $index . '/example.php' ), range( 0, $count - 1 ) );
		$identifiers = array();
		$plugins->expects( self::exactly( $count ) )->method( 'is_installed' )->willReturnCallback(
			static function ( string $identifier ) use ( &$identifiers ): bool {
				$identifiers[] = $identifier;
				return false;
			}
		);
		$plugins->expects( self::exactly( $count ) )->method( 'has_management_record' )->willReturn( false );
		$service   = $this->service( $plugins, $this->never_probed_themes( forbid_managed: true ), $this->provider( resolves: 0 ) );
		$blueprint = $this->blueprint( ...$packages );

		foreach ( $packages as $row => $package ) {
			$this->assert_row_result( $this->apply_row( $service, $blueprint, row: $row, can_install: false ), 'failed', label: $package->identifier );
		}
		self::assertSame( array_map( static fn ( BlueprintPackage $package ): string => $package->identifier, $packages ), $identifiers );
	}

	/** @return iterable<string, array{int}> */
	public static function package_counts(): iterable {
		yield 'ten' => array( 10 );
		yield 'twenty' => array( 20 );
		yield 'fifty' => array( 50 );
	}

	public function test_unrelated_theme_probe_cannot_abort_or_mutate_the_selected_plugin_review(): void {
		$blueprint = $this->blueprint( $this->package( 'other-theme', 'theme', repository_id: 'other-id', repository: 'owner/other', name: 'Other' ), $this->package() );
		$service   = $this->service( $this->plugins( false, installed_calls: 1, managed_calls: 1 ), $this->never_probed_themes( throw_on_call: true ), $this->provider( resolves: 0 ) );

		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt', row: 1, adopt: true ), 'skipped', message_contains: 'changed since review' );
	}

	public function test_selected_database_failure_still_aborts_before_provider_access(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willThrowException( PackageStorageFailure::unsupported_database() );

		$this->expectException( PackageStorageFailure::class );
		$this->expectExceptionMessage( 'database requirements' );
		$this->apply_row( $this->service( $plugins, provider: $this->provider( resolves: 0 ) ), $this->blueprint(), adopt: true );
	}

	#[DataProvider( 'early_refusals' )]
	public function test_capability_and_consent_refusals_precede_provider_access( bool $installed, bool $adopt, bool $can_install, string $status, ?bool $can_adopt = null ): void {
		$result = $this->apply_row( $this->service( $this->plugins( $installed ), provider: $this->provider( resolves: 0 ) ), $this->blueprint(), $installed ? 'adopt' : 'install', adopt: $adopt, can_install: $can_install, can_adopt: $can_adopt );

		$this->assert_row_result( $result, $status, 'none' );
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

	#[DataProvider( 'provider_identity_mismatch_cases' )]
	public function test_provider_identity_mismatch_refuses_without_package_mutation( bool $installed, string $action, bool $adopt, ?bool $can_adopt ): void {
		$plugins = $this->plugins( $installed );
		$plugins->expects( self::never() )->method( 'installed_plugin_from_file' );
		$service = $this->service( $plugins, provider: $this->provider( resolves: 1, descriptor: $this->descriptor( 'different-id' ) ) );

		$this->assert_row_result( $this->apply_row( $service, $this->blueprint(), $action, adopt: $adopt, can_adopt: $can_adopt ), 'skipped', 'none' );
	}

	/** @return iterable<string, array{bool, string, bool, ?bool}> */
	public static function provider_identity_mismatch_cases(): iterable {
		yield 'install proceeds without adopt capability' => array( false, 'install', false, false );
		yield 'adopt with mismatched provider identity never mutates' => array( true, 'adopt', true, null );
	}

	#[DataProvider( 'apply_entrypoints' )]
	public function test_provider_callback_cannot_bypass_fresh_installed_target_lookup( bool $candidate ): void {
		$plugins  = $this->plugins( true );
		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->provider();
		$changed  = (object) array( 'value' => false );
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
		$service = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, lock: $this->updater_lock( strict: true ) ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Selected target changed during provider verification.' );
		if ( $candidate ) {
			$input          = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main' );
			$review         = $service->review_candidate( $input );
			$changed->value = false;
			$service->apply_candidate( $input, $review->fingerprint );
		} else {
			$this->apply_row( $service, $this->blueprint(), 'adopt', adopt: true );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function apply_entrypoints(): iterable {
		yield 'uploaded Blueprint' => array( false );
		yield 'public adoption candidate' => array( true );
	}

	#[DataProvider( 'source_failures' )]
	public function test_post_provider_source_admission_failure_prevents_adoption( bool $unsupported ): void {
		$plugins   = $this->plugins( true );
		$themes    = $this->createStub( ThemeRepository::class );
		$provider  = $this->provider();
		$database  = new RepositorySourceGuardDatabase();
		$lifecycle = $this->createMock( Database::class );
		$plugins->expects( self::once() )->method( 'installed_plugin_from_file' )->willReturn( $this->managed_plugin() );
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
		$operations = $this->operations( $plugins, $themes, lock: $this->updater_lock( strict: true ), guard: new RepositorySourceGuard( $database, $lifecycle ) );

		$this->expectException( PackageStorageFailure::class );
		$this->expectExceptionMessage( $unsupported ? 'database requirements' : 'already supplies releases' );
		$this->apply_row( $this->service( $plugins, $themes, $provider, $operations ), $this->blueprint(), 'adopt', adopt: true );
	}

	/** @return iterable<string, array{bool}> */
	public static function source_failures(): iterable {
		yield 'release owner added during provider verification' => array( false );
		yield 'database unsupported after provider verification' => array( true );
	}

	public function test_blueprint_preview_writes_nothing_while_explicit_adoption_adopts_without_fake_form_arrays(): void {
		$adopted_writes = 0;
		$plugins        = $this->plugins( true, expected_file: 'example/example.php', plugin: $this->wp_plugin() );
		$plugins->expects( self::once() )->method( 'adopt' )->willReturnCallback(
			static function ( Plugin $plugin ) use ( &$adopted_writes ): PackageMutationResult {
				++$adopted_writes;
				self::assertSame( array( 'example/example.php', 'persisted-pat', true, DeploymentPolicy::DISABLED ), array( $plugin->get_identifier(), $plugin->get_credential_id(), (bool) $plugin->is_private(), $plugin->get_deployment_policy() ) );
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$themes                = $this->createStub( ThemeRepository::class );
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
		$provider->method( 'resolve_repository' )->willReturnCallback( fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( is_private: true, credential_id: $request->credential_id ) );
		$service   = $this->service( $plugins, $themes, $provider, $this->operations( $plugins, $themes, $coordinator ), secrets: $secrets );
		$blueprint = new PackageBlueprint( array( $this->package() ), array( $this->imported_credential() ) );
		$decisions = $this->credential_decisions();

		// 1. Preview performs zero management, credential, or filesystem writes.
		self::assertSame( TargetPackageAction::ADOPT, $service->review( $blueprint, $decisions )[0]->action );
		self::assertSame( array( 0, 0 ), array( $adopted_writes, $persisted_credentials ) );

		// 2. Apply without explicit adoption consent skips with zero writes.
		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt', credential_decisions: $decisions ), 'skipped' );
		self::assertSame( array( 0, 0 ), array( $adopted_writes, $persisted_credentials ) );

		// 3. Explicit adoption imports the credential and persists the disabled management record.
		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt', credential_decisions: $decisions, adopt: true ), 'adopted', 'transferred_available' );
		self::assertSame( array( 1, 1 ), array( $adopted_writes, $persisted_credentials ) );
	}

	public function test_previously_valid_candidate_and_blueprint_reviews_are_refused_when_target_changes(): void {
		$target  = (object) array(
			'installed' => true,
			'repo_id'   => 'repository-id',
		);
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn (): bool => (bool) $target->installed );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->expects( self::never() )->method( 'adopt' );
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturnCallback( fn (): RepositoryDescriptor => $this->descriptor( (string) $target->repo_id ) );
		$service   = $this->service( $plugins, provider: $provider );
		$candidate = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main' );

		$review = $service->review_candidate( $candidate );
		self::assertSame( PortabilityReviewResult::ADOPT, $review->action );

		// Target repository identity moves after review: apply_candidate refuses with review_changed.
		$target->repo_id = 'repository-id-changed';
		$applied         = $service->apply_candidate( $candidate, $review->fingerprint );
		self::assertSame( array( PortabilityApplyResult::BLOCKED, 'review_changed', false ), array( $applied->status, $applied->reason, $applied->target_verified ) );

		// Blueprint branch review changes from adopt to install when package disappears: apply refuses.
		$target->repo_id = 'repository-id';
		$blueprint       = $this->blueprint();
		self::assertSame( TargetPackageAction::ADOPT, $service->review( $blueprint )[0]->action );
		$target->installed = false;
		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt', adopt: true ), 'skipped', message_contains: 'changed since review' );
	}

	public function test_blueprint_release_review_and_apply_refuse_unauthorized_actor_on_internal_facade(): void {
		$plugins  = $this->plugins( false );
		$provider = $this->release_provider();
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor() );
		$provider->expects( self::never() )->method( 'list_releases' );
		$provider->expects( self::never() )->method( 'resolve_release' );
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( 'install_plugin' );
		$service   = $this->service( $plugins, provider: $provider, prospective: $this->prospective_facade( $provider, $plugins, executor: $executor, can_manage: false ) );
		$blueprint = $this->blueprint( $this->release_package() );

		$plan = $service->review( $blueprint );
		self::assertSame( array( TargetPackageAction::BLOCKED, null ), array( $plan[0]->action, $plan[0]->release_review ) );
		$this->assert_row_result( $this->apply_row( $service, $blueprint, release_review: self::release_review() ), 'skipped' );
	}

	public function test_transporter_apply_reuses_delegated_owners_records_failures_and_unconfirmed_and_skips_no_change_or_skipped(): void {
		$connection = new InMemoryActivityConnection();
		$activity   = $this->activity_store( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};

		// 1. Branch adoption: review/skipped/unauthorized write ZERO rows; adoption writes ONE package.adopt row.
		$plugin = $this->wp_plugin();
		$plugin->set_adoption_token( 'gh:repository-id:11111111-1111-4111-8111-111111111111' );
		$plugins = $this->plugins( true, plugin: $plugin );
		$plugins->method( 'adopt' )->willReturn( PackageMutationResult::changed( PackageStorageOperation::INSERT ) );
		$themes     = $this->createStub( ThemeRepository::class );
		$operations = $this->operations( $plugins, $themes, activity: $activity );
		$provider   = $this->provider( resolves: true );
		$blueprint  = $this->blueprint();
		$service    = $this->service( $plugins, $themes, $provider, $operations, activity: $activity );

		$service->review( $blueprint );
		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt' ), 'skipped' );
		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt', adopt: true, can_install: false ), 'failed' );
		self::assertCount( 0, $connection->rows );

		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'adopt', adopt: true ), 'adopted' );
		self::assertCount( 1, $connection->rows );
		self::assertSame( 'package.adopt', $connection->rows[0]['operation'] );

		// 2. Already-managed no-change row writes ZERO Activity rows.
		$this->assert_row_result( $this->apply_row( $this->service( $this->plugins( true, true, plugin: $plugin ), $themes, $provider, $operations, activity: $activity ), $blueprint, 'managed' ), 'unchanged' );
		self::assertCount( 1, $connection->rows );

		// 3. Prospective Release install: verified install writes ONE package.install row;
		//    post-install verification mismatch preserves lower package.install row and writes ONE distinct blueprint.apply unconfirmed row.
		$state            = $this->install_state();
		$release_plugins  = $this->stateful_release_plugins( $state, $this->wp_plugin( version: '1.2.3' ) );
		$release_provider = $this->wired_release_provider();
		$facade           = $this->prospective_facade( $release_provider, $release_plugins, executor: $this->succeeding_executor( 'install_plugin', $state, false ), activity: $activity );
		$release_store    = $this->release_store_returning();

		$this->assert_row_result( $this->apply_release_install( $this->service( $release_plugins, $themes, $release_provider, prospective: $facade, store: $release_store, activity: $activity ), self::release_review() ), 'installed' );
		self::assertCount( 2, $connection->rows );
		self::assertSame( 'package.install', $connection->rows[1]['operation'] );

		$state->installed = false;
		$state->managed   = false;
		$this->assert_row_result( $this->apply_release_install( $this->service( $release_plugins, $themes, $release_provider, prospective: $facade, store: $this->release_store_returning( null ), activity: $activity ), self::release_review() ), 'failed' );
		self::assertCount( 4, $connection->rows );
		self::assertSame( 'package.install', $connection->rows[2]['operation'] );
		self::assertSame( array( 'blueprint.apply', 'incomplete', 'blueprint.verification_unconfirmed' ), array( $connection->rows[3]['operation'], $connection->rows[3]['status'], $connection->rows[3]['stage'] ) );
		self::assertCount( 4, $heard );
		self::assertArrayHasKey( 'operation', $heard[3] );
		self::assertArrayHasKey( 'status', $heard[3] );
		self::assertArrayHasKey( 'reason', $heard[3] );
		self::assertSame( array( 'blueprint.apply', 'needs_attention', 'blueprint.verification_unconfirmed' ), array( $heard[3]['operation'], $heard[3]['status'], $heard[3]['reason'] ) );

		// 4. Non-delegated Apply rejection (stale candidate fingerprint) records ONE blueprint.apply rejected row.
		$state->installed = false;
		$state->managed   = false;
		$failed_apply     = $this->service( $release_plugins, $themes, $release_provider, store: $release_store, activity: $activity )->apply_candidate(
			new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repository', 'main' ),
			'stale-fingerprint'
		);
		self::assertSame( array( 'blocked', 'review_changed' ), array( $failed_apply->status, $failed_apply->reason ) );
		self::assertCount( 5, $connection->rows );
		self::assertSame( array( 'blueprint.apply', 'rejected', 'review_changed' ), array( $connection->rows[4]['operation'], $connection->rows[4]['status'], $connection->rows[4]['reason'] ) );
	}

	public function test_transporter_apply_records_post_install_reread_throws_storage_failures_pre_recorder_refusals_and_credential_only_failures(): void {
		$connection = new ActivityConnection();
		$activity   = $this->activity_store( $connection );
		$themes     = $this->createStub( ThemeRepository::class );
		$provider   = $this->provider( resolves: true );
		$blueprint  = $this->blueprint();

		// 1. Initial storage exception: authorized caller records blueprint.apply/apply_failed; unauthorized ($can_install=false) writes ZERO rows.
		$failing_plugins = $this->createStub( PluginRepository::class );
		$failing_plugins->method( 'is_installed' )->willThrowException( PackageStorageFailure::write_failed() );
		$storage_service = $this->service( $failing_plugins, $themes, $provider, activity: $activity );

		self::assert_throws( PackageStorageFailure::class, fn () => $this->apply_row( $storage_service, $blueprint, 'adopt', adopt: true, can_install: false ) );
		self::assertCount( 0, $connection->inserted );

		self::assert_throws( PackageStorageFailure::class, fn () => $this->apply_row( $storage_service, $blueprint, 'adopt', adopt: true ) );
		self::assertCount( 1, $connection->inserted );
		self::assertSame( 'blueprint.apply', $connection->inserted[0]['operation'] );

		// 2. Post-release-install reread throw records blueprint.verification_unconfirmed while preserving the lower package.install row.
		$state            = $this->install_state();
		$reread_plugins   = $this->stateful_release_plugins( $state, $this->wp_plugin( version: '1.2.3' ), readback_throw: new RuntimeException( 'post-install reread failed' ) );
		$release_provider = $this->wired_release_provider();
		$reread_service   = $this->service( $reread_plugins, $themes, $release_provider, prospective: $this->prospective_facade( $release_provider, $reread_plugins, executor: $this->succeeding_executor( 'install_plugin', $state, false ), activity: $activity ), store: $this->release_store_returning(), activity: $activity );

		self::assert_throws( RuntimeException::class, fn () => $this->apply_release_install( $reread_service, self::release_review() ) );
		self::assertCount( 3, $connection->inserted );
		self::assertSame( array( 'package.install', 'blueprint.apply' ), array( $connection->inserted[1]['operation'], $connection->inserted[2]['operation'] ) );
		$progress = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
		self::assertCount( 1, $progress );
		self::assertSame( 'blueprint.verification_unconfirmed', $progress[0]['args'][0] );

		// 3. Pre-recorder adoption refusal (WP Pusher coexistence via real PackageOperationService) records blueprint.apply/apply_rejected.
		$adopt_plugins                                   = $this->plugins( true );
		$refusal_service                                 = $this->service( $adopt_plugins, $themes, $provider, $this->operations( $adopt_plugins, $themes, activity: $activity ), activity: $activity );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN );
		self::assert_throws( RuntimeException::class, fn () => $this->apply_row( $refusal_service, $blueprint, 'adopt', adopt: true ) );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array();
		self::assertCount( 4, $connection->inserted );
		self::assertSame( 'blueprint.apply', $connection->inserted[3]['operation'] );

		// 4. Failed credential-only import with $can_install = false (authorized by separate credential authority) records blueprint.apply/credential_store_unavailable.
		$credential_bp = new PackageBlueprint( array( $this->package() ), array( $this->imported_credential( 'test-secret-value', 'Team Token', 'token' ) ) );
		$cred_service  = $this->service( $this->plugins( true, true, plugin: $this->managed_plugin( is_private: true ) ), $themes, $provider, secrets: new SecretsFile( null, array(), new ProviderSecretPolicyCatalog() ), activity: $activity );
		self::assert_throws( LocalSecretStoreUnavailable::class, fn () => $this->apply_row( $cred_service, $credential_bp, 'managed', credential_decisions: $this->credential_decisions(), can_install: false ) );
		self::assertCount( 5, $connection->inserted );
		self::assertSame( 'blueprint.apply', $connection->inserted[4]['operation'] );

		$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
		self::assertSame(
			array(
				array( 'failed', 'apply_failed' ),
				array( 'succeeded', 'package_installed' ),
				array( 'rejected', 'apply_rejected' ),
				array( 'failed', 'credential_store_unavailable' ),
			),
			array_map( static fn ( array $p ): array => array( $p['args'][0], $p['args'][1] ), $completions )
		);
	}

	public function test_already_managed_releases_package_supports_credential_only_recovery(): void {
		$config   = new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' );
		$plugin   = $this->managed_plugin( branch: '', is_private: true, source: PackageSource::RELEASE_ASSET );
		$provider = $this->provider();
		$provider->method( 'resolve_repository' )->willReturnCallback( fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( is_private: true, credential_id: $request->credential_id ) );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'assert_managed_storage_ready' );
		$this->configure_temporary_credential( $secrets, temp_id: 'temp-id' );
		$secrets->method( 'credential_material' )->willReturn( $this->secret_material( 'temp-id', 'synthetic-secret', 'temporary' ) );
		$secrets->expects( self::once() )->method( 'import_credentials_if_absent' )->willReturn( array( 'imported-release-profile' ) );
		$service   = $this->service( $this->plugins( true, true, plugin: $plugin ), provider: $provider, store: $this->release_store_returning( $config ), secrets: $secrets );
		$blueprint = new PackageBlueprint( array( $this->release_package( $config ) ), array( $this->imported_credential( 'synthetic-secret', 'Release token' ) ) );
		$decisions = $this->credential_decisions();

		$reviewed = $service->review( $blueprint, $decisions );
		self::assertSame( array( TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED ), array( $reviewed[0]->action, $reviewed[0]->reason ) );
		$this->assert_row_result( $this->apply_row( $service, $blueprint, 'managed', credential_decisions: $decisions, can_install: false ), 'credential_available', 'transferred_available' );
	}

	/** @param list<string> $active_plugins */
	#[DataProvider( 'conflicting_plugin_cases' )]
	public function test_conflicting_deployment_plugins_block_blueprint_review_and_portability_api_review_and_apply( array $active_plugins, bool $register_filter ): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => 'adopt/adopt.php' === $id || 'managed/managed.php' === $id );
		$plugins->method( 'has_management_record' )->willReturnCallback( static fn ( string $id ): bool => 'managed/managed.php' === $id );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->managed_plugin( file: 'managed/managed.php', name: 'Managed', locator: 'owner/managed', repo_id: 'repo-managed' ) );
		$provider  = $this->provider( resolves: true, descriptor: new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/adopt', 'adopt', 'repo-adopt', false, 'main', null ) );
		$service   = $this->service( $plugins, provider: $provider );
		$candidate = new PortabilityCandidate( 'plugin', 'adopt/adopt.php', 'Adopt', 'gh', 'owner/adopt', 'main' );
		$blueprint = $this->blueprint(
			$this->package( 'install/install.php', repository_id: 'repo-install', repository: 'owner/install', name: 'Install' ),
			$this->package( 'adopt/adopt.php', repository_id: 'repo-adopt', repository: 'owner/adopt', name: 'Adopt' ),
			$this->package( 'managed/managed.php', repository_id: 'repo-managed', repository: 'owner/managed', name: 'Managed' )
		);

		$ready_review = $service->review_candidate( $candidate );
		self::assertSame( PortabilityReviewResult::ADOPT, $ready_review->action );

		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = $active_plugins;
		if ( $register_filter ) {
			$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = static fn ( array $defaults ): array => $defaults + array( 'other-deploy/other-deploy.php' => 'Other Deploy' );
		}

		$reviewed = $service->review( $blueprint );
		self::assertSame( array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, TargetPackageAction::MANAGED ), array( $reviewed[0]->reason, $reviewed[1]->reason, $reviewed[2]->action ) );

		$blocked_review = $service->review_candidate( $candidate );
		self::assertSame( array( PortabilityReviewResult::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->value ), array( $blocked_review->action, $blocked_review->reason ) );

		$blocked_apply = $service->apply_candidate( $candidate, $ready_review->fingerprint );
		self::assertSame( array( PortabilityApplyResult::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->value ), array( $blocked_apply->status, $blocked_apply->reason ) );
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
		$service   = $this->service(
			provider: $provider,
			secrets: $this->createStub( SecretsFile::class ),
			verifier_clock: static function () use ( &$now ): float {
				return $now;
			}
		);
		$blueprint = $this->blueprint( ...array_map( fn ( string $slug ): BlueprintPackage => $this->package( $slug . '/' . $slug . '.php', repository_id: 'repo-' . $slug, repository: 'owner/' . $slug, name: ucfirst( $slug ) ), array( 'alpha', 'bravo', 'charlie', 'delta', 'echo' ) ) );
		$actions   = static fn ( array $items ): array => array_map( static fn ( BlueprintPlanItem $item ): string => $item->action->value, $items );
		$rounds    = array(
			'first'  => array( 2, array( 'install', 'install', 'blocked', 'blocked', 'blocked' ), TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED ),
			'second' => array( 4, array( 'blocked', 'blocked', 'install', 'install', 'blocked' ), TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED ),
			'third'  => array( 1, array( 'install', 'blocked', 'blocked', 'blocked', 'install' ), null ),
		);
		$start     = 0;
		$next      = null;
		foreach ( $rounds as $label => list( $expected_next, $expected_actions, $tail_reason ) ) {
			$items = $service->review( $blueprint, array(), array(), $start, $next );
			self::assertSame( $expected_next, $next, $label );
			self::assertSame( $expected_actions, $actions( $items ), $label );
			self::assertSame( $tail_reason ?? 'echo/echo.php', null !== $tail_reason ? $items[4]->reason : $items[4]->package->identifier, $label );
			$start = $next;
		}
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
		self::assertSame( array( $blueprint->canonical_json(), $blueprint->artifact_identity() ), array( $reversed->canonical_json(), $reversed->artifact_identity() ) );
		self::assertSame(
			$expected_identifiers,
			array_map( static fn ( int $row ): string => $blueprint->packages[ $row ]->identifier, PortabilityApplicationService::apply_order( $blueprint, $selected ) )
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

		yield 'child sorting alphabetically before parent' => array( array( $pkg( 'theme', 'acme-child', 'storefront' ), $pkg( 'theme', 'storefront' ) ), null, array( 'storefront', 'acme-child' ) );
		yield 'three-level chain preserves independent plugins and themes' => array( array( $pkg( 'plugin', 'alpha/alpha.php' ), $pkg( 'theme', 'a-grandchild', 'm-parent' ), $pkg( 'theme', 'b-independent' ), $pkg( 'theme', 'm-parent', 'z-grandparent' ), $pkg( 'theme', 'z-grandparent' ) ), null, array( 'alpha/alpha.php', 'b-independent', 'z-grandparent', 'm-parent', 'a-grandchild' ) );
		yield 'cycle terminates deterministically without blocking valid parent-child pair' => array( array( $pkg( 'theme', 'a-cycle', 'b-cycle' ), $pkg( 'theme', 'b-cycle', 'a-cycle' ), $pkg( 'theme', 'c-child', 'd-parent' ), $pkg( 'theme', 'd-parent' ) ), null, array( 'd-parent', 'c-child', 'a-cycle', 'b-cycle' ) );
		yield 'selected subset omitting parent keeps child row in order' => array( array( $pkg( 'theme', 'acme-child', 'storefront' ), $pkg( 'theme', 'storefront' ) ), array( 0 ), array( 'acme-child' ) );
	}

	public function test_assert_disabled_result_accepts_exact_readback_and_rejects_any_mismatched_management_field(): void {
		$package = $this->package();
		$service = $this->service();
		$assert  = new ReflectionMethod( PortabilityApplicationService::class, 'assert_disabled_result' );
		$assert->invoke( $service, array( 'package' => $this->managed_plugin() ), $package, null, false );
		$assert->invoke( $service, array( 'package' => $this->managed_plugin( is_private: true, credential_id: 'target-profile' ) ), $package, 'target-profile', true );

		$theme = new class() extends Theme {
			public function __construct() {
				$this->stylesheet = 'example/example.php';
				$this->name       = 'Example';
			}
		};
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', true, 'target-profile' ) );
		$theme->set_deployment_policy( DeploymentPolicy::DISABLED );

		$mismatches = array(
			'manual policy' => array( $this->managed_plugin( policy: DeploymentPolicy::MANUAL ), null, false ),
			'provider'      => array( $this->managed_plugin( is_private: true, credential_id: 'target-profile', provider: 'gitlab' ), 'target-profile', true ),
			'type'          => array( $theme, 'target-profile', true ),
			'source'        => array( $this->managed_plugin( is_private: true, credential_id: 'target-profile', source: PackageSource::RELEASE_ASSET ), 'target-profile', true ),
			'locator'       => array( $this->managed_plugin( locator: 'owner/other', is_private: true, credential_id: 'target-profile' ), 'target-profile', true ),
			'stable id'     => array( $this->managed_plugin( repo_id: 'other-id', is_private: true, credential_id: 'target-profile' ), 'target-profile', true ),
			'branch'        => array( $this->managed_plugin( branch: 'develop', is_private: true, credential_id: 'target-profile' ), 'target-profile', true ),
			'credential'    => array( $this->managed_plugin( is_private: true, credential_id: 'other-profile' ), 'target-profile', true ),
			'privacy'       => array( $this->managed_plugin( credential_id: 'target-profile' ), 'target-profile', true ),
			'subdirectory'  => array( $this->managed_plugin( is_private: true, credential_id: 'target-profile', subdirectory: 'plugin' ), 'target-profile', true ),
		);
		foreach ( $mismatches as $label => list( $candidate, $credential_id, $is_private ) ) {
			self::assert_throws( RuntimeException::class, static fn (): mixed => $assert->invoke( $service, array( 'package' => $candidate ), $package, $credential_id, $is_private ), $label . ' mismatch must fail exact target verification.' );
		}
	}

	/** @return iterable<string, array{TargetPackageAction, TargetPackageReason}> */
	public static function non_actionable_credential_items(): iterable {
		yield 'forged blocked row' => array( TargetPackageAction::BLOCKED, TargetPackageReason::DESTINATION_CONFLICT );
		yield 'stale protected row' => array( TargetPackageAction::PROTECTED, TargetPackageReason::STALE_MANAGEMENT );
	}

	#[DataProvider( 'non_actionable_credential_items' )]
	public function test_apply_item_refuses_non_actionable_credential_row_before_storage_checks( TargetPackageAction $action, TargetPackageReason $reason ): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_ready' );
		$secrets->expects( self::never() )->method( 'import_credentials_if_absent' );
		$package    = $this->package();
		$credential = $this->imported_credential();
		$result     = ( new ReflectionMethod( PortabilityApplicationService::class, 'apply_item' ) )->invoke( $this->service( secrets: $secrets ), new PackageBlueprint( array( $package ), array( $credential ) ), new BlueprintPlanItem( $package, $action, $reason ), $credential, 'import', null, null );

		self::assertIsArray( $result );
		$this->assert_row_result( $result, 'skipped', 'none' );
	}

	/**
	 * @param array<string, mixed> $input
	 * @param list<string>         $contains
	 * @param list<string>         $omits
	 */
	#[DataProvider( 'deployment_result_cases' )]
	public function test_deployment_result_maps_outcomes_and_redacts_unsafe_evidence( array $input, string $status, array $contains, array $omits ): void {
		$result = ( new ReflectionMethod( PortabilityApplicationService::class, 'deployment_result' ) )->invoke( $this->service(), $input );
		self::assertIsArray( $result );
		$this->assert_row_result( $result, $status );
		foreach ( $contains as $needle ) {
			self::assertStringContainsString( $needle, (string) $result['message'] );
		}
		foreach ( $omits as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, (string) $result['message'] );
		}
	}

	/** @return iterable<string, array{array<string, mixed>, string, list<string>, list<string>}> */
	public static function deployment_result_cases(): iterable {
		$ref = str_repeat( 'a', 32 );
		yield 'succeeded install leaves deployment disabled' => array( array( 'status' => 'succeeded' ), 'installed', array( 'deployment disabled', 'Re-enable deployment deliberately' ), array() );
		yield 'archive limit failure surfaces activity id without repo access hint' => array(
			array(
				'status'         => 'failed',
				'outcome_code'   => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
				'correlation_id' => $ref,
			),
			'failed',
			array( 'configured archive download limit', 'Activity ID: ' . $ref ),
			array( 'check repository access' ),
		);
		yield 'unknown outcome redacts unsafe evidence' => array(
			array(
				'status'         => 'failed',
				'outcome_code'   => 'Authorization: Bearer secret-canary',
				'correlation_id' => 'secret-canary',
			),
			'failed',
			array( 'Booster recorded an unavailable deployment outcome.' ),
			array( 'secret-canary', 'Authorization: Bearer' ),
		);
	}

	/** @param array<string, mixed> $result */
	private function assert_row_result( array $result, string $status, ?string $credential_state = null, ?string $message = null, ?string $message_contains = null, string $label = '' ): void {
		self::assertArrayHasKey( 'status', $result, $label );
		self::assertSame( $status, $result['status'], $label );
		if ( null !== $credential_state ) {
			self::assertArrayHasKey( 'credential_state', $result, $label );
			self::assertSame( $credential_state, $result['credential_state'], $label );
		}
		if ( null !== $message ) {
			self::assertArrayHasKey( 'message', $result, $label );
			self::assertSame( $message, $result['message'], $label );
		}
		if ( null !== $message_contains ) {
			self::assertArrayHasKey( 'message', $result, $label );
			self::assertStringContainsString( $message_contains, (string) $result['message'], $label );
		}
	}

	private function invocation( ?int $count ): InvocationOrder {
		return null === $count ? self::any() : self::exactly( $count );
	}

	/**
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions
	 * @param array<array-key, mixed>|null                                          $selected_rows
	 * @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $release_review
	 * @return array{status:string,message:string,credential_state:string}
	 */
	private function apply_row( PortabilityApplicationService $service, PackageBlueprint $blueprint, string $expected_action = 'install', int $row = 0, array $credential_decisions = array(), ?string $target_credential_id = null, bool $adopt = false, bool $can_install = true, ?array $selected_rows = null, ?array $release_review = null, ?bool $can_adopt = null ): array {
		return $service->apply( $blueprint, $row, $expected_action, $credential_decisions, $target_credential_id, $adopt, $can_install, $selected_rows, $release_review, $can_adopt );
	}

	/**
	 * @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $review
	 * @return array<string, mixed>
	 */
	private function apply_release_install( PortabilityApplicationService $service, ?array $review, ?BlueprintPackage $package = null ): array {
		return $this->apply_row( $service, $this->blueprint( $package ?? $this->release_package() ), release_review: $review );
	}

	private function blueprint( BlueprintPackage ...$packages ): PackageBlueprint {
		return new PackageBlueprint( array() === $packages ? array( $this->package() ) : array_values( $packages ) );
	}

	private function wp_plugin( string $file = 'example/example.php', string $name = 'Example', string $version = '1.0.0' ): Plugin {
		return Plugin::from_wp_array(
			$file,
			array(
				'Name'    => $name,
				'Version' => $version,
			)
		);
	}

	private function managed_plugin( string $file = 'example/example.php', string $name = 'Example', string $version = '1.0.0', string $provider = 'gh', string $locator = 'owner/repository', string $repo_id = 'repository-id', string $branch = 'main', bool $is_private = false, ?string $credential_id = null, ?string $subdirectory = null, PackageSource $source = PackageSource::BRANCH, DeploymentPolicy $policy = DeploymentPolicy::DISABLED ): Plugin {
		$plugin = $this->wp_plugin( $file, $name, $version );
		$plugin->set_repository( new ManagedRepository( $provider, $locator, $repo_id, $branch, $is_private, $credential_id ) );
		$plugin->set_source( $source, 1 );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_subdirectory( $subdirectory );
		return $plugin;
	}

	/**
	 * @param bool|list<bool> $installed
	 * @return PluginRepository&MockObject
	 */
	private function plugins( bool|array $installed, bool $managed = false, ?int $installed_calls = null, ?int $managed_calls = null, ?string $expected_file = null, ?Plugin $plugin = null ): PluginRepository {
		$plugins        = $this->createMock( PluginRepository::class );
		$installed_rule = $plugins->expects( $this->invocation( $installed_calls ) )->method( 'is_installed' );
		$managed_rule   = $plugins->expects( $this->invocation( $managed_calls ) )->method( 'has_management_record' );
		if ( null !== $expected_file ) {
			$installed_rule->with( $expected_file );
			$managed_rule->with( $expected_file );
		}
		if ( 0 !== $installed_calls ) {
			is_array( $installed ) ? $installed_rule->willReturn( ...$installed ) : $installed_rule->willReturn( $installed );
		}
		if ( 0 !== $managed_calls ) {
			$managed_rule->willReturn( $managed );
		}
		if ( null !== $plugin ) {
			foreach ( array( 'installed_plugin_from_file', 'booster_plugin_from_file' ) as $method ) {
				$rule = $plugins->method( $method );
				if ( null !== $expected_file ) {
					$rule->with( $expected_file );
				}
				$rule->willReturn( $plugin );
			}
		}
		return $plugins;
	}

	/** @return ThemeRepository&MockObject */
	private function never_probed_themes( bool $forbid_managed = false, bool $throw_on_call = false ): ThemeRepository {
		$themes = $this->createMock( ThemeRepository::class );
		$rule   = $themes->expects( self::never() )->method( 'is_installed' );
		if ( $throw_on_call ) {
			$rule->willReturnCallback( static fn (): never => throw PackageStorageFailure::query_failed() );
		}
		if ( $forbid_managed ) {
			$themes->expects( self::never() )->method( 'has_management_record' );
		}
		return $themes;
	}

	private function install_state(): stdClass {
		return (object) array(
			'installed' => false,
			'managed'   => false,
		);
	}

	/** @param (callable(Plugin): void)|null $on_adopt */
	private function stateful_release_plugins( stdClass $state, Plugin $installed, ?Plugin $readback = null, bool $expect_adopt_once = false, bool $expect_readback_once = false, ?callable $on_adopt = null, ?Throwable $readback_throw = null ): PluginRepository {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->with( 'example/example.php' )->willReturnCallback( static fn (): bool => (bool) $state->installed );
		$plugins->method( 'has_management_record' )->with( 'example/example.php' )->willReturnCallback( static fn (): bool => (bool) $state->managed );
		$plugins->method( 'installed_plugin_from_file' )->with( 'example/example.php' )->willReturn( $installed );
		$plugins->expects( $this->invocation( $expect_adopt_once ? 1 : null ) )->method( 'adopt_release' )->willReturnCallback(
			static function ( Plugin $adopted ) use ( $state, $on_adopt ): PackageMutationResult {
				if ( null !== $on_adopt ) {
					$on_adopt( $adopted );
				}
				$state->managed = true;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$readback_rule = $plugins->expects( $this->invocation( $expect_readback_once ? 1 : null ) )->method( 'booster_plugin_from_file' );
		if ( $expect_readback_once ) {
			$readback_rule->with( 'example/example.php' );
		}
		null !== $readback_throw ? $readback_rule->willThrowException( $readback_throw ) : $readback_rule->willReturn( $readback ?? $installed );
		return $plugins;
	}

	private function activity_store( ActivityConnection|InMemoryActivityConnection $connection ): ActivityStore {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		return new ActivityStore( $connection );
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

	private function updater_lock( bool $release_succeeds = true, bool $strict = false ): WordPressUpdaterLock {
		if ( $strict ) {
			$lock = $this->createMock( WordPressUpdaterLock::class );
			$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'test-lock' );
			$lock->expects( self::once() )->method( 'release' )->with( 'test-lock' )->willReturn( true );
			return $lock;
		}
		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'current_token' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( $release_succeeds );
		return $lock;
	}

	private function release_store_returning( ?ManagedReleaseConfiguration $config = new ManagedReleaseConfiguration( 'example', 'example.php' ) ): ManagedReleaseStore {
		$store = $this->createStub( ManagedReleaseStore::class );
		$store->method( 'configuration' )->willReturn( $config );
		return $store;
	}

	/** @param SecretsFile&MockObject $secrets */
	private function configure_temporary_credential( MockObject $secrets, string $temp_id = 'temporary-id', bool $expect_twice = false, ?string $assert_label = null ): void {
		$secrets->expects( $this->invocation( $expect_twice ? 2 : null ) )->method( 'with_temporary_credential' )->willReturnCallback(
			static function ( ProviderCode|string $provider, array $metadata, string $secret, callable $operation ) use ( $temp_id, $assert_label ): mixed {
				if ( null !== $assert_label ) {
					self::assertSame( array( 'gh', $assert_label, 'temporary-secret' ), array( (string) $provider, $metadata['label'], $secret ) );
				}
				return $operation( $temp_id );
			}
		);
	}

	/** @return RepositoryProvider&MockObject */
	private function provider( int $archive_api_version = 1, string $code = 'gh', int|bool|null $resolves = null, ?RepositoryDescriptor $descriptor = null ): RepositoryProvider {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( $code ), 'gh' === $code ? 'GitHub' : 'Provider', 'https://provider.example.test/', 'Owner', archive_api_version: $archive_api_version ) );
		if ( null !== $resolves ) {
			$rule = $provider->expects( $this->invocation( is_int( $resolves ) ? $resolves : null ) )->method( 'resolve_repository' );
			if ( 0 !== $resolves ) {
				$rule->willReturn( $descriptor ?? $this->descriptor( provider_code: $code ) );
			}
		}
		return $provider;
	}

	private function descriptor( string $identity = 'repository-id', bool $is_private = false, ?string $credential_id = null, string $provider_code = 'gh' ): RepositoryDescriptor {
		return new RepositoryDescriptor( ProviderCode::parse( $provider_code ), 'owner/repository', 'example', $identity, $is_private, 'main', $credential_id );
	}

	private function package( string $identifier = 'example/example.php', string $type = 'plugin', string $provider = 'gh', string $repository_id = 'repository-id', string $repository = 'owner/repository', string $name = 'Example', ?string $subdirectory = null, ?string $commit = null ): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier, $name, $provider, $repository_id, $repository, 'main', $subdirectory, null, null === $commit ? null : array( 'commit' => $commit ) );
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
	private function wired_release_provider( string $release_id = '42', ?int $expected_list_releases = null, ?int $expected_resolve_release = null, string $tag = 'v1.2.3', string $version = '1.2.3', string $published_at = '2026-08-17T12:00:00Z', ?string $credential_id = null, string $homepage = 'https://provider.example.test/', string $update_uri = 'https://provider.example.test/owner/repository', ?string $details_url = null ): RepositoryProvider {
		$provider = $this->release_provider( $homepage, $update_uri, $details_url ?? 'https://provider.example.test/owner/repository/releases/tag/' . rawurlencode( $tag ) );
		$provider->method( 'resolve_repository' )->willReturn( $this->descriptor( credential_id: $credential_id ) );
		$provider->expects( $this->invocation( $expected_list_releases ) )->method( 'list_releases' )->willReturn( array( 'candidates' => array( $this->raw_candidate( $release_id, $tag, $version, $published_at, $details_url ) ) ) );
		$provider->expects( $this->invocation( $expected_resolve_release ) )->method( 'resolve_release' )->willReturn( $this->raw_resolved_release( $release_id, $tag ) );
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
		$session          = static fn ( array $context, mixed $raw ): FakeProtocol13ReleaseSession => new FakeProtocol13ReleaseSession( $context, static fn (): array => array(), static fn (): mixed => $raw, null, null, null );
		$inspect_override = null === $on_inspect ? null : static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, array $context, mixed $raw ) use ( $on_inspect, $session ): array {
			unset( $provider_code, $locator );
			if ( is_array( $raw ) && true === ( $raw['ok'] ?? null ) ) {
				$on_inspect( $target_type, $release_id, $tag, $channel );
			}
			return $session( $context, $raw )->inspect( $release_id, $tag );
		};
		$acquire_override = null === $on_acquire ? null : static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, ?string $expected_fingerprint, array $context, mixed $raw ) use ( $on_acquire, $session ): array {
			unset( $provider_code, $locator );
			if ( is_array( $raw ) && true === ( $raw['ok'] ?? null ) ) {
				$on_acquire( $target_type, $release_id, $tag, $expected_fingerprint, $channel );
			}
			return $session( $context, $raw )->acquire( $release_id, $tag, $expected_fingerprint );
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
				'provenance_verified'   => true,
				'publication_immutable' => true,
			),
			'download'            => array(
				'url'             => 'https://provider.example.test/owner/repository/releases/download/' . rawurlencode( $tag ) . '/example.zip',
				'allowed_origins' => array( 'https://provider.example.test' ),
			),
		);
	}

	/** @param (callable(string, string): bool)|null $unresolved_attempt */
	private function prospective_facade( RepositoryProvider $provider, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?WordPressCorePackageExecutor $executor = null, ?WordPressUpdaterLock $lock = null, ?callable $unresolved_attempt = null, ?ActivityStore $activity = null, ?ManagedReleaseSourceBridge $release_bridge = null, bool $can_manage = true ): NativeProspectiveReleaseFacade {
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

	private function release_tracking_facade( PluginRepository $plugins, ThemeRepository $themes, RepositoryProvider $provider, ManagedReleaseStore $store, WordPressUpdaterLock $lock, RepositorySourceGuard $guard, ?ManagedReleaseSourceBridge $bridge = null ): NativeReleaseTrackingFacade {
		require_once dirname( __DIR__ ) . '/WordPress/ManagedReleaseRuntimeWordPressFunctions.php';
		$plugin_path = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example/example.php';
		self::make_dir( dirname( $plugin_path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write per-test temp Update URI header fixture.
		file_put_contents( $plugin_path, "<?php\n/*\nPlugin Name: Example\nUpdate URI: https://github.com/owner/repository\n*/\n" );
		$this->track_temp_path( $plugin_path );
		$bridge  ??= $this->release_bridge();
		$registry  = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, release_bridge: $bridge );

		return new NativeReleaseTrackingFacade( $plugins, $themes, $store, $registrar, $lock, $registry, source_guard: $guard, release_bridge: $bridge );
	}

	private static function release_fingerprint( string $tag = 'v1.2.3' ): string {
		return 'v2:' . hash( 'sha256', $tag . '|' . hash( 'sha256', self::FAKE_ARCHIVE_BYTES ) );
	}

	/** @return array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string} */
	private static function release_review( string $release_id = '42', string $package_root = 'example', string $main_file = 'example.php' ): array {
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

	private function operations( PluginRepository $plugins, ThemeRepository $themes, ?DeploymentCoordinator $deployments = null, ?WordPressUpdaterLock $lock = null, ?RepositorySourceGuard $guard = null, ?ActivityStore $activity = null ): PackageOperationService {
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

	/** @param (callable(): float)|null $verifier_clock */
	private function service( ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?RepositoryProvider $provider = null, ?PackageOperationService $operations = null, ?NativeProspectiveReleaseFacade $prospective = null, ?ManagedReleaseStore $store = null, ?SecretsFile $secrets = null, ?ActivityStore $activity = null, ?NativeReleaseTrackingFacade $tracking = null, ?callable $verifier_clock = null ): PortabilityApplicationService {
		$plugins  ??= $this->createStub( PluginRepository::class );
		$themes   ??= $this->createStub( ThemeRepository::class );
		$provider ??= $this->provider();
		$catalog    = new ProviderSecretPolicyCatalog();
		$registry   = new ProviderRegistry( array( $provider ), $catalog );
		$secrets  ??= new SecretsFile( null, array(), $catalog );
		$store    ??= new ManagedReleaseStore();

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes, $store ),
			new BlueprintRepositoryVerifier( $registry, $secrets, $verifier_clock ),
			$operations ?? $this->operations( $plugins, $themes, activity: $activity ),
			$secrets,
			$tracking,
			$store,
			$prospective,
			activity: $activity
		);
	}
}
