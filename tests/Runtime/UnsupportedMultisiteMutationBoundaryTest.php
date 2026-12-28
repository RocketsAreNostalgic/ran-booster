<?php
/**
 * Unit tests proving managed mutations and background entry points fail closed on Multisite.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Runtime;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\ExtensionInstaller;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\PackageArtifactLimit;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookController;
use RAN\Webhook\WebhookProcessor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;

/** Verifies that managed mutations, facades, storage seams, workers, webhooks, and extension installs fail closed on Multisite. */
final class UnsupportedMultisiteMutationBoundaryTest extends TestCase {
	use CapturesBoosterLog;

	private Database $database;
	private PluginRepository $plugins;
	private ThemeRepository $themes;
	private ProviderRegistry $providers;
	private WordPressUpdaterLock $lock;
	private ManagedReleaseStore $release_store;
	private DeploymentAttemptRepository $attempts;
	private WordPressWorkerWakeup $wakeup;
	private SecretsFile $secrets;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multisite_mutation_boundaries_fail_closed(): void {
		self::assertFalse( function_exists( 'is_multisite' ) );
		self::assertFalse( function_exists( 'RAN\\Runtime\\is_multisite' ) );

		require_once dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';

		try {
			foreach (
				array(
					$this->assert_runtime_support_selects_unsupported_mode( ... ),
					$this->assert_managed_release_registration_reads_no_packages_or_credentials( ... ),
					$this->assert_prospective_facade_rejects_before_authorization( ... ),
					$this->assert_release_tracking_mutations_reject_before_authorization_or_storage( ... ),
					$this->assert_release_tracking_status_reads_are_unavailable_before_storage( ... ),
					$this->assert_removal_and_managed_release_persistence_reject_before_storage( ... ),
					$this->assert_transporter_entry_points_reject_before_authorization_archives_or_storage( ... ),
					$this->assert_lowest_storage_and_attempt_mutation_seams_reject_direct_calls( ... ),
					$this->assert_stale_worker_cannot_claim_or_transition_attempt( ... ),
					$this->assert_webhook_processing_stays_unavailable_for_direct_route_registration( ... ),
					// Phases below load additional WordPress doubles; keep log capture (WordPressTestStubs) last so get_option() stays undefined for ExtensionInstaller.
					$this->assert_extension_installer_refuses_before_download_lock_or_executor( ... ),
					$this->assert_package_operations_and_queued_work_reject_before_repositories_or_attempts( ... ),
				) as $phase
			) {
				$this->reset_phase_state();
				$phase();
				self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'], 'Capabilities must not be checked on unsupported Multisite.' );
			}
		} finally {
			$this->stop_log_capture();
			$this->clear_ran_booster_globals();
		}
	}

	private function reset_phase_state(): void {
		$this->clear_ran_booster_globals();
		$GLOBALS['ran_booster_rest_routes']            = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();

		$this->database      = new Database();
		$guard_database      = new class() extends Database {
			public function maybe_upgrade(): void {
				throw new \LogicException( 'Storage lifecycle must not be reached on unsupported Multisite.' );
			}
		};
		$this->plugins       = new PluginRepository( $this->database );
		$this->themes        = new ThemeRepository( $this->database );
		$this->providers     = new ProviderRegistry( array() );
		$this->lock          = new WordPressUpdaterLock();
		$this->release_store = new ManagedReleaseStore( null, $guard_database );
		$this->attempts      = new DeploymentAttemptRepository( null, 'wp_ran_booster_deployment_attempts', database_lifecycle: $guard_database );
		$this->wakeup        = new WordPressWorkerWakeup( $this->attempts );
		$this->secrets       = new SecretsFile( null, array() );
	}

	private function clear_ran_booster_globals(): void {
		foreach ( array_keys( $GLOBALS ) as $global_key ) {
			if ( is_string( $global_key ) && str_starts_with( $global_key, 'ran_booster_' ) ) {
				unset( $GLOBALS[ $global_key ] );
			}
		}
	}

