<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Internal/AnonymousLookupCooldownWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/WordPress/RuntimeReleaseProvider.php';
require_once dirname( __DIR__ ) . '/WordPress/RuntimeReleaseStore.php';
require_once dirname( __DIR__ ) . '/WordPress/RuntimeUpdaterFacade.php';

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
use RAN\Admin\ReleaseManagement\NativeManagedReleaseBrowser;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseReadUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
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
		$identity_failures = array(
			'release read unavailable' => new RepositoryReleaseReadUnavailable(
				'Repository identity mismatch.',
				409,
				null,
				new ProviderFailure( 'repository_identity_changed', 409 )
			),
			'provider request failed'  => new ProviderRequestFailed(
				new ProviderFailure( 'repository_identity_changed', 409 )
			),
		);

		foreach ( $identity_failures as $label => $exception ) {
			$facade     = $this->facade_for_inspect_exception( $exception );
			$nonce      = $facade->nonce_action( 'inspect_candidate', 'plugin', self::PLUGIN_ID, 1, 'stable' );
			$preflight  = $facade->inspect_candidate( 'plugin', self::PLUGIN_ID, 1, '101', 'v2.0.0', 'stable', $nonce );
			$operations = new ManagedReleaseBrowserOperations( new NativeManagedReleaseBrowser( $facade ), $facade );
			$browser    = $operations->inspect( 'plugin', self::PLUGIN_ID, 1, '101', 'v2.0.0', 'stable', $nonce, $nonce );

			self::assertInstanceOf( ReleaseTrackingPreflight::class, $preflight, $label );
			self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code(), $label );
			self::assertSame( 'repository_identity_changed', $preflight->reason_code(), $label );
			self::assertFalse( $preflight->ready(), $label );
			self::assertSame( 'unable_to_check', $browser['code'], $label );
			self::assertFalse( $browser['successful'], $label );
			self::assertSame( 'repository_identity_changed', $browser['data']['rejection_reason'] ?? null, $label );
		}

		$fail_closed_exceptions = array(
			'generic runtime'       => new RuntimeException( 'Unexpected provider error.' ),
			'read unavailable 5xx'  => new RepositoryReleaseReadUnavailable(
				'Upstream failure.',
				502,
				null,
				new ProviderFailure( 'http_5xx', 502 )
			),
			'request failed 5xx'    => new ProviderRequestFailed(
				new ProviderFailure( 'http_5xx', 502 )
			),
			'malformed unavailable' => new RepositoryReleaseReadUnavailable( 'No structured failure.' ),
		);

		foreach ( $fail_closed_exceptions as $label => $exception ) {
			$facade = $this->facade_for_inspect_exception( $exception );
			$nonce  = $facade->nonce_action( 'inspect_candidate', 'plugin', self::PLUGIN_ID, 1, 'stable' );

			self::assertNull(
				$facade->inspect_candidate( 'plugin', self::PLUGIN_ID, 1, '101', 'v2.0.0', 'stable', $nonce ),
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
			$activity   = new ActivityStore( $connection );
			$package    = $this->release_plugin();
			$registrar  = $this->registered_registrar( $package, $activity );
			$check_id   = str_repeat( (string) ( $index + 1 ), 32 );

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
				)
			);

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

			$connection = new InMemoryActivityConnection();
			$activity   = new ActivityStore( $connection );
			$package    = $this->release_plugin( $policy );
			$registrar  = $this->registered_registrar( $package, $activity );
			$plugins    = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes    = $this->createStub( ThemeRepository::class );
			$store     = new RuntimeReleaseStore(
				array( "plugin\0" . self::PLUGIN_ID => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			);
			$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
			$providers->seal();
			$report = static function () use ( $registrar ): array {
				$check_id = str_repeat( 'c', 32 );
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
						'reason'                    => 'repository_identity_changed',
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
					)
				);

				return array(
					'status'  => 'failed',
					'reason'  => 'repository_identity_changed',
					'offered' => false,
				);
			};

			$facade = new NativeReleaseTrackingFacade(
				$plugins,
				$themes,
				$store,
				$registrar,
				$this->updater_lock(),
				$providers,
				static fn (): bool => true,
				static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
				refresh_target: $report,
				metadata_eligible: static fn (): bool => true,
				source_guard: $this->repository_guard(),
				check_without_offer: $report
			);
			$nonce  = $facade->nonce_action( 'refresh', 'plugin', self::PLUGIN_ID, 1 );
			$result = $facade->refresh( 'plugin', self::PLUGIN_ID, 1, $nonce );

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
			self::assertSame( '0 of 8 ready', $readiness['badge_label'], $label );
			self::assertSame( 'high', $readiness['badge_intent'], $label );
			self::assertSame( 'repository_access', $readiness['gates'][0]['key'], $label );
			self::assertSame( 'is-error', $readiness['gates'][0]['state'], $label );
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

		foreach ( array( 'repository_identity_changed', 'rate_limited' ) as $code ) {
			$lines = $method->invoke(
				null,
				array(
					'last_check_outcome' => 'failed',
					'last_check_code'    => $code,
				)
			);
			self::assertIsArray( $lines );
			self::assertSame( 'failed', $lines['last_check_outcome'] );
			self::assertSame( $code, $lines['last_check_code'] );
		}

		$unknown = $method->invoke(
			null,
			array(
				'last_check_outcome' => 'failed',
				'last_check_code'    => 'unexpected_private_reason',
			)
		);
		self::assertIsArray( $unknown );
		self::assertSame( 'Unknown', $unknown['last_check_code'] );
	}

	private function load_runtime_registrar_stubs(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/InMemoryActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Storage/StorageTestEnvironment.php';
		require_once dirname( __DIR__ ) . '/WordPress/ManagedReleaseRuntimeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/WordPress/ManagedReleaseActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_storage_test_options'] = array();
	}

	private function facade_for_inspect_exception( Throwable $exception ): NativeReleaseTrackingFacade {
		$package = $this->release_plugin();
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0" . self::PLUGIN_ID => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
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
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers, source_guard: $this->repository_guard() );

		return new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			source_guard: $this->repository_guard()
		);
	}

	private function registered_registrar( Package $package, ActivityStore $activity ): ManagedReleaseTargetRegistrar {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::PLUGIN_ID => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0" . self::PLUGIN_ID => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			$this->updater_lock(),
			$providers,
			source_guard: $this->repository_guard(),
			activity: $activity
		);
		$registrar->register();

		return $registrar;
	}

	private function repository_guard(): RepositorySourceGuard {
		$database = new class( self::PLUGIN_ID ) {
			public string $last_error = '';

			public function __construct( private string $plugin_id ) {}

			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );

				return $arguments;
			}

			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );

				return array(
					(object) array(
						'type'                   => '1',
						'package'                => $this->plugin_id,
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				);
			}
		};

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}

	private function release_plugin( DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): Package {
		$package = $this->createStub( AbstractPackage::class );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_identifier' )->willReturn( self::PLUGIN_ID );
		$package->method( 'get_slug' )->willReturn( 'example' );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', 'owner/example', '123456789', 'main' )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( '123456789' );
		$package->method( 'get_credential_id' )->willReturn( '' );
		$package->method( 'get_private' )->willReturn( false );
		$package->method( 'get_version' )->willReturn( '1.0.0' );
		$package->method( 'get_subdirectory' )->willReturn( null );

		return $package;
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
		return new class() extends WordPressUpdaterLock {
			public function acquire( string $owner_operation = self::DEFAULT_OPERATION ): string {
				unset( $owner_operation );

				return '1795000000.' . str_repeat( '0', 27 );
			}

			public function release( string $token ): bool {
				unset( $token );

				return true;
			}
		};
	}
}
