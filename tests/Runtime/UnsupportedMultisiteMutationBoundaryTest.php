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
use RAN\Tests\Support\AssertsExceptions;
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
	use AssertsExceptions;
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
			foreach ( array(
				$this->assert_runtime_support_and_registration_boundaries( ... ),
				$this->assert_prospective_and_release_tracking_boundaries( ... ),
				$this->assert_storage_transporter_and_removal_boundaries( ... ),
				$this->assert_worker_and_webhook_boundaries( ... ),
				// Phases below load additional WordPress doubles; keep log capture (WordPressTestStubs) last so get_option() stays undefined for ExtensionInstaller.
				$this->assert_extension_installer_refuses_before_download_lock_or_executor( ... ),
				$this->assert_package_operations_and_queued_work_reject_before_repositories_or_attempts( ... ),
			) as $phase ) {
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

	private function assert_runtime_support_and_registration_boundaries(): void {
		self::assertSame( RuntimeSupport::MULTISITE_UNSUPPORTED, RuntimeSupport::current() );
		self::assertFalse( RuntimeSupport::current()->allows_managed_operations() );
		self::assert_throws( UnsupportedRuntimeException::class, static fn () => RuntimeSupport::assert_managed_operations_allowed(), 'Runtime support must reject managed operations on unsupported Multisite.' );

		$registrar = new ManagedReleaseTargetRegistrar( $this->plugins, $this->themes, $this->release_store, $this->lock, $this->providers );
		$registrar->register();
		self::assertNull( $registrar->target( 'plugin', 'example/example.php' ) );
		self::assertSame( '', $registrar->failure_code( 'plugin', 'example/example.php' ) );
		self::assertSame( '', $registrar->failure_code( 'plugin', '*' ) );
	}

	private function assert_prospective_and_release_tracking_boundaries(): void {
		$prospective = new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $this->providers ),
			new WordPressCorePackageExecutor(),
			$this->plugins,
			$this->themes,
			$this->lock,
			$this->providers,
			static fn (): never => throw new \RuntimeException( 'Capabilities must not be checked.' )
		);
		foreach ( array(
			$prospective->list_candidates_for_repository( 'plugin', 'gh', 'owner/repo', 'stable' ),
			$prospective->inspect( 'plugin', array(), '1', 'v1.0.0', 'stable' ),
			$prospective->install( 'plugin', array(), '1', 'v1.0.0', str_repeat( 'a', 64 ), 'stable' ),
		) as $result ) {
			self::assertInstanceOf( ProspectiveReleaseResult::class, $result );
			self::assertFalse( $result->successful() );
			self::assertSame( UnsupportedRuntimeException::ERROR_CODE, $result->code() );
			self::assertSame( array(), $result->data() );
		}

		$tracking = new NativeReleaseTrackingFacade(
			$this->plugins,
			$this->themes,
			$this->release_store,
			new ManagedReleaseTargetRegistrar( $this->plugins, $this->themes, $this->release_store, $this->lock, $this->providers ),
			$this->lock,
			$this->providers
		);
		self::assertNull( $tracking->preflight( 'plugin', 'example/example.php', 1, 'stable' ) );
		foreach ( array(
			$tracking->enable( 'plugin', 'example/example.php', 1, 'stable' ),
			$tracking->change_channel( 'plugin', 'example/example.php', 1, 'prerelease' ),
			$tracking->refresh( 'plugin', 'example/example.php', 1 ),
			$tracking->return_to_branch( 'plugin', 'example/example.php', 1 ),
		) as $result ) {
			self::assertFalse( $result->successful() );
			self::assertSame( UnsupportedRuntimeException::ERROR_CODE, $result->code() );
			self::assertSame( 'Release tracking is unavailable on WordPress Multisite.', $result->message() );
		}

		$this->assert_all_unsupported(
			array(
				'A retained release facade must not read status on unsupported Multisite.'   => static fn (): mixed => $tracking->status( 'plugin', 'example/example.php' ),
				'A retained release facade must not read statuses on unsupported Multisite.' => static fn (): mixed => $tracking->statuses( 'plugin', array( 'example/example.php' ) ),
			)
		);
	}

	private function assert_storage_transporter_and_removal_boundaries(): void {
		$removal    = $this->package_removal_service();
		$unlink     = $this->unlink_operation();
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

		$this->assert_all_unsupported(
			array(
				'Package removal must be unavailable.'     => static fn (): mixed => $removal->execute( $unlink ),
				'Managed release persistence must be unavailable.' => fn (): bool => $this->release_store->transition( 'plugin', 'example/example.php', PackageSource::BRANCH, 1, PackageSource::RELEASE_ASSET, new ManagedReleaseConfiguration( 'example', 'example.php' ), 1, 'gh:fixture:11111111-1111-4111-8111-111111111111' ),
				'Transporter export must be unavailable.'  => static fn (): mixed => $controller->handle_export(),
				'Transporter preview must be unavailable.' => static fn (): mixed => $controller->handle_preview(),
				'Transporter apply must be unavailable.'   => static fn (): mixed => $controller->handle_apply(),
				'Plugin unlink recovery seam must be unavailable.' => fn (): mixed => $this->plugins->recover_unlink( 'example/example.php', 'gh:repository-id:12345678-1234-4234-8234-123456789abc', 'unused-digest', static fn () => self::fail( 'Unsupported runtime reached the storage guard.' ) ),
				'Attempt claim seam must be unavailable.'  => fn (): mixed => $this->attempts->claim_next(),
				'Database upgrade seam must be unavailable.' => fn () => $this->database->maybe_upgrade(),
			)
		);
	}

	private function assert_worker_and_webhook_boundaries(): void {
		$worker = new DeploymentWorker( $this->attempts, $this->deployment_coordinator(), $this->wakeup );
		self::assertSame(
			array(
				'status'        => 'unavailable',
				'runner_status' => 'not_required',
			),
			$worker->run_once()
		);

		$processor = new WebhookProcessor( $this->providers, $this->deployment_coordinator(), new SignedWebhookVerifier( $this->secrets ) );
		$response  = $processor->handle(
			'gh',
			static fn (): array => array(
				'body'    => 'credential-canary',
				'headers' => array(),
			)
		);
		self::assertSame( 503, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook processing is unavailable on WordPress Multisite.' ), $response->get_data() );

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

		$GLOBALS['ran_booster_extension_test_temp_dir']   = sys_get_temp_dir();
		$GLOBALS['ran_booster_extension_test_temp_paths'] = array();
		$GLOBALS['ran_booster_extension_test_download']   = 'multisite-guard-canary';

		try {
			self::assertSame( 'failed', $installer->install( 'example' ) );
			self::assertSame( 1, $catalogue_reads );
			// The download runs before the lock and the executor, so neither was reached.
			self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS );
			self::assertSame( array(), $GLOBALS['ran_booster_extension_test_temp_paths'] );
		} finally {
			foreach ( $GLOBALS['ran_booster_extension_test_temp_paths'] ?? array() as $path ) {
				if ( is_string( $path ) && ( is_file( $path ) || is_link( $path ) ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up any unexpected test temp file on failure.
					unlink( $path );
				}
			}
			unset( $GLOBALS['ran_booster_extension_test_temp_dir'], $GLOBALS['ran_booster_extension_test_temp_paths'], $GLOBALS['ran_booster_extension_test_download'], $GLOBALS['ran_booster_extension_test_url'], $GLOBALS['ran_booster_extension_test_limit'], $GLOBALS['ran_booster_extension_test_requests'] );
		}
	}

	private function assert_package_operations_and_queued_work_reject_before_repositories_or_attempts(): void {
		// The installer phase loaded RAN\Runtime\is_multisite(), which reads this global after reset_phase_state() clears it.
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		$service     = $this->package_operation_service();
		$coordinator = $this->deployment_coordinator();
		$unlink      = $this->unlink_operation();
		$attempt     = DeploymentAttempt::from_database(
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
				'request_json'            => ( new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES ) )->to_json(),
				'created_at'              => '2026-01-01 00:00:00',
			)
		);

		$this->start_log_capture();
		try {
			self::assert_throws( UnsupportedRuntimeException::class, static fn (): array => $service->execute( $unlink ), 'Package operations must be unavailable.' );
			self::assertSame(
				array( '[ran-booster] mutation guard blocked deployment {"step":"single_site_guard","event":"multisite_blocked"}' ),
				$this->captured_log_lines()
			);
			$this->assert_all_unsupported(
				array(
					'Queued mutations must be unavailable.'  => static fn (): array => $coordinator->queue_manual_updates( array() ),
					'Claimed execution must be unavailable.' => static fn (): mixed => $coordinator->execute_claimed( $attempt ),
				)
			);
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @param array<string, callable(): mixed> $operations */
	private function assert_all_unsupported( array $operations ): void {
		foreach ( $operations as $message => $operation ) {
			self::assert_throws( UnsupportedRuntimeException::class, $operation, $message );
		}
	}

	private function deployment_coordinator(): DeploymentCoordinator {
		return new DeploymentCoordinator( $this->attempts, $this->plugins, $this->themes, $this->providers, $this->wakeup, '/tmp/ran-booster-multisite-quarantine-maintenance', $this->lock );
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
}