	private function assert_runtime_support_selects_unsupported_mode(): void {
		self::assertSame( RuntimeSupport::MULTISITE_UNSUPPORTED, RuntimeSupport::current() );
		self::assertFalse( RuntimeSupport::current()->allows_managed_operations() );
		$this->assert_unsupported_runtime( static fn () => RuntimeSupport::assert_managed_operations_allowed(), 'Runtime support must reject managed operations on unsupported Multisite.' );
	}

	private function assert_managed_release_registration_reads_no_packages_or_credentials(): void {
		$registrar = new ManagedReleaseTargetRegistrar( $this->plugins, $this->themes, $this->release_store, $this->lock, $this->providers );

		$registrar->register();

		self::assertNull( $registrar->target( 'plugin', 'example/example.php' ) );
		self::assertSame( '', $registrar->failure_code( 'plugin', 'example/example.php' ) );
		self::assertSame( '', $registrar->failure_code( 'plugin', '*' ) );
	}

	private function assert_prospective_facade_rejects_before_authorization(): void {
		$facade  = new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $this->providers ),
			new WordPressCorePackageExecutor(),
			$this->plugins,
			$this->themes,
			$this->lock,
			$this->providers,
			static fn (): never => throw new \RuntimeException( 'Capabilities must not be checked.' )
		);
		$results = array(
			$facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/repo', 'stable' ),
			$facade->inspect( 'plugin', array(), '1', 'v1.0.0', 'stable' ),
			$facade->install( 'plugin', array(), '1', 'v1.0.0', str_repeat( 'a', 64 ), 'stable' ),
		);

		foreach ( $results as $result ) {
			self::assertInstanceOf( ProspectiveReleaseResult::class, $result );
			self::assertFalse( $result->successful() );
			self::assertSame( UnsupportedRuntimeException::ERROR_CODE, $result->code() );
			self::assertSame( array(), $result->data() );
		}
	}

	private function assert_release_tracking_mutations_reject_before_authorization_or_storage(): void {
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$facade                                        = $this->release_tracking_facade();
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable' ) );
		$results = array(
			$facade->enable( 'plugin', 'example/example.php', 1, 'stable' ),
			$facade->change_channel( 'plugin', 'example/example.php', 1, 'prerelease' ),
			$facade->refresh( 'plugin', 'example/example.php', 1 ),
			$facade->return_to_branch( 'plugin', 'example/example.php', 1 ),
		);

		foreach ( $results as $result ) {
			self::assertFalse( $result->successful() );
			self::assertSame( UnsupportedRuntimeException::ERROR_CODE, $result->code() );
			self::assertSame( 'Release tracking is unavailable on WordPress Multisite.', $result->message() );
		}
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'], 'Capabilities must not be checked on unsupported Multisite.' );
	}

	private function assert_release_tracking_status_reads_are_unavailable_before_storage(): void {
		$facade = $this->release_tracking_facade();

		$this->assert_unsupported_runtime( static fn (): mixed => $facade->status( 'plugin', 'example/example.php' ), 'A retained release facade must not read status on unsupported Multisite.' );
		$this->assert_unsupported_runtime( static fn (): mixed => $facade->statuses( 'plugin', array( 'example/example.php' ) ), 'A retained release facade must not read statuses on unsupported Multisite.' );
	}

	private function assert_removal_and_managed_release_persistence_reject_before_storage(): void {
		$removal = $this->package_removal_service();
		$unlink  = $this->unlink_operation();

		$this->assert_unsupported_runtime( static fn (): mixed => $removal->execute( $unlink ), 'Package removal must be unavailable.' );
		$this->assert_unsupported_runtime(
			fn (): bool => $this->release_store->transition( 'plugin', 'example/example.php', PackageSource::BRANCH, 1, PackageSource::RELEASE_ASSET, new ManagedReleaseConfiguration( 'example', 'example.php' ), 1, 'gh:fixture:11111111-1111-4111-8111-111111111111' ),
			'Managed release persistence must be unavailable.'
		);
	}

	private function assert_transporter_entry_points_reject_before_authorization_archives_or_storage(): void {
		$controller = new PortabilityController(
			new ManagedPackageBlueprintExporter( $this->plugins, $this->themes, $this->secrets, $this->release_store ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $this->plugins, $this->themes ),
				new BlueprintRepositoryVerifier( $this->providers, $this->secrets ),
				$this->package_operation_service(),
				$this->secrets,
				release_store: $this->release_store,
				providers: $this->providers
			),
			new ProviderSettingsPresenter( $this->providers, $this->secrets, new CredentialUsageReader( null, null, $this->database ) )
		);

		foreach (
			array(
				static fn (): mixed => $controller->handle_export(),
				static fn (): mixed => $controller->handle_preview(),
				static fn (): mixed => $controller->handle_apply(),
			) as $entry_point
		) {
			$this->assert_unsupported_runtime( $entry_point, 'Transporter must be unavailable.' );
		}
	}

	private function assert_lowest_storage_and_attempt_mutation_seams_reject_direct_calls(): void {
		$entry_points = array(
			fn (): mixed => $this->plugins->recover_unlink(
				'example/example.php',
				'gh:repository-id:12345678-1234-4234-8234-123456789abc',
				'unused-digest',
				static function (): void {
					self::fail( 'Unsupported runtime reached the storage guard.' );
				}
			),
			fn (): mixed => $this->attempts->claim_next(),
			fn () => $this->database->maybe_upgrade(),
		);

		foreach ( $entry_points as $entry_point ) {
			$this->assert_unsupported_runtime( $entry_point, 'The lowest mutation seam must be unavailable.' );
		}
	}

	private function assert_stale_worker_cannot_claim_or_transition_attempt(): void {
		$worker = new DeploymentWorker( $this->attempts, $this->deployment_coordinator(), $this->wakeup );

		self::assertSame(
			array(
				'status'        => 'unavailable',
				'runner_status' => 'not_required',
			),
			$worker->run_once()
		);
	}

	private function assert_webhook_processing_stays_unavailable_for_direct_route_registration(): void {
		$processor = new WebhookProcessor( $this->providers, $this->deployment_coordinator(), new SignedWebhookVerifier( $this->secrets ) );
		$response  = $processor->handle(
			'gh',
			static fn (): array => array(
				'body'    => 'credential-canary',
				'headers' => array(),
			)
		);

		self::assertSame( 503, $response->get_status() );
		self::assertSame(
			array( 'message' => 'Webhook processing is unavailable on WordPress Multisite.' ),
			$response->get_data()
		);

		( new WebhookController( $processor ) )->register_routes();
		self::assertCount( 1, $GLOBALS['ran_booster_rest_routes'] );
		self::assertSame( 'ran-booster/v1', $GLOBALS['ran_booster_rest_routes'][0]['namespace'] );
	}

	private function assert_extension_installer_refuses_before_download_lock_or_executor(): void {
		// The installer's WordPress doubles load their own RAN\Runtime\is_multisite(); keep it reporting Multisite.
		self::assertFalse( function_exists( 'RAN\\Runtime\\is_multisite' ) );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		require_once dirname( __DIR__ ) . '/Admin/ExtensionInstallerWordPressFunctions.php';
		self::assertFalse( RuntimeSupport::current()->allows_managed_operations() );
		$catalogue_reads = 0;
		$installer       = new ExtensionInstaller(
			$this->lock,
			new WordPressCorePackageExecutor(),
			static function () use ( &$catalogue_reads ): array {
				++$catalogue_reads;
				return array(
					array(
						'id'              => 'example',
						'plugin'          => 'example/example.php',
						'release_version' => '1.0.0',
						'asset_url'       => 'https://example.test/example.zip',
						'asset_sha256'    => str_repeat( 'a', 64 ),
						'compatible'      => true,
						'state'           => 'Not installed',
					),
				);
			}
		);

		$temp_dir = sys_get_temp_dir() . '/ran-booster-multisite-ext-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		self::assertTrue( mkdir( $temp_dir, 0700 ) );
		$GLOBALS['ran_booster_extension_test_temp_dir']   = $temp_dir;
		$GLOBALS['ran_booster_extension_test_temp_paths'] = array();
		$GLOBALS['ran_booster_extension_test_download']   = 'multisite-guard-canary';

		try {
			self::assertSame( 'failed', $installer->install( 'example' ) );
			self::assertSame( 1, $catalogue_reads );
			// The download runs before the lock and the executor, so neither was reached.
			self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS );
			self::assertSame( array(), $GLOBALS['ran_booster_extension_test_temp_paths'] );
		} finally {
			unset(
				$GLOBALS['ran_booster_extension_test_temp_dir'],
				$GLOBALS['ran_booster_extension_test_temp_paths'],
				$GLOBALS['ran_booster_extension_test_download'],
				$GLOBALS['ran_booster_extension_test_url'],
				$GLOBALS['ran_booster_extension_test_limit'],
				$GLOBALS['ran_booster_extension_test_requests']
			);
			$this->remove_temp_directory( $temp_dir );
		}
	}

	private function assert_package_operations_and_queued_work_reject_before_repositories_or_attempts(): void {
		// The installer phase loaded RAN\Runtime\is_multisite(), which reads this global after reset_phase_state() clears it.
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;

		$service     = $this->package_operation_service();
		$coordinator = $this->deployment_coordinator();
		$unlink      = $this->unlink_operation();

		$this->start_log_capture();
		try {
			$this->assert_unsupported_runtime( static fn (): array => $service->execute( $unlink ), 'Package operations must be unavailable.' );
			self::assertSame(
				array( '[ran-booster] mutation guard blocked deployment {"step":"single_site_guard","event":"multisite_blocked"}' ),
				$this->captured_log_lines()
			);
			$this->assert_unsupported_runtime( static fn (): array => $coordinator->queue_manual_updates( array() ), 'Queued mutations must be unavailable.' );
			$this->assert_unsupported_runtime( fn (): mixed => $coordinator->execute_claimed( $this->deployment_attempt() ), 'Claimed execution must be unavailable.' );
		} finally {
			$this->stop_log_capture();
		}
	}

	private function release_tracking_facade(): NativeReleaseTrackingFacade {
		return new NativeReleaseTrackingFacade(
			$this->plugins,
			$this->themes,
			$this->release_store,
			new ManagedReleaseTargetRegistrar( $this->plugins, $this->themes, $this->release_store, $this->lock, $this->providers ),
			$this->lock,
			$this->providers
		);
	}

	private function deployment_coordinator(): DeploymentCoordinator {
		return new DeploymentCoordinator(
			$this->attempts,
			$this->plugins,
			$this->themes,
			$this->providers,
			$this->wakeup,
			'/tmp/ran-booster-multisite-quarantine-maintenance',
			$this->lock
		);
	}

	private function package_removal_service(): PackageRemovalService {
		return new PackageRemovalService( $this->plugins, $this->themes, $this->createStub( PackageRemovalGateway::class ), $this->attempts, $this->lock );
	}

	private function package_operation_service(): PackageOperationService {
		return new PackageOperationService( $this->plugins, $this->themes, $this->deployment_coordinator(), $this->package_removal_service(), $this->lock );
	}

	private function unlink_operation(): PackageOperation {
		return PackageOperation::from_input(
			'unlink-plugin',
			array(
				'file'                     => 'example/example.php',
				'confirm_package_removal'  => '1',
				'expected_source_revision' => '1',
				'expected_adoption_token'  => 'gh:fixture:11111111-1111-4111-8111-111111111111',
			)
		);
	}

	private function deployment_attempt(): DeploymentAttempt {
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES );

		return DeploymentAttempt::from_database(
			array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( 'a', 32 ),
				'source'                  => 'manual',
				'operation'               => 'install',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 0,
				'provider'                => 'gh',
				'provider_repository_id'  => '123',
				'requested_ref'           => 'main',
				'state'                   => 'running',
				'request_json'            => $request->to_json(),
				'created_at'              => '2026-01-01 00:00:00',
			)
		);
	}

	/** @param callable(): mixed $operation */
	private function assert_unsupported_runtime( callable $operation, string $message ): void {
		try {
			$operation();
		} catch ( UnsupportedRuntimeException ) {
			$this->addToAssertionCount( 1 );
			return;
		}

		self::fail( $message );
	}

	private function remove_temp_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
				self::assertTrue( rmdir( $entry->getPathname() ) );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
				self::assertTrue( unlink( $entry->getPathname() ) );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
		self::assertTrue( rmdir( $directory ) );
	}
}
