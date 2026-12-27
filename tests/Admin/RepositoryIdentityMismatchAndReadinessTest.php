<?php
/**
 * Unit tests for repository identity mismatch handling across preflight, registrar, refresh, readiness, and support reports.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/RuntimeReleaseProvider.php';
require_once dirname( __DIR__ ) . '/WordPress/RuntimeReleaseStore.php';
require_once dirname( __DIR__ ) . '/WordPress/RuntimeUpdaterFacade.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ManagedReleaseBrowserOperations;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Tests\WordPress\RuntimeReleaseProvider;
use RAN\Tests\WordPress\RuntimeReleaseStore;
use RAN\Troubleshooting\SupportReport;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class RepositoryIdentityMismatchAndReadinessTest extends TestCase {
	private const PLUGIN_ID = 'example/example.php';

	public function test_release_tracking_preflight_accepts_repository_identity_changed_reason_code(): void {
		self::assertContains( 'repository_identity_changed', ReleaseTrackingPreflight::reason_codes() );

		$preflight = new ReleaseTrackingPreflight(
			ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
			'example',
			reason_code: 'repository_identity_changed'
		);

		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame( 'repository_identity_changed', $preflight->reason_code() );
		self::assertFalse( $preflight->ready() );

		$this->expectException( InvalidArgumentException::class );
		new ReleaseTrackingPreflight(
			ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
			'example',
			reason_code: 'unknown_identity_reason'
		);
	}

	public function test_inspect_candidate_surfaces_repository_identity_changed_and_fails_closed_for_other_errors(): void {
		$facade     = $this->facade_for_inspect_exception(
			new ProviderRequestFailed( new ProviderFailure( 'repository_identity_changed', 409 ) )
		);
		$scope      = $facade->nonce_action( 'inspect_candidate', 'plugin', self::PLUGIN_ID, 1, 'stable' );
		$preflight  = $facade->inspect_candidate( 'plugin', self::PLUGIN_ID, 1, '101', 'v2.0.0', 'stable' );
		$operations = new ManagedReleaseBrowserOperations( $facade );
		$browser    = $operations->inspect( 'plugin', self::PLUGIN_ID, 1, '101', 'v2.0.0', 'stable', $scope );

		self::assertInstanceOf( ReleaseTrackingPreflight::class, $preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame( 'repository_identity_changed', $preflight->reason_code() );
		self::assertFalse( $preflight->ready() );
		self::assertSame( 'unable_to_check', $browser['code'] );
		self::assertFalse( $browser['successful'] );
		self::assertSame( 'repository_identity_changed', $browser['data']['rejection_reason'] ?? null );

		$fail_closed_exceptions = array(
			'generic runtime'    => new RuntimeException( 'Unexpected provider error.' ),
			'request failed 5xx' => new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 502 ) ),
		);
		foreach ( $fail_closed_exceptions as $label => $exception ) {
			self::assertNull(
				$this->facade_for_inspect_exception( $exception )->inspect_candidate( 'plugin', self::PLUGIN_ID, 1, '101', 'v2.0.0', 'stable' ),
				$label
			);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_records_repository_identity_changed_and_rate_limited_check_completions(): void {
		$this->load_runtime_registrar_stubs();
		foreach ( array( 'repository_identity_changed', 'rate_limited' ) as $index => $reason ) {
			$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

			$connection = new InMemoryActivityConnection();
			$registrar  = $this->registered_registrar( $this->release_plugin(), new ActivityStore( $connection ) );
			$this->record_failed_check( $registrar, str_repeat( (string) ( $index + 1 ), 32 ), $reason );

			self::assertSame(
				array(
					'status' => 'failed',
					'reason' => $reason,
				),
				$registrar->check_outcome( 'plugin', self::PLUGIN_ID ),
				$reason
			);
			$last_check = $registrar->last_check( 'plugin', self::PLUGIN_ID );
			self::assertIsArray( $last_check, $reason );
			self::assertSame( 'failed', $last_check['status'], $reason );
			self::assertSame( $reason, $last_check['reason'], $reason );
			self::assertCount( 1, $connection->rows, $reason );
			self::assertSame( 'failed', $connection->rows[0]['status'], $reason );
			self::assertSame( $reason, $connection->rows[0]['reason'], $reason );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_refresh_maps_repository_identity_changed_cleanly_for_enabled_and_disabled_packages(): void {
		$this->load_runtime_registrar_stubs();
		foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED ) as $policy ) {
			$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

			$package   = $this->release_plugin( $policy );
			$registrar = $this->registered_registrar( $package, new ActivityStore( new InMemoryActivityConnection() ) );
			$providers = $this->sealed_providers();
			$report    = function () use ( $registrar ): array {
				$this->record_failed_check( $registrar, str_repeat( 'c', 32 ), 'repository_identity_changed' );

				return array(
					'status'  => 'failed',
					'reason'  => 'repository_identity_changed',
					'offered' => false,
				);
			};

			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$GLOBALS['ran_booster_dashboard_test_filters']    = array(
				'ran_wp_release_updater_refresh_target_v1' => array( $report ),
				'ran_wp_release_updater_check_releases_v1' => array( $report ),
			);

			$facade = new NativeReleaseTrackingFacade(
				$this->plugin_repository( $package ),
				$this->createStub( ThemeRepository::class ),
				$this->release_store(),
				$registrar,
				$this->updater_lock(),
				$providers,
				source_guard: $this->repository_guard()
			);
			try {
				$result = $facade->refresh( 'plugin', self::PLUGIN_ID, 1 );
			} finally {
				unset(
					$GLOBALS['ran_booster_dashboard_test_filters'],
					$GLOBALS['ran_booster_dashboard_test_transients']
				);
			}

			self::assertFalse( $result->successful(), $policy->value );
			self::assertSame( 'refresh_check_failed', $result->code(), $policy->value );
			self::assertSame( 'repository_identity_changed', $result->check_reason(), $policy->value );
		}
	}

	public function test_release_readiness_projects_repository_identity_changed_and_consistent_x_of_y_ready_badge(): void {
		$status = $this->release_status();

		$mismatch_cases = array(
			'stored last check reason' => array(
				'last_check' => array(
					'id'         => 14,
					'status'     => 'failed',
					'reason'     => 'repository_identity_changed',
					'checked_at' => 1795000000,
				),
				'context'    => array(),
			),
			'failure reason'           => array(
				'last_check' => null,
				'context'    => array( 'failure_reason' => 'repository_identity_changed' ),
			),
			'failure code'             => array(
				'last_check' => null,
				'context'    => array( 'failure_code' => 'repository_identity_changed' ),
			),
			'provider changed code'    => array(
				'last_check' => null,
				'context'    => array( 'failure_code' => 'provider_repository_changed' ),
			),
		);

		foreach ( $mismatch_cases as $label => $case ) {
			$readiness = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$case['last_check'],
				DeploymentPolicy::MANUAL,
				null,
				$case['context']
			);

			self::assertFalse( $readiness['is_ready'], $label );
			self::assertSame( '1 of 8 ready', $readiness['badge_label'], $label );
			self::assertSame( 'high', $readiness['badge_intent'], $label );
			self::assertSame( 'repository_access', $readiness['gates'][0]['key'], $label );
			self::assertSame( 'is-error', $readiness['gates'][0]['state'], $label );
			self::assertSame( 'is-ok', $readiness['gates'][1]['state'], $label );
			self::assertSame(
				'The live repository no longer matches the saved repository identity.',
				$readiness['gates'][0]['message'],
				$label
			);
		}

		$ready = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			array(
				'id'         => 15,
				'status'     => 'succeeded',
				'reason'     => 'no_newer_candidate',
				'checked_at' => 1795000000,
			),
			DeploymentPolicy::MANUAL
		);
		self::assertTrue( $ready['is_ready'] );
		self::assertSame( 8, $ready['passed_count'] );
		self::assertSame( 8, $ready['total_count'] );
		self::assertSame( '8 of 8 ready', $ready['badge_label'] );
		self::assertNotSame( 'Ready', $ready['badge_label'] );
		self::assertSame( 'stable', $ready['badge_intent'] );

		$install_ready = PackageStatusProjection::release_readiness(
			'install_form',
			'plugin',
			null,
			null,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array( 'checked' => true )
		);
		self::assertTrue( $install_ready['is_ready'] );
		self::assertSame( 7, $install_ready['passed_count'] );
		self::assertSame( 7, $install_ready['total_count'] );
		self::assertSame( '7 of 7 ready', $install_ready['badge_label'] );
		self::assertSame( 'stable', $install_ready['badge_intent'] );
	}

	public function test_support_report_preserves_repository_identity_changed_and_rate_limited_last_check_codes(): void {
		$method = new ReflectionMethod( SupportReport::class, 'core_update_lines' );

		foreach ( array(
			'repository_identity_changed' => 'repository_identity_changed',
			'rate_limited'                => 'rate_limited',
			'unexpected_private_reason'   => 'Unknown',
		) as $input_code => $expected_code ) {
			$lines = $method->invoke(
				null,
				array(
					'last_check_outcome' => 'failed',
					'last_check_code'    => $input_code,
				)
			);
			self::assertIsArray( $lines, $input_code );
			self::assertSame( 'failed', $lines['last_check_outcome'], $input_code );
			self::assertSame( $expected_code, $lines['last_check_code'], $input_code );
		}
	}

	private function load_runtime_registrar_stubs(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/InMemoryActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Storage/StorageTestEnvironment.php';
		require_once dirname( __DIR__ ) . '/WordPress/ManagedReleaseRuntimeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_storage_test_options'] = array();
	}

	private function record_failed_check( ManagedReleaseTargetRegistrar $registrar, string $check_id, string $reason ): void {
		$registrar->activity_check_started(
			array(
				'check_id'            => $check_id,
				'network_id'          => 1,
				'blog_id'             => 1,
				'target_type'         => 'plugin',
				'installed_identity'  => self::PLUGIN_ID,
				'provider_code'       => 'github',
				'repository_identity' => '123456789',
				'channel'             => 'stable',
				'binding_hash'        => str_repeat( 'b', 64 ),
			)
		);
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $check_id,
				'status'                    => 'failed',
				'reason'                    => $reason,
				'relationship'              => null,
				'installed_version'         => '1.0.0',
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array(),
				'fault'                     => null,
			)
		);
	}

	private function facade_for_inspect_exception( Throwable $exception ): NativeReleaseTrackingFacade {
		$plugins   = $this->plugin_repository( $this->release_plugin() );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = $this->release_store();
		$lock      = $this->updater_lock();
		$providers = new ProviderRegistry(
			array(
				new RuntimeReleaseProvider(
					inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $exception ): RepositoryReleaseInspection {
						unset( $type, $repository, $release_id, $tag, $channel );
						throw $exception;
					}
				),
			)
		);
		$bridge    = RuntimeReleaseProvider::bridge( $providers );
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers, source_guard: $this->repository_guard(), release_bridge: $bridge );

		return new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			source_guard: $this->repository_guard(),
			release_bridge: $bridge
		);
	}

	private function registered_registrar( Package $package, ActivityStore $activity ): ManagedReleaseTargetRegistrar {
		$themes    = $this->createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) );
		$providers = $this->sealed_providers();
		$registrar = new ManagedReleaseTargetRegistrar(
			$this->plugin_repository( $package, true ),
			$themes,
			$this->release_store(),
			$this->updater_lock(),
			$providers,
			source_guard: $this->repository_guard(),
			activity: $activity,
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		return $registrar;
	}

	private function plugin_repository( Package $package, bool $include_all = false ): PluginRepository {
		$map = array( 'booster_plugin_from_file' => $package );
		if ( $include_all ) {
			$map['all_deployment_plugins'] = array( self::PLUGIN_ID => $package );
		}

		return $this->createConfiguredStub( PluginRepository::class, $map );
	}

	private function release_store(): RuntimeReleaseStore {
		return new RuntimeReleaseStore(
			array( "plugin\0" . self::PLUGIN_ID => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
	}

	private function sealed_providers(): ProviderRegistry {
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();

		return $providers;
	}

	private function repository_guard(): RepositorySourceGuard {
		$database       = new RepositorySourceGuardDatabase();
		$database->rows = array(
			(object) array(
				'type'                   => '1',
				'package'                => self::PLUGIN_ID,
				'source'                 => PackageSource::RELEASE_ASSET->value,
				'provider'               => 'gh',
				'provider_repository_id' => '123456789',
			),
		);

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}

	private function release_plugin( DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): Package {
		return $this->createConfiguredStub(
			AbstractPackage::class,
			array(
				'get_adoption_token'         => 'gh:123456789:11111111-1111-4111-8111-111111111111',
				'get_identifier'             => self::PLUGIN_ID,
				'get_slug'                   => 'example',
				'get_deployment_policy'      => $policy,
				'get_source'                 => PackageSource::RELEASE_ASSET,
				'get_source_revision'        => 1,
				'get_provider_code'          => 'gh',
				'get_repository'             => new ManagedRepository( 'gh', 'owner/example', '123456789', 'main' ),
				'get_provider_repository_id' => '123456789',
				'get_credential_id'          => '',
				'get_private'                => false,
				'get_version'                => '1.0.0',
				'get_subdirectory'           => null,
			)
		);
	}

	private function release_status(): ReleaseTrackingStatus {
		return new ReleaseTrackingStatus(
			'plugin',
			self::PLUGIN_ID,
			'release_asset',
			1,
			'123456789',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ),
			null,
			'example',
			'1.0.0',
			'1.0.0',
			false,
			'2026-11-18T11:06:40+00:00',
			'',
			'',
			'stable'
		);
	}

	private function updater_lock(): WordPressUpdaterLock {
		return $this->createConfiguredStub(
			WordPressUpdaterLock::class,
			array(
				'acquire' => '1795000000.' . str_repeat( '0', 27 ),
				'release' => true,
			)
		);
	}
}
